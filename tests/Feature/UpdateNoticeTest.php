<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Component;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\ReleaseSecurity;
use App\Services\SelfUpdater;
use App\Services\UpdateNotice;
use App\Services\Updater;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The update notice in three levels: required (red), recommended (amber) and
 * available (blue). The signed manifest decides, through its optional security
 * block; the banner, the dot in the menu and the Updates screen follow.
 */
class UpdateNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected const PASSWORD = 'correct-horse-battery';

    protected const SUMMARY = 'A crafted request can take your status page offline.';

    protected string $secret;

    protected string $dir;

    protected User $admin;

    /** What the release server answers; a test publishes something else with publish(). */
    protected string $published = '';

    protected function setUp(): void
    {
        parent::setUp();

        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->dir = storage_path('app/testing-notice');

        config([
            'pharos.license_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($pair)),
            'pharos.version' => '1.4.2',
            'pharos.update.manifest_url' => 'https://releases.example.net/latest.json',
            'pharos.update.check_enabled' => true,
            'pharos.update.status_file' => $this->dir.'/update-status.json',
            'pharos.update.trigger_file' => $this->dir.'/update.trigger',
        ]);

        File::deleteDirectory($this->dir);
        Cache::flush();

        // One stub that follows $published: a second Http::fake() would only add
        // a stub behind this one, and the first match wins.
        Http::fake(['releases.example.net/*' => fn () => Http::response($this->published)]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // ---------- helpers ----------

    protected function manifest(array $overrides = []): string
    {
        $json = json_encode(array_merge([
            'purpose' => 'pharos-release',
            'version' => '1.4.3',
            'url' => 'https://releases.example.net/pharos-1.4.3.zip',
            'sha256' => str_repeat('a', 64),
            'notes' => 'Faster checks.',
            'released_at' => '2026-12-01T10:00:00Z',
        ], $overrides), JSON_UNESCAPED_SLASHES);
        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return $b64($json).'.'.$b64(sodium_crypto_sign_detached($json, $this->secret));
    }

    /** Put a manifest on the (faked) release server and make the next page ask for it. */
    protected function publish(array $overrides = []): void
    {
        $this->published = $this->manifest($overrides);
        Cache::forget(Updater::CACHE_KEY);
    }

    protected function advisory(array $overrides = []): array
    {
        return array_merge([
            'id' => 'CVE-2026-142612',
            'package' => 'laravel/framework',
            'title' => 'Denial of service through a crafted JSON request body',
            'impact' => 'Anyone who can reach your status page can make it stop answering. No sign in needed.',
            'severity' => 'high',
        ], $overrides);
    }

    protected function security(array $overrides = []): array
    {
        return array_merge([
            'fixed_in' => '1.4.3',
            'level' => 'required',
            'summary' => self::SUMMARY,
            'advisories' => [$this->advisory()],
        ], $overrides);
    }

    protected function secondAdmin(): User
    {
        return User::create([
            'name' => 'Second', 'email' => 'second@example.com',
            'password' => Hash::make(self::PASSWORD), 'role' => UserRole::Admin,
        ]);
    }

    protected function page(User $user, string $url = '/admin/components'): string
    {
        return $this->actingAs($user)->get($url)->assertOk()->getContent();
    }

    /** The banner as the browser would have it: its element, or null when the page has none. */
    protected function banner(string $html): ?\DOMElement
    {
        $banners = $this->xpath($html)->query('//*[@data-upd]');
        $this->assertLessThanOrEqual(1, $banners->length, 'a page never shows more than one update banner');

        $banner = $banners->item(0);

        return $banner instanceof \DOMElement ? $banner : null;
    }

    protected function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML(mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'));

        return new \DOMXPath($dom);
    }

    protected function text(\DOMNode $node): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
    }

    protected function signIn(): void
    {
        $this->post('/admin/login', ['email' => $this->admin->email, 'password' => self::PASSWORD])
            ->assertRedirect('/admin/overview');
        $this->assertAuthenticatedAs($this->admin);
    }

    // ---------- the manifest ----------

    public function test_a_manifest_without_a_security_block_is_an_ordinary_update(): void
    {
        $this->publish();

        $this->assertArrayNotHasKey('security', app(Updater::class)->latest());
        $this->assertSame(
            ['level' => 'available', 'version' => '1.4.3', 'current' => '1.4.2', 'security' => null],
            app(UpdateNotice::class)->state(),
        );
    }

    public function test_a_valid_security_block_is_kept_in_its_known_shape(): void
    {
        $this->publish(['security' => $this->security([
            'advisories' => [$this->advisory(['unknown' => 'x']), ['id' => 'GHSA-aaaa-bbbb-cccc', 'title' => 'T', 'impact' => 'I', 'severity' => 'low']],
            'something_new' => ['a later version may add this'],
        ])]);

        $security = app(Updater::class)->latest()['security'];

        $this->assertSame(['fixed_in', 'level', 'summary', 'advisories'], array_keys($security));
        $this->assertSame('1.4.3', $security['fixed_in']);
        $this->assertSame('required', $security['level']);
        $this->assertSame(self::SUMMARY, $security['summary']);
        $this->assertSame($this->advisory(), $security['advisories'][0]);
        // The package is optional: an advisory can be about Pharos itself.
        $this->assertSame(['id' => 'GHSA-aaaa-bbbb-cccc', 'package' => null, 'title' => 'T', 'impact' => 'I', 'severity' => 'low'], $security['advisories'][1]);
    }

    public function test_a_malformed_security_block_is_ignored_as_a_whole_and_the_manifest_stays_valid(): void
    {
        $malformed = [
            'a string' => 'required',
            'a number' => 7,
            'a list' => [$this->security()],
            'empty' => [],
            'no fixed_in' => array_diff_key($this->security(), ['fixed_in' => 1]),
            'fixed_in not a version' => $this->security(['fixed_in' => 'soon']),
            'fixed_in with markup' => $this->security(['fixed_in' => '1.4.3<b>']),
            'fixed_in an array' => $this->security(['fixed_in' => ['1.4.3']]),
            'fixed_in a number' => $this->security(['fixed_in' => 1.4]),
            'fixed_in beyond the release' => $this->security(['fixed_in' => '1.5.0']),
            'fixed_in too long' => $this->security(['fixed_in' => '1.4.3-'.str_repeat('a', 40)]),
            'unknown level' => $this->security(['level' => 'urgent']),
            'level in capitals' => $this->security(['level' => 'Required']),
            'no level' => array_diff_key($this->security(), ['level' => 1]),
            'no summary' => array_diff_key($this->security(), ['summary' => 1]),
            'blank summary' => $this->security(['summary' => '   ']),
            'summary an array' => $this->security(['summary' => ['x']]),
            'summary too long' => $this->security(['summary' => str_repeat('a', ReleaseSecurity::MAX_SUMMARY + 1)]),
            'summary of two lines' => $this->security(['summary' => "one\ntwo"]),
            'summary with a direction override' => $this->security(['summary' => "safe \u{202E}txet neddih"]),
            'summary with a zero width space' => $this->security(['summary' => "up\u{200B}date"]),
            'no advisories' => array_diff_key($this->security(), ['advisories' => 1]),
            'advisories empty' => $this->security(['advisories' => []]),
            'advisories an object' => $this->security(['advisories' => ['first' => $this->advisory()]]),
            'too many advisories' => $this->security(['advisories' => array_fill(0, ReleaseSecurity::MAX_ADVISORIES + 1, $this->advisory())]),
            'advisory a string' => $this->security(['advisories' => ['CVE-2026-142612']]),
            'advisory without id' => $this->security(['advisories' => [array_diff_key($this->advisory(), ['id' => 1])]]),
            'advisory id with markup' => $this->security(['advisories' => [$this->advisory(['id' => '<script>alert(1)</script>'])]]),
            'advisory id too long' => $this->security(['advisories' => [$this->advisory(['id' => str_repeat('A', ReleaseSecurity::MAX_ID + 1)])]]),
            'advisory package an array' => $this->security(['advisories' => [$this->advisory(['package' => ['a']])]]),
            'advisory without title' => $this->security(['advisories' => [array_diff_key($this->advisory(), ['title' => 1])]]),
            'advisory title too long' => $this->security(['advisories' => [$this->advisory(['title' => str_repeat('a', ReleaseSecurity::MAX_TITLE + 1)])]]),
            'advisory impact a number' => $this->security(['advisories' => [$this->advisory(['impact' => 5])]]),
            'advisory impact too long' => $this->security(['advisories' => [$this->advisory(['impact' => str_repeat('a', ReleaseSecurity::MAX_IMPACT + 1)])]]),
            'unknown severity' => $this->security(['advisories' => [$this->advisory(['severity' => 'severe'])]]),
            'one bad advisory among good ones' => $this->security(['advisories' => [$this->advisory(), $this->advisory(['severity' => null])]]),
        ];

        foreach ($malformed as $case => $block) {
            $manifest = app(Updater::class)->verify($this->manifest(['security' => $block]));

            $this->assertNotNull($manifest, "{$case}: the manifest itself must stay valid");
            $this->assertSame('1.4.3', $manifest['version'], $case);
            $this->assertArrayNotHasKey('security', $manifest, "{$case}: the block must be dropped");
            $this->assertNull(ReleaseSecurity::parse($block, '1.4.3'), $case);
            $this->assertNotSame([], ReleaseSecurity::problems($block, '1.4.3'), "{$case}: the signer must be told why");
        }
    }

    public function test_a_malformed_block_reads_as_a_normal_update_in_the_admin(): void
    {
        $this->publish(['security' => $this->security(['level' => 'urgent', 'summary' => 'Must not be shown.'])]);

        $banner = $this->banner($this->page($this->admin));

        $this->assertSame('available', $banner->getAttribute('data-upd'));
        $this->assertStringContainsString('Pharos 1.4.3 is available', $this->text($banner));
        $this->assertStringNotContainsString('Must not be shown.', $this->text($banner));

        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()
            ->assertSee('An update is available')
            ->assertDontSee('Security fixes in')
            ->assertDontSee('Must not be shown.');
    }

    public function test_a_block_that_went_bad_in_the_cache_is_still_not_trusted(): void
    {
        // Whatever sits in the cache is read again before it is believed.
        Cache::put(Updater::CACHE_KEY, [
            'state' => 'ok',
            'manifest' => ['version' => '1.4.3', 'url' => 'https://releases.example.net/x.zip', 'sha256' => str_repeat('a', 64), 'notes' => '',
                'security' => ['fixed_in' => '1.4.3', 'level' => 'required', 'summary' => ['<script>'], 'advisories' => 'none']],
            'checked_at' => now()->toIso8601String(),
            'error' => null,
        ], now()->addHour());

        $this->assertSame('available', app(UpdateNotice::class)->level());
        $this->assertSame('available', $this->banner($this->page($this->admin))->getAttribute('data-upd'));
        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()->assertDontSee('Security fixes in');
    }

    // ---------- the level ----------

    public function test_required_when_the_install_is_below_the_fixed_version(): void
    {
        $this->publish(['security' => $this->security()]);

        $this->assertSame('required', app(UpdateNotice::class)->level());
    }

    public function test_recommended_when_the_block_says_so(): void
    {
        $this->publish(['security' => $this->security(['level' => 'recommended'])]);

        $this->assertSame('recommended', app(UpdateNotice::class)->level());
    }

    public function test_available_when_the_install_already_has_the_fix(): void
    {
        config(['pharos.version' => '1.4.3']);
        $this->publish(['version' => '1.4.4', 'security' => $this->security()]);

        $state = app(UpdateNotice::class)->state();

        $this->assertSame('available', $state['level']);
        $this->assertNull($state['security']);
        $this->assertSame('available', $this->banner($this->page($this->admin))->getAttribute('data-upd'));
    }

    public function test_a_later_ordinary_release_carries_the_block_forward(): void
    {
        // 1.4.4 is a plain release, but this install never took 1.4.3.
        $this->publish(['version' => '1.4.4', 'security' => $this->security()]);

        $this->assertSame('required', app(UpdateNotice::class)->level());

        $banner = $this->banner($this->page($this->admin));
        $this->assertSame('required', $banner->getAttribute('data-upd'));
        $this->assertStringContainsString('Pharos 1.4.4 closes a high severity issue', $this->text($banner));
        $this->assertStringContainsString('Install 1.4.4', $this->text($banner));
    }

    public function test_a_beta_of_the_fixed_version_is_still_below_it(): void
    {
        config(['pharos.version' => '1.4.3-beta.1']);
        $this->publish(['security' => $this->security()]);

        $this->assertSame('required', app(UpdateNotice::class)->level());
    }

    public function test_no_notice_when_nothing_newer_is_known(): void
    {
        config(['pharos.version' => '1.4.3']);
        $this->publish(['security' => $this->security()]);

        $this->assertNull(app(UpdateNotice::class)->state());
        $this->assertNull(app(UpdateNotice::class)->dot());

        $html = $this->page($this->admin);
        $this->assertNull($this->banner($html));
        $this->assertStringNotContainsString('class="dot-new"', $html);
    }

    public function test_no_notice_when_the_update_check_is_switched_off(): void
    {
        $this->publish(['security' => $this->security()]);
        config(['pharos.update.check_enabled' => false]);

        $this->assertNull(app(UpdateNotice::class)->level());
        $this->assertNull($this->banner($this->page($this->admin)));
    }

    // ---------- the banner ----------

    public function test_the_required_banner_is_red_says_what_and_cannot_be_closed(): void
    {
        $this->publish(['security' => $this->security()]);

        $html = $this->page($this->admin);
        $banner = $this->banner($html);
        $xpath = new \DOMXPath($banner->ownerDocument);

        $this->assertSame('upd', $banner->getAttribute('class'));
        $this->assertSame('alert', $banner->getAttribute('role'));
        $this->assertSame('Security update · required', $this->text($xpath->query('.//*[@class="upd-k"]', $banner)->item(0)));
        $this->assertSame('Pharos 1.4.3 closes a high severity issue', $this->text($xpath->query('.//*[@class="upd-t"]', $banner)->item(0)));
        $this->assertSame(self::SUMMARY.' You are running 1.4.2.', $this->text($xpath->query('.//*[@class="upd-s"]', $banner)->item(0)));

        $button = $xpath->query('.//a', $banner)->item(0);
        $this->assertSame('btn danger', $button->getAttribute('class'));
        $this->assertSame(route('admin.updates'), $button->getAttribute('href'));
        $this->assertSame('Install 1.4.3', $this->text($button));

        // No cross, no form to post, nothing to hide it with.
        $this->assertSame(0, $xpath->query('.//button', $banner)->length);
        $this->assertFalse($banner->hasAttribute('data-note'));
        $this->assertStringNotContainsString('notes/update.', $html);
        $this->assertStringNotContainsString('class="callout-x"', $html);
    }

    public function test_the_title_names_the_highest_severity_among_the_advisories(): void
    {
        $this->publish(['security' => $this->security(['advisories' => [
            $this->advisory(['id' => 'CVE-2026-1', 'severity' => 'low']),
            $this->advisory(['id' => 'CVE-2026-2', 'severity' => 'critical']),
            $this->advisory(['id' => 'CVE-2026-3', 'severity' => 'medium']),
        ]])]);

        $this->assertStringContainsString('Pharos 1.4.3 closes a critical severity issue', $this->text($this->banner($this->page($this->admin))));
    }

    public function test_the_recommended_banner_is_amber_and_can_be_closed(): void
    {
        $this->publish(['security' => $this->security(['level' => 'recommended', 'advisories' => [$this->advisory(['severity' => 'medium'])]])]);

        $html = $this->page($this->admin);
        $banner = $this->banner($html);
        $xpath = new \DOMXPath($banner->ownerDocument);

        $this->assertSame('upd amber', $banner->getAttribute('class'));
        $this->assertSame('status', $banner->getAttribute('role'));
        $this->assertSame('Recommended update', $this->text($xpath->query('.//*[@class="upd-k"]', $banner)->item(0)));
        $this->assertSame('Pharos 1.4.3 closes a medium severity issue', $this->text($xpath->query('.//*[@class="upd-t"]', $banner)->item(0)));
        $this->assertSame(self::SUMMARY.' You are running 1.4.2.', $this->text($xpath->query('.//*[@class="upd-s"]', $banner)->item(0)));

        $button = $xpath->query('.//a', $banner)->item(0);
        $this->assertSame('btn', $button->getAttribute('class'));
        $this->assertSame('Install 1.4.3', $this->text($button));

        // The cross posts to the same route as a note's "Got it", through a form outside the banner.
        $close = $xpath->query('.//button[@class="callout-x"]', $banner)->item(0);
        $this->assertSame('note-dismiss-update.recommended.1.4.3', $close->getAttribute('form'));
        $this->assertSame('Hide until the next release', $close->getAttribute('aria-label'));
        $form = $xpath->query('//form[@id="note-dismiss-update.recommended.1.4.3"]')->item(0);
        $this->assertSame(route('admin.notes.dismiss', 'update.recommended.1.4.3'), $form->getAttribute('action'));
    }

    public function test_the_available_banner_is_blue_and_can_be_closed(): void
    {
        $this->publish();

        $banner = $this->banner($this->page($this->admin));
        $xpath = new \DOMXPath($banner->ownerDocument);

        $this->assertSame('upd blue', $banner->getAttribute('class'));
        $this->assertSame('status', $banner->getAttribute('role'));
        $this->assertSame('Update available', $this->text($xpath->query('.//*[@class="upd-k"]', $banner)->item(0)));
        $this->assertSame('Pharos 1.4.3 is available', $this->text($xpath->query('.//*[@class="upd-t"]', $banner)->item(0)));
        $this->assertSame('You are running 1.4.2.', $this->text($xpath->query('.//*[@class="upd-s"]', $banner)->item(0)));

        $button = $xpath->query('.//a', $banner)->item(0);
        $this->assertSame('btn ghost', $button->getAttribute('class'));
        $this->assertSame(route('admin.updates'), $button->getAttribute('href'));
        $this->assertSame('See what is new', $this->text($button));
        $this->assertSame('note-dismiss-update.available.1.4.3', $xpath->query('.//button[@class="callout-x"]', $banner)->item(0)->getAttribute('form'));
    }

    public function test_the_banner_is_the_first_thing_on_the_page_and_there_is_only_one(): void
    {
        $this->publish(['security' => $this->security()]);

        foreach (['/admin/components', '/admin/overview', '/admin/incidents', '/admin/settings', '/admin/profile'] as $url) {
            $html = $this->page($this->admin, $url);
            $first = $this->xpath($html)->query('//main[@class="main"]/*[1]')->item(0);

            $this->assertTrue($first instanceof \DOMElement && $first->hasAttribute('data-upd'), "{$url}: the banner opens the page");
            $this->assertSame(1, substr_count($html, 'data-upd='), $url);
        }
    }

    public function test_the_updates_screen_itself_has_no_banner(): void
    {
        $this->publish(['security' => $this->security()]);

        $this->assertNull($this->banner($this->page($this->admin, '/admin/updates')));
    }

    public function test_a_docker_install_is_told_how_to_update_instead(): void
    {
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/update-status.json', '{}');
        $this->publish(['security' => $this->security()]);

        $banner = $this->banner($this->page($this->admin));
        $xpath = new \DOMXPath($banner->ownerDocument);

        $this->assertSame('How to update', $this->text($xpath->query('.//a', $banner)->item(0)));
        $this->assertSame('btn danger', $xpath->query('.//a', $banner)->item(0)->getAttribute('class'));
        $this->assertSame(
            self::SUMMARY.' You are running 1.4.2. Update on the Docker host: docker compose pull && docker compose up -d',
            $this->text($xpath->query('.//*[@class="upd-s"]', $banner)->item(0)),
        );
        $this->assertSame('docker compose pull && docker compose up -d', $this->text($xpath->query('.//*[@class="upd-s"]/span[@class="mono"]', $banner)->item(0)));
        $this->assertStringNotContainsString('Install 1.4.3', $this->text($banner));
    }

    public function test_an_install_that_cannot_write_its_own_files_is_told_how_to_update(): void
    {
        $this->partialMock(SelfUpdater::class, fn (MockInterface $mock) => $mock->shouldReceive('canWrite')->andReturn(false));
        $this->publish(['security' => $this->security(['level' => 'recommended'])]);

        $banner = $this->banner($this->page($this->admin));
        $xpath = new \DOMXPath($banner->ownerDocument);

        $this->assertSame('How to update', $this->text($xpath->query('.//a', $banner)->item(0)));
        $this->assertSame('btn', $xpath->query('.//a', $banner)->item(0)->getAttribute('class'));
        // The Docker command is for Docker only.
        $this->assertSame(self::SUMMARY.' You are running 1.4.2.', $this->text($xpath->query('.//*[@class="upd-s"]', $banner)->item(0)));
    }

    public function test_someone_who_may_not_open_updates_sees_no_banner_and_no_dot(): void
    {
        $this->publish(['security' => $this->security()]);
        $editor = User::create([
            'name' => 'Editor', 'email' => 'editor@example.com',
            'password' => Hash::make(self::PASSWORD), 'role' => UserRole::User,
        ]);
        $editor->statusPages()->attach(StatusPage::default());

        $html = $this->page($editor);

        $this->assertNull($this->banner($html));
        $this->assertStringNotContainsString('class="dot-new"', $html);
        $this->assertStringNotContainsString(self::SUMMARY, $html);
        $this->assertStringNotContainsString('Security update', $html);
        $this->actingAs($editor)->get('/admin/updates')->assertForbidden();
    }

    public function test_the_public_status_page_never_shows_it(): void
    {
        Component::create(['name' => 'Website', 'status' => 1, 'enabled' => true]);
        $this->publish(['security' => $this->security()]);
        // The admin has seen it, so the manifest is known to the installation.
        $this->assertSame('required', $this->banner($this->page($this->admin))->getAttribute('data-upd'));

        $signedIn = $this->actingAs($this->admin)->get('/')->assertOk()->getContent();
        $this->post('/admin/logout');
        $this->assertGuest();
        $visitor = $this->get('/')->assertOk()->getContent();

        foreach (['a signed in admin' => $signedIn, 'a visitor' => $visitor] as $who => $html) {
            $this->assertStringNotContainsString('data-upd', $html, $who);
            $this->assertDoesNotMatchRegularExpression('/class="upd[ "-]/', $html, $who);
            $this->assertStringNotContainsString(self::SUMMARY, $html, $who);
            $this->assertStringNotContainsString('Security update', $html, $who);
            $this->assertStringNotContainsString('CVE-2026-142612', $html, $who);
            $this->assertStringNotContainsString('1.4.3', $html, $who);
        }
    }

    // ---------- escaping ----------

    public function test_text_from_the_manifest_is_printed_as_text(): void
    {
        $script = '<script>alert(1)</script>';
        $this->publish(['security' => $this->security([
            'summary' => 'Summary '.$script.' **bold** [link](https://evil.example)',
            'advisories' => [$this->advisory([
                'package' => 'vendor/'.$script,
                'title' => 'Title '.$script,
                'impact' => 'Impact <img src=x onerror=alert(1)>',
            ])],
        ])]);

        foreach (['/admin/components', '/admin/updates'] as $url) {
            $html = $this->page($this->admin, $url);

            $this->assertStringNotContainsString($script, $html, $url);
            $this->assertStringNotContainsString('<img src=x', $html, $url);
            $this->assertStringNotContainsString('href="https://evil.example"', $html, $url);
            $this->assertStringNotContainsString('<strong>bold</strong>', $html, $url);
        }

        $escaped = e($script);
        $this->assertStringContainsString('Summary '.$escaped.' **bold** [link](https://evil.example)', $this->page($this->admin));
        $updates = $this->page($this->admin, '/admin/updates');
        $this->assertStringContainsString('Title '.$escaped, $updates);
        $this->assertStringContainsString('vendor/'.$escaped, $updates);
        $this->assertStringContainsString('Impact &lt;img src=x onerror=alert(1)&gt;', $updates);
    }

    public function test_a_strange_version_is_escaped_and_still_gives_a_usable_id(): void
    {
        $this->publish(['version' => '9.9.9-<b>X</b>+Build 7']);

        $html = $this->page($this->admin);
        $banner = $this->banner($html);

        $this->assertStringNotContainsString('<b>X</b>', $html);
        $this->assertMatchesRegularExpression('/^update\.available\.[a-z0-9.-]+$/', $banner->getAttribute('data-note'));
        $this->actingAs($this->admin)->postJson('/admin/notes/'.$banner->getAttribute('data-note').'/dismiss')->assertNoContent();
        $this->assertNull($this->banner($this->page($this->admin)));
    }

    // ---------- hiding it ----------

    public function test_a_hidden_banner_stays_hidden_on_the_next_page_and_after_signing_in_again(): void
    {
        $this->publish(['security' => $this->security(['level' => 'recommended'])]);
        $this->signIn();

        $this->assertNotNull($this->banner($this->get('/admin/components')->assertOk()->getContent()));

        $this->postJson('/admin/notes/update.recommended.1.4.3/dismiss')->assertNoContent();

        // Stored with the user, not in the session.
        $this->assertSame(['update.recommended.1.4.3'], $this->admin->fresh()->dismissed_notes);
        $this->assertNull($this->banner($this->get('/admin/components')->assertOk()->getContent()));
        $this->assertNull($this->banner($this->get('/admin/incidents')->assertOk()->getContent()));

        $this->post('/admin/logout');
        $this->assertGuest();
        $this->flushSession();
        $this->signIn();

        $html = $this->get('/admin/components')->assertOk()->getContent();
        $this->assertNull($this->banner($html));
        // The dot is what keeps the update from being forgotten.
        $this->assertStringContainsString('class="dot-new"', $html);
        $this->assertStringContainsString('aria-label="Recommended update available"', $html);
    }

    public function test_the_blue_banner_can_be_hidden_without_javascript_and_the_dot_stays(): void
    {
        $this->publish();

        $this->actingAs($this->admin)->from('/admin/components')
            ->post('/admin/notes/update.available.1.4.3/dismiss')
            ->assertRedirect('/admin/components');

        $html = $this->page($this->admin);
        $this->assertNull($this->banner($html));
        $this->assertStringContainsString('class="dot-new" data-level="available"', $html);
    }

    public function test_hiding_is_per_user(): void
    {
        $this->publish(['security' => $this->security(['level' => 'recommended'])]);
        $second = $this->secondAdmin();

        $this->actingAs($this->admin)->postJson('/admin/notes/update.recommended.1.4.3/dismiss')->assertNoContent();

        $this->assertNull($this->banner($this->page($this->admin)));
        // AuthenticateSession would treat the second person as a hijack of the first's session.
        $this->flushSession();
        $this->assertSame('recommended', $this->banner($this->page($second))->getAttribute('data-upd'));
    }

    public function test_a_newer_version_shows_the_banner_again(): void
    {
        $this->publish();
        $this->admin->dismissNote('update.available.1.4.3');
        $this->assertNull($this->banner($this->page($this->admin)));

        $this->publish(['version' => '1.4.4', 'released_at' => '2026-12-02T10:00:00Z']);

        $banner = $this->banner($this->page($this->admin));
        $this->assertSame('update.available.1.4.4', $banner->getAttribute('data-note'));
        $this->assertStringContainsString('Pharos 1.4.4 is available', $this->text($banner));
    }

    public function test_the_same_version_turning_required_shows_red_whatever_was_hidden(): void
    {
        $this->publish();
        $this->admin->dismissNote('update.available.1.4.3');
        $this->admin->dismissNote('update.recommended.1.4.3');
        $this->assertNull($this->banner($this->page($this->admin)));

        // The same release, signed again with a security block.
        $this->publish(['released_at' => '2026-12-01T12:00:00Z', 'security' => $this->security()]);

        $banner = $this->banner($this->page($this->admin));
        $this->assertSame('required', $banner->getAttribute('data-upd'));
        $this->assertSame('alert', $banner->getAttribute('role'));
    }

    public function test_a_hidden_blue_banner_comes_back_amber_when_the_release_becomes_recommended(): void
    {
        $this->publish();
        $this->admin->dismissNote('update.available.1.4.3');

        $this->publish(['released_at' => '2026-12-01T12:00:00Z', 'security' => $this->security(['level' => 'recommended'])]);

        $this->assertSame('recommended', $this->banner($this->page($this->admin))->getAttribute('data-upd'));
    }

    public function test_posting_a_dismiss_for_the_required_banner_does_not_hide_it(): void
    {
        $this->publish(['security' => $this->security()]);

        $this->actingAs($this->admin)->postJson('/admin/notes/update.required.1.4.3/dismiss')->assertNoContent();
        $this->admin->dismissNote('update.available.1.4.3');
        $this->admin->dismissNote('update.recommended.1.4.3');

        $html = $this->page($this->admin);
        $this->assertSame('required', $this->banner($html)->getAttribute('data-upd'));
        $this->assertStringNotContainsString('class="callout-x"', $html);
    }

    public function test_the_profile_lists_a_hidden_banner_and_brings_it_back(): void
    {
        $this->publish();
        $this->admin->dismissNote('update.available.1.4.3');
        $this->admin->dismissNote('updates.safe');

        $this->actingAs($this->admin)->get('/admin/profile')->assertOk()
            ->assertSee('You have hidden 2 Good to know notes.')
            ->assertSee('update.available.1.4.3')
            ->assertSee(route('admin.notes.restore-one', 'update.available.1.4.3'), false);

        $this->actingAs($this->admin)->post('/admin/notes/update.available.1.4.3/restore')->assertRedirect();

        $this->assertSame(['updates.safe'], $this->admin->fresh()->dismissed_notes);
        $this->assertNotNull($this->banner($this->page($this->admin)));
    }

    // ---------- the dot in the menu ----------

    public function test_the_menu_dot_takes_the_colour_and_the_words_of_the_level(): void
    {
        $levels = [
            'required' => [['security' => $this->security()], 'Security update available'],
            'recommended' => [['security' => $this->security(['level' => 'recommended'])], 'Recommended update available'],
            'available' => [[], 'Update available'],
        ];

        foreach ($levels as $level => [$manifest, $label]) {
            $this->publish($manifest);

            $html = $this->page($this->admin);
            $dot = $this->xpath($html)->query('//a[contains(@href, "/admin/updates")]//span[contains(@class, "dot-new")]')->item(0);

            $this->assertNotNull($dot, "{$level}: the Updates entry carries a dot");
            $this->assertSame($level, $dot->getAttribute('data-level'));
            $this->assertSame($label, $dot->getAttribute('aria-label'));
            $this->assertSame('img', $dot->getAttribute('role'));
            $this->assertSame(['level' => $level, 'label' => $label], app(UpdateNotice::class)->dot());
        }

        // Amber is the dot's own colour; red and blue are set per level.
        $this->assertStringContainsString('.dot-new[data-level=required]{color:var(--red)}', $html);
        $this->assertStringContainsString('.dot-new[data-level=available]{color:var(--blue)}', $html);
    }

    // ---------- the Updates screen ----------

    public function test_the_updates_screen_lists_what_a_required_update_closes(): void
    {
        $this->publish(['security' => $this->security(['advisories' => [
            $this->advisory(),
            $this->advisory(['id' => 'CVE-2026-142611', 'title' => 'Validation bypass with an empty array key', 'impact' => 'Reachable through the forms in this admin.', 'severity' => 'medium']),
            ['id' => 'PHAROS-2026-01', 'title' => 'Own issue', 'impact' => 'Only after sign in.', 'severity' => 'critical'],
            $this->advisory(['id' => 'CVE-2026-1', 'severity' => 'low']),
        ]])]);

        $html = $this->page($this->admin, '/admin/updates');
        $xpath = $this->xpath($html);

        $kpis = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " op-kpi ")]');
        $this->assertSame('op-kpi bad', trim($kpis->item(0)->getAttribute('class')));
        $this->assertStringContainsString('Security update available', $this->text($kpis->item(0)));
        $this->assertStringNotContainsString('An update is available', $this->text($kpis->item(0)));
        $this->assertStringContainsString('Released 2026-12-01 · security release', $this->text($kpis->item(1)));

        $card = $xpath->query('//section[@id="security-fixes"]')->item(0);
        $this->assertSame('Security fixes in 1.4.3', $this->text($xpath->query('.//h3', $card)->item(0)));
        $this->assertSame('You run 1.4.2 · closed in 1.4.3', $this->text($xpath->query('.//span[@class="hint"]', $card)->item(0)));
        $this->assertSame(
            ['Advisory', 'What it is', 'What it means for this installation', 'Severity'],
            array_map(fn ($th) => $this->text($th), iterator_to_array($xpath->query('.//table[@class="op-table"]//th', $card))),
        );

        $rows = $xpath->query('.//tbody/tr', $card);
        $this->assertSame(4, $rows->length);
        $cells = $xpath->query('./td', $rows->item(0));
        $this->assertSame('CVE-2026-142612', $this->text($xpath->query('./b[@class="mono"]', $cells->item(0))->item(0)));
        $this->assertSame('laravel/framework', $this->text($xpath->query('./span[@class="sub mono"]', $cells->item(0))->item(0)));
        $this->assertStringContainsString('white-space:nowrap', $cells->item(0)->getAttribute('style'));
        $this->assertSame('Denial of service through a crafted JSON request body', $this->text($cells->item(1)));
        $this->assertSame('Anyone who can reach your status page can make it stop answering. No sign in needed.', $this->text($cells->item(2)));

        $pills = array_map(
            fn ($pill) => [$pill->getAttribute('class'), $this->text($pill)],
            iterator_to_array($xpath->query('.//tbody//td[4]/span', $card)),
        );
        $this->assertSame([['ix-state b', 'High'], ['ix-state w', 'Medium'], ['ix-state b', 'Critical'], ['ix-state w', 'Low']], $pills);
        // An advisory about Pharos itself names no package.
        $this->assertSame(0, $xpath->query('./td[1]/span', $rows->item(2))->length);

        // The card sits above the release notes, and the Install card says what kind of update this is.
        $this->assertLessThan(strpos($html, 'What is in'), strpos($html, 'id="security-fixes"'));
        $pill = $xpath->query('//section[contains(@class, "op-card")]/header[h3[normalize-space()="Install"]]/span')->item(0);
        $this->assertSame('ix-state b', $pill->getAttribute('class'));
        $this->assertSame('Security update', $this->text($pill));
    }

    public function test_the_updates_screen_for_a_recommended_update(): void
    {
        $this->publish(['security' => $this->security(['level' => 'recommended', 'advisories' => [$this->advisory(['severity' => 'medium'])]])]);

        $html = $this->page($this->admin, '/admin/updates');
        $xpath = $this->xpath($html);

        $installed = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " op-kpi ")]')->item(0);
        $this->assertSame('op-kpi warn', trim($installed->getAttribute('class')));
        $this->assertStringContainsString('Recommended update available', $this->text($installed));
        $this->assertStringContainsString('· security release', $html);
        $this->assertStringContainsString('Security fixes in 1.4.3', $html);

        $pill = $xpath->query('//section[contains(@class, "op-card")]/header[h3[normalize-space()="Install"]]/span')->item(0);
        $this->assertSame('ix-state w', $pill->getAttribute('class'));
        $this->assertSame('Recommended update', $this->text($pill));
    }

    public function test_the_updates_screen_for_an_ordinary_update_is_as_it_was(): void
    {
        $this->publish();

        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()
            ->assertSee('class="op-kpi warn"', false)
            ->assertSee('An update is available')
            ->assertSee('1.4.3 available')
            ->assertDontSee('security release')
            ->assertDontSee('Security fixes in')
            ->assertDontSee('id="security-fixes"', false);
    }

    /** Every advisory is explained on the public security page: under the fixes when there are some, quietly otherwise. */
    public function test_the_updates_screen_links_to_the_security_page(): void
    {
        config(['pharos.security_url' => 'https://pharosstatus.app/security']);
        $sentence = 'Every advisory and what it means for Pharos is on the <a href="https://pharosstatus.app/security" target="_blank" rel="noopener">security page</a>.';

        $this->publish(['security' => $this->security()]);
        $html = $this->page($this->admin, '/admin/updates');
        $this->assertSame(1, substr_count($html, $sentence));
        $this->assertSame(1, $this->xpath($html)->query('//section[@id="security-fixes"]//a[@href="https://pharosstatus.app/security"]')->length);

        $this->publish();
        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()->assertSee($sentence, false)->assertDontSee('id="security-fixes"', false);

        // Empty takes the link out, as with the other pharosstatus.app addresses.
        config(['pharos.security_url' => '']);
        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()->assertDontSee('pharosstatus.app/security');
    }

    public function test_the_updates_screen_drops_the_security_card_once_the_fix_is_installed(): void
    {
        config(['pharos.version' => '1.4.3']);
        $this->publish(['version' => '1.4.4', 'security' => $this->security()]);

        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()
            ->assertSee('An update is available')
            ->assertSee('1.4.4 available')
            ->assertDontSee('Security fixes in')
            ->assertDontSee('security release');
    }

    // ---------- signing a manifest with the block ----------

    public function test_the_signing_command_adds_a_security_block_from_a_file(): void
    {
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/key.hex', sodium_bin2hex($this->secret));
        File::put($this->dir.'/pharos-1.4.3.zip', 'release');
        File::put($this->dir.'/security.json', json_encode($this->security()));
        $sign = fn (array $extra = []) => Artisan::call('pharos:release:sign', [
            'version' => '1.4.3', 'url' => 'https://releases.example.net/pharos-1.4.3.zip',
            'archive' => $this->dir.'/pharos-1.4.3.zip', '--key' => $this->dir.'/key.hex',
        ] + $extra);

        $this->assertSame(0, $sign(['--security' => $this->dir.'/security.json']));
        $manifest = app(Updater::class)->verify(trim(Artisan::output()));
        $this->assertSame('1.4.3', $manifest['version']);
        $this->assertSame(ReleaseSecurity::parse($this->security(), '1.4.3'), $manifest['security']);

        // Without the option the manifest is what it always was.
        $this->assertSame(0, $sign());
        $this->assertArrayNotHasKey('security', app(Updater::class)->verify(trim(Artisan::output())));
    }

    public function test_the_signing_command_refuses_a_block_installations_would_ignore(): void
    {
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/key.hex', sodium_bin2hex($this->secret));
        File::put($this->dir.'/pharos-1.4.3.zip', 'release');
        $sign = fn (string $file) => Artisan::call('pharos:release:sign', [
            'version' => '1.4.3', 'url' => 'https://releases.example.net/pharos-1.4.3.zip',
            'archive' => $this->dir.'/pharos-1.4.3.zip', '--key' => $this->dir.'/key.hex',
            '--security' => $this->dir.'/'.$file,
        ]);

        File::put($this->dir.'/bad-level.json', json_encode($this->security(['level' => 'urgent'])));
        $this->assertSame(1, $sign('bad-level.json'));
        $this->assertStringContainsString('level must be one of: required, recommended.', Artisan::output());

        File::put($this->dir.'/beyond.json', json_encode($this->security(['fixed_in' => '1.5.0'])));
        $this->assertSame(1, $sign('beyond.json'));
        $this->assertStringContainsString('fixed_in (1.5.0) is higher than the release itself (1.4.3).', Artisan::output());

        File::put($this->dir.'/broken.json', '{"fixed_in": ');
        $this->assertSame(1, $sign('broken.json'));
        $this->assertStringContainsString('is not a JSON object', Artisan::output());

        $this->assertSame(1, $sign('missing.json'));
        $this->assertStringContainsString('Cannot read', Artisan::output());
    }

    // ---------- the support period (CRA art. 13(19)) ----------

    public function test_a_well_formed_support_month_is_kept_and_named_on_updates(): void
    {
        $this->publish(['support_until' => '2032-12']);

        $this->assertSame('2032-12', app(Updater::class)->latest()['support_until']);
        $this->assertSame(['until' => '2032-12', 'month' => 'December 2032', 'ended' => false], app(UpdateNotice::class)->support());
        $this->assertStringContainsString('Security fixes until at least December 2032.', $this->page($this->admin, '/admin/updates'));
    }

    public function test_a_malformed_support_month_is_dropped_and_the_manifest_stays_valid(): void
    {
        foreach (['2032-13', '2032-1', 'December 2032', '1999-12', "2032-12\n", ' 2032-12', 2032, ['2032-12'], null] as $bad) {
            $this->publish(['support_until' => $bad]);

            $latest = app(Updater::class)->latest();
            $this->assertSame('1.4.3', $latest['version'] ?? null, 'a bad month must not hide the update: '.json_encode($bad));
            $this->assertArrayNotHasKey('support_until', $latest);
            $this->assertNull(app(UpdateNotice::class)->support());
        }

        $this->assertStringNotContainsString('Security fixes until', $this->page($this->admin, '/admin/updates'));
    }

    public function test_no_support_notice_while_support_lasts(): void
    {
        config(['pharos.version' => '1.4.3']);
        $this->publish(['support_until' => '2032-12']);

        $this->assertNull(app(UpdateNotice::class)->supportBanner($this->admin, request()));
        $this->assertNull($this->banner($this->page($this->admin)));
    }

    public function test_once_support_ended_every_admin_screen_says_so_until_hidden(): void
    {
        config(['pharos.version' => '1.4.3']);
        $this->publish(['support_until' => '2032-12']);
        $this->travelTo(CarbonImmutable::parse('2033-01-01T00:00:01Z'));

        $html = $this->page($this->admin);
        $banner = $this->banner($html);
        $xpath = new \DOMXPath($banner->ownerDocument);

        $this->assertSame('upd amber', $banner->getAttribute('class'));
        $this->assertSame('support-ended', $banner->getAttribute('data-upd'));
        $this->assertSame('Security support ended', $this->text($xpath->query('.//*[@class="upd-k"]', $banner)->item(0)));
        $this->assertSame('Pharos no longer receives security fixes', $this->text($xpath->query('.//*[@class="upd-t"]', $banner)->item(0)));
        $this->assertSame('Security support for Pharos ended in December 2032. You are running 1.4.3.', $this->text($xpath->query('.//*[@class="upd-s"]', $banner)->item(0)));
        $this->assertSame('update.support-ended.2032-12', $banner->getAttribute('data-note'));

        // Not on Updates itself, which says it in its own words.
        $updates = $this->page($this->admin, '/admin/updates');
        $this->assertNull($this->banner($updates));
        $this->assertStringContainsString('Security support for Pharos ended in December 2032.', $updates);

        // Hidden per person, like the other notices.
        $second = $this->secondAdmin();
        $this->actingAs($this->admin)->postJson('/admin/notes/update.support-ended.2032-12/dismiss')->assertNoContent();
        $this->assertNull($this->banner($this->page($this->admin)));
        // AuthenticateSession would treat the second person as a hijack of the first's session.
        $this->flushSession();
        $this->assertSame('support-ended', $this->banner($this->page($second))->getAttribute('data-upd'));
    }

    public function test_the_end_of_support_stays_known_when_the_release_server_is_gone(): void
    {
        $this->publish(['support_until' => '2032-12']);
        app(Updater::class)->latest();
        $this->travelTo(CarbonImmutable::parse('2033-02-01T00:00:00Z'));
        Cache::flush();
        Http::swap(new Factory);
        Http::fake(fn () => Http::response('Gone', 503));

        $this->assertNull(app(Updater::class)->latest());
        $this->assertTrue(app(UpdateNotice::class)->support()['ended']);
    }

    public function test_the_last_day_of_the_support_month_still_counts(): void
    {
        config(['pharos.version' => '1.4.3']);
        $this->publish(['support_until' => '2032-12']);
        $this->travelTo(CarbonImmutable::parse('2032-12-31T23:59:59Z'));

        $this->assertFalse(app(UpdateNotice::class)->support()['ended']);
        $this->assertNull($this->banner($this->page($this->admin)));
    }

    public function test_an_update_notice_wins_over_the_support_notice(): void
    {
        $this->publish(['support_until' => '2032-12']);
        $this->travelTo(CarbonImmutable::parse('2033-02-01T00:00:00Z'));

        $this->assertSame('available', $this->banner($this->page($this->admin))->getAttribute('data-upd'));
    }

    public function test_the_support_month_is_in_the_language_of_the_admin(): void
    {
        $this->admin->forceFill(['locale' => 'nl'])->save();
        $this->publish(['support_until' => '2032-12']);

        $this->assertStringContainsString('december 2032', $this->page($this->admin, '/admin/updates'));
    }

    public function test_the_signing_command_adds_the_support_month(): void
    {
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/key.hex', sodium_bin2hex($this->secret));
        File::put($this->dir.'/pharos-1.4.3.zip', 'release');
        $sign = fn (array $extra = []) => Artisan::call('pharos:release:sign', [
            'version' => '1.4.3', 'url' => 'https://releases.example.net/pharos-1.4.3.zip',
            'archive' => $this->dir.'/pharos-1.4.3.zip', '--key' => $this->dir.'/key.hex',
        ] + $extra);

        $this->assertSame(0, $sign(['--support-until' => '2032-12']));
        $this->assertSame('2032-12', app(Updater::class)->verify(trim(Artisan::output()))['support_until']);

        $this->assertSame(1, $sign(['--support-until' => 'December 2032']));
        $this->assertStringContainsString('--support-until', Artisan::output());

        $this->assertSame(0, $sign());
        $this->assertArrayNotHasKey('support_until', app(Updater::class)->verify(trim(Artisan::output())));
    }
}
