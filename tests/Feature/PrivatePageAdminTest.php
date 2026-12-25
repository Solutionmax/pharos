<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\BackupDestination;
use App\Models\Component;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\FallbackCopy;
use App\Services\License;
use App\Services\PageContext;
use App\Services\PrivatePages;
use App\Services\RemoteBackup;
use App\Support\LicencePlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\TestCase;

class PrivatePageAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private StatusPage $page;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        config(['pharos.license_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($pair))]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->page = StatusPage::create(['name' => 'Harbour customers', 'slug' => 'harbour', 'is_published' => true]);
        app(PageContext::class)->run($this->page->id, fn () => Component::create(['name' => 'Harbour crane']));
    }

    public function test_an_admin_makes_a_page_private_with_a_password(): void
    {
        $this->licence([License::FEATURE_MULTI_PAGES]);

        $this->actingAs($this->admin)->get("/admin/pages/{$this->page->id}/edit")->assertOk()
            ->assertSee('Private page')->assertSee('name="is_private"', false)->assertSee('name="private_password"', false)
            ->assertSee('Remember a visitor for');

        $this->save(['is_private' => '1', 'private_password' => 'harbour lights 42', 'private_remember' => '1d'])
            ->assertRedirect('/admin/pages')->assertSessionHasNoErrors();

        $page = $this->page->fresh();
        $this->assertTrue($page->is_private);
        $this->assertSame('1d', $page->private_remember);
        $this->assertNotSame('harbour lights 42', $page->private_password);
        $this->assertTrue(Hash::check('harbour lights 42', $page->private_password));
        $this->assertNotNull(PrivatePages::key($page));
        $this->assertArrayNotHasKey('private_password', $page->toArray());
        $this->assertArrayNotHasKey('private_key', $page->toArray());

        $this->get('/status/harbour')->assertRedirect('/status/harbour/access');
        $audit = AuditEntry::query()->where('action', 'status_page.private_access')->sole();
        $this->assertSame(['Off', 'On'], [$audit->changes['private']['from'], $audit->changes['private']['to']]);
        $this->assertStringNotContainsString('harbour lights', json_encode($audit->changes));

        $this->get('/admin/pages')->assertSee('Private');
        $this->get("/admin/pages/{$this->page->id}/edit")->assertSee('Key for the feed, badges and widget')->assertSee('Renew key');
    }

    public function test_turning_it_on_needs_a_password_and_leaving_it_empty_keeps_the_current_one(): void
    {
        $this->licence([License::FEATURE_MULTI_PAGES]);

        $this->save(['is_private' => '1'])->assertSessionHasErrors('private_password');
        $this->save(['is_private' => '1', 'private_password' => 'short'])->assertSessionHasErrors('private_password');
        $this->assertFalse($this->page->fresh()->is_private);

        $this->save(['is_private' => '1', 'private_password' => 'harbour lights 42'])->assertSessionHasNoErrors();
        $hash = $this->page->fresh()->private_password;
        $key = PrivatePages::key($this->page->fresh());

        $this->save(['is_private' => '1', 'private_password' => '', 'private_remember' => 'session'])->assertSessionHasNoErrors();
        $this->assertSame($hash, $this->page->fresh()->private_password);
        $this->assertSame($key, PrivatePages::key($this->page->fresh()));
        $this->assertSame('session', $this->page->fresh()->private_remember);

        // A password that looks like a hash is still hashed, so it opens the page.
        $lookalike = '$2y$10$'.str_repeat('a', 53);
        $this->save(['is_private' => '1', 'private_password' => substr($lookalike, 0, 64)])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(substr($lookalike, 0, 64), $this->page->fresh()->private_password));
        $this->save(['is_private' => '1', 'private_password' => 'harbour lights 42'])->assertSessionHasNoErrors();
        $hash = $this->page->fresh()->private_password;

        // Switched off, the page opens again; the password stays for next time.
        $this->save([])->assertSessionHasNoErrors();
        $this->assertFalse($this->page->fresh()->is_private);
        $this->get('/status/harbour')->assertOk()->assertSee('Harbour crane');
        $this->save(['is_private' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($this->page->fresh()->is_private);
    }

    public function test_making_a_page_private_needs_the_supported_plan(): void
    {
        foreach ([[], [License::FEATURE_BRAND_PACK]] as $features) {
            $features === [] ? Setting::put('license.key', null) : $this->licence($features);
            Cache::forget('license.payload');

            $this->actingAs($this->admin)->get("/admin/pages/{$this->page->id}/edit")->assertOk()
                ->assertSee('Private page')->assertDontSee('name="is_private"', false)
                ->assertSee('Part of the Supported plan');
            $this->save(['is_private' => '1', 'private_password' => 'harbour lights 42'])->assertSessionHasErrors('is_private');
            $this->assertFalse($this->page->fresh()->is_private);
            $this->get('/status/harbour')->assertOk();
        }
    }

    public function test_a_private_page_stays_private_when_the_year_runs_out(): void
    {
        $this->licence([License::FEATURE_MULTI_PAGES], limit: 5);
        $this->save(['is_private' => '1', 'private_password' => 'harbour lights 42'])->assertSessionHasNoErrors();
        $other = StatusPage::create(['name' => 'Other', 'slug' => 'other', 'is_published' => true]);

        $this->licence([License::FEATURE_MULTI_PAGES], limit: 5, expiresAt: '2026-08-01');
        $this->assertFalse(PrivatePages::available());

        // Never open by itself: the lock holds, and the admin keeps the controls.
        $this->get('/status/harbour')->assertRedirect('/status/harbour/access');
        $this->actingAs($this->admin)->get("/admin/pages/{$this->page->id}/edit")
            ->assertSee('name="is_private"', false)->assertSee('Your plan no longer includes private pages');
        $this->save(['is_private' => '1', 'private_password' => 'a new password', 'private_remember' => '1d'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('a new password', $this->page->fresh()->private_password));
        $this->post("/admin/pages/{$this->page->id}/private-key")->assertRedirect()->assertSessionHasNoErrors();

        // No new page becomes private, and once off this one cannot go back.
        $this->actingAs($this->admin)->put("/admin/pages/{$other->id}", ['name' => 'Other', 'slug' => 'other', 'is_published' => '1', 'is_private' => '1', 'private_password' => 'other password'])
            ->assertSessionHasErrors('is_private');
        $this->save([])->assertSessionHasNoErrors();
        $this->assertFalse($this->page->fresh()->is_private);
        $this->save(['is_private' => '1'])->assertSessionHasErrors('is_private');
        $this->assertFalse($this->page->fresh()->is_private);
    }

    public function test_renewing_the_key_closes_the_old_one(): void
    {
        $this->licence([License::FEATURE_MULTI_PAGES]);
        $this->save(['is_private' => '1', 'private_password' => 'harbour lights 42']);
        $old = PrivatePages::key($this->page->fresh());
        $this->get('/status/harbour/feed.xml?key='.$old)->assertOk();

        $this->actingAs($this->admin)->post("/admin/pages/{$this->page->id}/private-key")
            ->assertRedirect("/admin/pages/{$this->page->id}/edit")->assertSessionHas('status');
        $new = PrivatePages::key($this->page->fresh());

        $this->assertNotSame($old, $new);
        $this->get('/status/harbour/feed.xml?key='.$old)->assertNotFound();
        $this->get('/status/harbour/feed.xml?key='.$new)->assertOk();
        $this->assertSame(1, AuditEntry::query()->where('action', 'status_page.key_renewed')->count());

        // Only for an installation admin.
        $user = User::factory()->create(['role' => UserRole::User]);
        $user->statusPages()->attach($this->page);
        $this->actingAs($user)->post("/admin/pages/{$this->page->id}/private-key")->assertForbidden();
    }

    public function test_the_share_card_hands_out_addresses_with_the_key(): void
    {
        $this->licence([License::FEATURE_MULTI_PAGES]);
        $this->save(['is_private' => '1', 'private_password' => 'harbour lights 42']);
        $key = PrivatePages::key($this->page->fresh());

        $this->actingAs($this->admin)->get("/admin/pages/{$this->page->id}/reports")->assertOk()
            ->assertSee('/status/harbour/feed.xml?key='.$key, false)
            ->assertSee('/status/harbour/embed.js?key='.$key, false)
            ->assertSee('.svg?key='.$key, false);
    }

    public function test_the_fallback_copy_is_switched_off_and_removed_for_a_private_page(): void
    {
        $this->licence([License::FEATURE_MULTI_PAGES]);
        $dir = storage_path('framework/testing/fallback-'.Str::random(8));
        $destination = BackupDestination::create(['name' => 'Bucket site', 'driver' => 's3', 'configuration' => ['region' => 'eu-west-1', 'bucket' => 'status-copy'], 'credentials' => ['key' => 'k', 'secret' => 's']]);
        Setting::put(FallbackCopy::ENABLED, '1');
        Setting::put(FallbackCopy::DESTINATION, (string) $destination->id);
        $this->mock(RemoteBackup::class, fn ($mock) => $mock->shouldReceive('filesystem')
            ->andReturn(new Filesystem(new LocalFilesystemAdapter($dir))));

        try {
            app(FallbackCopy::class)->run();
            $this->assertFileExists($dir.'/status/harbour/index.html');

            $this->save(['is_private' => '1', 'private_password' => 'harbour lights 42'])->assertSessionHasNoErrors();

            $this->assertFileDoesNotExist($dir.'/status/harbour/index.html');
            $this->assertArrayNotHasKey('status/harbour/index.html', json_decode((string) Setting::get(FallbackCopy::HASHES), true));
            $result = app(FallbackCopy::class)->run(force: true);
            $this->assertArrayNotHasKey('status/harbour/index.html', $result['uploaded']);
            $this->assertFileDoesNotExist($dir.'/status/harbour/index.html');
            $this->assertFileExists($dir.'/index.html');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_a_private_page_wears_its_badge_in_the_list_and_the_page_picker(): void
    {
        $this->actingAs($this->admin)->get('/admin/pages')->assertOk()->assertDontSee('priv-badge');

        $this->page->forceFill(['is_private' => true])->save();

        $this->get('/admin/pages')->assertOk()->assertSee('class="priv-badge"', false);
        $this->get("/admin/pages/{$this->page->id}/overview")->assertOk()
            ->assertSeeInOrder(['<summary class="nav">', 'Harbour customers', 'class="priv-badge"'], false);
    }

    public function test_the_plans_say_private_pages_come_with_supported(): void
    {
        $this->assertContains(['label' => 'Private status pages', 'from' => 'No', 'to' => 'With a password'], LicencePlan::read(app(License::class))->changes('supported'));
        $this->assertNotContains('Your own changes', array_column(LicencePlan::read(app(License::class))->changes('supported'), 'label'));
        $this->assertContains('Private pages with a password', LicencePlan::PLANS['supported']['includes']);
    }

    /** @param  array<string, string>  $private */
    private function save(array $private)
    {
        return $this->actingAs($this->admin)->put("/admin/pages/{$this->page->id}", [
            'name' => 'Harbour customers', 'slug' => 'harbour', 'is_published' => '1',
        ] + $private);
    }

    /** @param  list<string>  $features */
    private function licence(array $features, ?int $limit = null, ?string $expiresAt = null): void
    {
        $json = json_encode(array_filter([
            'product' => 'pharos',
            'issued_to' => 'customer@example.com',
            'features' => $features,
            'limits' => $limit === null ? null : ['status_pages' => $limit],
            'expires_at' => $expiresAt,
        ], fn ($value) => $value !== null), JSON_UNESCAPED_SLASHES);
        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        Setting::put('license.key', $b64($json).'.'.$b64(sodium_crypto_sign_detached($json, $this->secret)));
        Cache::forget('license.payload');
    }
}
