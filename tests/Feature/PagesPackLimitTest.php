<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\License;
use App\Support\LicencePlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Pages pack in the key: limits.extra_pages adds to whatever the plan allows,
 * keeps counting after a yearly term, and a bad value makes the whole key invalid.
 */
class PagesPackLimitTest extends TestCase
{
    use RefreshDatabase;

    private const BRAND = License::FEATURE_BRAND_PACK;

    private const MULTI = License::FEATURE_MULTI_PAGES;

    protected string $secret;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        config(['pharos.license_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($pair))]);
        Cache::flush();

        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'correct-horse-battery', 'role' => UserRole::Admin]);
    }

    /** @return array<string, array{0: ?list<string>, 1: array<string, mixed>, 2: ?string, 3: ?int, 4: ?int}> */
    public static function combinations(): array
    {
        $year = '2027-12-04';
        $over = '2026-08-01';

        // features (null: no key at all), limits, expires_at, page limit, plan base without packs
        return [
            'no key' => [null, [], null, 1, 1],
            'free with one pack' => [[], ['extra_pages' => 3], null, 4, 1],
            'brand pack without a pack' => [[self::BRAND], [], null, 1, 1],
            'brand pack with one pack' => [[self::BRAND], ['extra_pages' => 3], null, 4, 1],
            'brand pack with two packs' => [[self::BRAND], ['extra_pages' => 6], null, 7, 1],
            'supported without a pack' => [[self::BRAND, self::MULTI], ['status_pages' => 5], $year, 5, 5],
            'supported with one pack' => [[self::BRAND, self::MULTI], ['status_pages' => 5, 'extra_pages' => 3], $year, 8, 5],
            'supported with two packs' => [[self::BRAND, self::MULTI], ['status_pages' => 5, 'extra_pages' => 6], $year, 11, 5],
            'supported expired with one pack' => [[self::BRAND, self::MULTI], ['status_pages' => 5, 'extra_pages' => 3], $over, 4, 1],
            'supported expired without a pack' => [[self::BRAND, self::MULTI], ['status_pages' => 5], $over, 1, 1],
            'commercial with one pack' => [[self::BRAND, self::MULTI], ['extra_pages' => 3], $year, null, null],
            'commercial expired with one pack' => [[self::BRAND, self::MULTI], ['extra_pages' => 3], $over, 4, 1],
        ];
    }

    /**
     * @param  ?list<string>  $features
     * @param  array<string, mixed>  $limits
     */
    #[DataProvider('combinations')]
    public function test_the_page_limit_is_the_plan_plus_the_packs(?array $features, array $limits, ?string $expires, ?int $limit, ?int $base): void
    {
        if ($features !== null) {
            $this->store($this->key($features, $limits, $expires));
        }

        $license = app(License::class);
        $this->assertSame($limit, $license->statusPageLimit());
        $this->assertSame($base, $license->basePageLimit());
        $this->assertSame($limits['extra_pages'] ?? 0, $license->extraPages());

        $plan = LicencePlan::read($license);
        $this->assertSame($limit, $plan->pageLimit);
        $this->assertSame($limits['extra_pages'] ?? 0, $plan->extraPages);
    }

    public function test_the_page_count_is_said_as_plan_plus_pack(): void
    {
        $this->store($this->key([self::BRAND], ['extra_pages' => 3]));
        $this->assertSame('1 + 3 from the Pages pack', LicencePlan::read(app(License::class))->pagesSplit());

        $this->store($this->key([self::BRAND, self::MULTI], ['status_pages' => 5, 'extra_pages' => 3], '2027-12-04'));
        $this->assertSame('5 + 3 from the Pages pack', LicencePlan::read(app(License::class))->pagesSplit());

        $this->store($this->key([self::BRAND, self::MULTI], ['status_pages' => 5, 'extra_pages' => 3], '2026-08-01'));
        $this->assertSame('1 + 3 from the Pages pack', LicencePlan::read(app(License::class))->pagesSplit());

        // Without a pack, and without a ceiling, there is nothing to split.
        $this->store($this->key([self::BRAND, self::MULTI], ['status_pages' => 5], '2027-12-04'));
        $this->assertNull(LicencePlan::read(app(License::class))->pagesSplit());
        $this->store($this->key([self::BRAND, self::MULTI], ['extra_pages' => 3], '2027-12-04'));
        $this->assertNull(LicencePlan::read(app(License::class))->pagesSplit());
    }

    /** @return array<string, array{0: mixed}> */
    public static function invalidExtraPages(): array
    {
        return [
            'zero' => [0], 'negative' => [-3], 'one' => [1], 'two' => [2], 'four' => [4], 'not a multiple of three' => [10],
            'above the bound' => [303], 'far above' => [3000000], 'a float' => [3.5], 'a whole float' => [3.0], 'a string' => ['3'],
            'null' => [null], 'a list' => [[3]], 'true' => [true],
        ];
    }

    #[DataProvider('invalidExtraPages')]
    public function test_a_bad_extra_pages_value_makes_the_key_invalid(mixed $value): void
    {
        $key = $this->key([self::BRAND], ['extra_pages' => $value]);

        $this->assertNull(app(License::class)->verify($key, ignoreExpiry: true), 'Accepted extra_pages: '.json_encode($value));
        $this->assertFalse(app(License::class)->store($key));

        // Written straight into the database it still unlocks nothing.
        Setting::put('license.key', $key);
        Cache::forget('license.payload');
        $this->assertFalse(app(License::class)->has(self::BRAND));
        $this->assertSame(1, app(License::class)->statusPageLimit());
    }

    public function test_the_smallest_and_largest_pack_counts_are_accepted(): void
    {
        foreach ([3, 300] as $extra) {
            $this->assertNotNull(app(License::class)->verify($this->key([], ['extra_pages' => $extra])), "extra_pages $extra");
        }
    }

    public function test_a_pack_only_key_is_accepted_on_paste_and_adds_three_pages(): void
    {
        $this->paste($this->key([], ['extra_pages' => 3]))->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Key activated for customer@example.com. Plan: Free. Status pages: 1 + 3 from the Pages pack.');

        foreach (['two', 'three', 'four'] as $slug) {
            $this->createPage($slug)->assertRedirect('/admin/pages');
        }
        $this->createPage('five')->assertForbidden();
        $this->assertSame(4, StatusPage::query()->count());
    }

    public function test_an_ended_yearly_key_with_a_pack_is_still_accepted_and_keeps_the_pages(): void
    {
        // No Brand pack in it: before the pack, a key like this was refused once its year was over.
        $key = $this->key([self::MULTI], ['status_pages' => 5, 'extra_pages' => 3], '2026-08-01');

        $this->assertNull(app(License::class)->whyNot($key));
        $this->paste($key)->assertSessionHasNoErrors();
        $this->assertSame(4, app(License::class)->statusPageLimit());
        $this->assertFalse(app(License::class)->has(self::MULTI));
    }

    public function test_reactivation_counts_the_pack_too(): void
    {
        $this->store($this->key([self::BRAND], ['extra_pages' => 3]));
        foreach (['two', 'three', 'four'] as $slug) {
            $this->createPage($slug);
        }
        $two = StatusPage::query()->where('slug', 'two')->sole();
        $this->actingAs($this->admin)->post("/admin/pages/{$two->id}/archive");
        $this->createPage('five')->assertRedirect('/admin/pages');

        $this->actingAs($this->admin)->put("/admin/pages/{$two->id}", ['name' => 'Two', 'slug' => 'two', 'reactivate' => '1'])->assertForbidden();
        $this->assertNotNull($two->fresh()->archived_at);
    }

    protected function createPage(string $slug): TestResponse
    {
        return $this->actingAs($this->admin)->post('/admin/pages', ['name' => ucfirst($slug), 'slug' => $slug]);
    }

    protected function paste(string $key): TestResponse
    {
        return $this->actingAs($this->admin)->post('/admin/branding/activate', ['key' => $key]);
    }

    protected function store(string $key): void
    {
        Setting::put('license.key', $key);
        Cache::forget('license.payload');
    }

    /**
     * @param  list<string>  $features
     * @param  array<string, mixed>  $limits
     */
    protected function key(array $features, array $limits = [], ?string $expiresAt = null): string
    {
        $payload = ['product' => 'pharos', 'issued_to' => 'customer@example.com', 'features' => $features]
            + ($limits === [] ? [] : ['limits' => $limits])
            + ($expiresAt === null ? [] : ['expires_at' => $expiresAt]);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return $b64($json).'.'.$b64(sodium_crypto_sign_detached($json, $this->secret));
    }
}
