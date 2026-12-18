<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\HostUpdater;
use App\Services\Localization;
use App\Services\UpdateNotice;
use App\Services\Updater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Install on a Docker host goes through the updater service of compose.yaml. The app
 * only ever writes one release number for it, and only after the signed manifest and
 * the version check passed; it learns that the updater is there from its heartbeat.
 */
class HostUpdaterTest extends TestCase
{
    use RefreshDatabase;

    protected string $secret;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        File::deleteDirectory(storage_path('app/testing-host'));

        config([
            'pharos.license_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($pair)),
            'pharos.version' => '1.0.0',
            'pharos.update.manifest_url' => 'https://releases.example.net/latest.json',
            'pharos.update.check_enabled' => true,
            'pharos.update.status_file' => storage_path('app/testing-host/ota/update-status.json'),
            'pharos.update.request_file' => storage_path('app/testing-host/ota/update-request.json'),
            'pharos.update.updater_dir' => storage_path('app/testing-host/updater'),
            'pharos.update.backups_dir' => storage_path('app/testing-host/backups'),
        ]);
        Cache::flush();

        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/testing-host'));
        parent::tearDown();
    }

    protected function manifest(array $overrides = []): string
    {
        $json = json_encode(array_merge([
            'purpose' => 'pharos-release',
            'version' => '1.1.0',
            'url' => 'https://releases.example.net/pharos-1.1.0.zip',
            'sha256' => str_repeat('a', 64),
            'notes' => 'Faster checks.',
            'released_at' => '2026-12-01',
        ], $overrides), JSON_UNESCAPED_SLASHES);
        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return $b64($json).'.'.$b64(sodium_crypto_sign_detached($json, $this->secret));
    }

    /** A container install, as the Docker entrypoint marks it. */
    protected function docker(): void
    {
        File::ensureDirectoryExists(dirname(config('pharos.update.status_file')));
        File::put(config('pharos.update.status_file'), json_encode(['host' => 'docker', 'version' => '1.0.0']));
    }

    /** What docker/updater.sh writes every 30 seconds. */
    protected function heartbeat(int $age = 5, string $problem = '', mixed $seenAt = null): void
    {
        File::ensureDirectoryExists(config('pharos.update.updater_dir'));
        File::put(config('pharos.update.updater_dir').'/updater.json', json_encode([
            'seen_at' => $seenAt ?? time() - $age, 'updater_version' => 1, 'image' => 'ghcr.io/solutionmax/pharos', 'problem' => $problem,
        ]));
    }

    protected function report(string $state, string $step, ?int $at = null, string $message = ''): void
    {
        File::ensureDirectoryExists(config('pharos.update.updater_dir'));
        File::put(config('pharos.update.updater_dir').'/update-progress.json', json_encode([
            'state' => $state, 'step' => $step, 'version' => '1.1.0', 'from' => '1.0.0', 'message' => $message, 'at' => $at ?? time(),
        ]));
    }

    protected function requestFile(): string
    {
        return config('pharos.update.request_file');
    }

    // ---------- is it there ----------

    public function test_without_a_heartbeat_the_updater_is_not_connected(): void
    {
        $this->docker();

        $this->assertFalse(app(Updater::class)->hostUpdaterConnected());
        $this->assertNull(app(Updater::class)->hostUpdater());
    }

    public function test_a_fresh_heartbeat_connects_and_an_old_or_odd_one_does_not(): void
    {
        $this->docker();

        $this->heartbeat(age: 10);
        $this->assertTrue(app(Updater::class)->hostUpdaterConnected());
        $this->assertTrue(app(Updater::class)->hostUpdaterReady());

        $this->heartbeat(age: 180);
        $this->assertFalse(app(Updater::class)->hostUpdaterConnected(), 'two minutes without a word is gone');

        $this->heartbeat(age: -600);
        $this->assertFalse(app(Updater::class)->hostUpdaterConnected(), 'a heartbeat from the future is a broken clock');

        $this->heartbeat(seenAt: 'yesterday');
        $this->assertFalse(app(Updater::class)->hostUpdaterConnected());

        File::put(config('pharos.update.updater_dir').'/updater.json', 'not json');
        $this->assertFalse(app(Updater::class)->hostUpdaterConnected());
    }

    public function test_a_heartbeat_means_nothing_on_an_install_that_is_not_in_docker(): void
    {
        $this->heartbeat();

        $this->assertFalse(app(Updater::class)->hostUpdaterConnected());
    }

    public function test_an_updater_that_reports_a_problem_is_connected_but_not_ready(): void
    {
        $this->docker();
        $this->heartbeat(problem: 'compose.yaml runs ghcr.io/solutionmax/pharos:1.0.0 for app or scheduler.');

        $this->assertTrue(app(Updater::class)->hostUpdaterConnected());
        $this->assertFalse(app(Updater::class)->hostUpdaterReady());
    }

    // ---------- asking it ----------

    public function test_install_asks_the_updater_for_exactly_the_signed_newer_version(): void
    {
        $this->docker();
        $this->heartbeat();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->actingAs($this->admin)->postJson('/admin/updates')
            ->assertStatus(202)
            ->assertJson(['ok' => true, 'host' => true, 'version' => '1.1.0']);

        $this->assertSame('{"version":"1.1.0"}', File::get($this->requestFile()));
        $this->assertSame('1.1.0', AuditEntry::where('action', 'update.requested')->firstOrFail()->changes['version']);
    }

    public function test_install_without_javascript_asks_too_and_says_so(): void
    {
        $this->docker();
        $this->heartbeat();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->actingAs($this->admin)->post('/admin/updates')
            ->assertRedirect('/admin/updates')
            ->assertSessionHas('status');
        $this->assertFileExists($this->requestFile());
    }

    public function test_install_asks_nothing_without_a_verified_manifest(): void
    {
        $this->docker();
        $this->heartbeat();
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $json = json_encode(['purpose' => 'pharos-release', 'version' => '9.9.9', 'url' => 'https://evil.example/x.zip', 'sha256' => str_repeat('b', 64)]);
        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        Http::fake(['releases.example.net/*' => Http::response($b64($json).'.'.$b64(sodium_crypto_sign_detached($json, $other)))]);

        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(422)->assertJson(['ok' => false]);
        $this->assertFileDoesNotExist($this->requestFile());
    }

    public function test_install_refuses_the_same_an_older_and_a_pre_release(): void
    {
        $this->docker();
        $this->heartbeat();

        foreach (['1.0.0' => 'Already on 1.0.0', '0.9.0' => 'Already on 1.0.0', '1.1.0-beta.1' => 'releases such as 1.5.1'] as $version => $says) {
            $result = app(HostUpdater::class)->request(json_decode(base64_decode(strtr(explode('.', $this->manifest(['version' => $version]))[0], '-_', '+/')), true));

            $this->assertFalse($result['ok'], $version);
            $this->assertStringContainsString($says, $result['message']);
            $this->assertFileDoesNotExist($this->requestFile());
        }
    }

    public function test_install_refuses_while_an_update_is_waiting_or_running(): void
    {
        $this->docker();
        $this->heartbeat();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(202);
        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(422)
            ->assertJson(['ok' => false, 'message' => 'An update is already running on the Docker host. Wait for it to finish.']);

        File::delete($this->requestFile());
        $this->report('running', 'pull');
        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(422);
    }

    public function test_install_refuses_when_the_updater_is_gone_or_reports_a_problem(): void
    {
        $this->docker();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->heartbeat(age: 600);
        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(422)->assertJson(['ok' => false]);

        $this->heartbeat(problem: 'There is no .env next to compose.yaml.');
        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(422)
            ->assertJsonFragment(['message' => 'The updater service cannot update this installation: There is no .env next to compose.yaml.']);

        $this->assertFileDoesNotExist($this->requestFile());
    }

    // ---------- the screen ----------

    public function test_the_screen_offers_install_when_the_updater_is_ready(): void
    {
        $this->docker();
        $this->heartbeat();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()
            ->assertSee('data-job="host"', false)
            ->assertSee('data-progress="'.route('admin.updates.host').'"', false)
            ->assertSee('Install 1.1.0')
            ->assertSee('ghcr.io/solutionmax/pharos:1.1.0')
            ->assertSee('Docker image, pulled by the updater service')
            ->assertDontSee('One step, once');
    }

    public function test_the_screen_explains_the_one_time_step_without_an_updater(): void
    {
        $this->docker();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()
            ->assertSee('Update on the Docker host.')
            ->assertSee('One step, once, and Install works here too.')
            ->assertSee('curl -fsSL https://pharosstatus.app/get | sh')
            ->assertSee('curl -fsSLo compose.yaml '.HostUpdater::COMPOSE_URL.' &amp;&amp; docker compose pull &amp;&amp; docker compose up -d', false)
            ->assertSee('docker compose pull &amp;&amp; docker compose up -d', false)
            ->assertDontSee('data-job="host"', false);
    }

    public function test_the_screen_names_the_problem_the_updater_reports(): void
    {
        $this->docker();
        $this->heartbeat(problem: 'compose.yaml runs ghcr.io/solutionmax/pharos:1.0.0 for app or scheduler.');
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()
            ->assertSee('The updater service runs, but cannot update this installation:')
            ->assertSee('compose.yaml runs ghcr.io/solutionmax/pharos:1.0.0 for app or scheduler.')
            ->assertDontSee('data-job="host"', false);
    }

    public function test_the_screen_shows_why_the_last_attempt_failed(): void
    {
        $this->docker();
        $this->heartbeat();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);
        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(202);
        File::delete($this->requestFile());
        $this->report('failed', 'rollback', message: '1.1.0 did not start: the app container reports unhealthy. 1.0.0 was put back and runs again.');

        $this->actingAs($this->admin)->get('/admin/updates')->assertOk()
            ->assertSee('The last attempt to install 1.1.0 did not work.')
            ->assertSee('1.0.0 was put back and runs again.')
            ->assertSee('data-job="host"', false);
    }

    public function test_the_banner_offers_install_instead_of_the_command_when_the_updater_is_ready(): void
    {
        $this->docker();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        app(Updater::class)->latest(fresh: true);
        $banner = fn () => app(UpdateNotice::class)->banner($this->admin, Request::create('/admin/components'));

        $this->assertSame([false, true], [$banner()['self_update'], $banner()['managed']]);

        $this->heartbeat();
        $this->assertSame([true, false], [$banner()['self_update'], $banner()['managed']]);
    }

    // ---------- following it ----------

    public function test_progress_waits_for_the_updater_then_reports_what_it_wrote(): void
    {
        $this->docker();
        $this->heartbeat();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);
        // An earlier update left its report behind: it says nothing about this one.
        $this->report('done', 'done', time() - 3600, 'Pharos 1.0.0 runs.');

        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(202);
        $waiting = $this->actingAs($this->admin)->getJson('/admin/updates/host')->assertOk();
        $this->assertStringContainsString('no-store', (string) $waiting->headers->get('Cache-Control'));
        $waiting->assertJson(['state' => 'waiting', 'stage' => 'request', 'target' => '1.1.0', 'from' => '1.0.0', 'current' => '1.0.0']);

        File::delete($this->requestFile());
        $this->report('running', 'pull', message: 'Pulling ghcr.io/solutionmax/pharos:1.1.0');
        $this->actingAs($this->admin)->getJson('/admin/updates/host')
            ->assertJson(['state' => 'running', 'stage' => 'pull', 'message' => 'Pulling ghcr.io/solutionmax/pharos:1.1.0']);

        // What the new container answers once it runs.
        config(['pharos.version' => '1.1.0']);
        $this->report('done', 'done', message: 'Pharos 1.1.0 runs.');
        $this->actingAs($this->admin)->getJson('/admin/updates/host')
            ->assertJson(['state' => 'done', 'stage' => 'done', 'current' => '1.1.0', 'message' => 'Pharos 1.1.0 runs.']);
    }

    public function test_progress_takes_only_what_the_updater_can_write(): void
    {
        $this->docker();
        $this->heartbeat();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);
        $this->actingAs($this->admin)->postJson('/admin/updates')->assertStatus(202);
        File::delete($this->requestFile());

        File::put(config('pharos.update.updater_dir').'/update-progress.json', json_encode(['state' => 'pwned', 'step' => 'pull', 'at' => time()]));
        $this->actingAs($this->admin)->getJson('/admin/updates/host')->assertJson(['state' => 'waiting']);

        // Running, but silent for a quarter of an hour: the updater stopped.
        $this->report('running', 'pull', time() + 1);
        $this->travel(20)->minutes();
        $this->actingAs($this->admin)->getJson('/admin/updates/host')->assertJson(['state' => 'failed', 'stage' => 'pull']);
    }

    public function test_progress_is_for_signed_in_admins_of_a_docker_install(): void
    {
        $this->get('/admin/updates/host')->assertRedirect('/admin/login');
        $this->actingAs($this->admin)->getJson('/admin/updates/host')->assertNotFound();

        $this->docker();
        $this->actingAs($this->admin)->getJson('/admin/updates/host')->assertOk()->assertJson(['state' => 'idle']);
    }

    // ---------- the command line ----------

    public function test_pharos_update_in_the_container_asks_the_updater_too(): void
    {
        $this->docker();
        $this->heartbeat();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->artisan('pharos:update')
            ->expectsConfirmation('Ask the updater service to install 1.1.0 now?', 'yes')
            ->expectsOutputToContain('Asked the updater service to install 1.1.0.')
            ->expectsOutputToContain('docker compose logs -f updater')
            ->assertSuccessful();
        $this->assertSame('{"version":"1.1.0"}', File::get($this->requestFile()));
    }

    public function test_pharos_update_without_an_updater_prints_the_host_command(): void
    {
        $this->docker();
        Http::fake(['releases.example.net/*' => Http::response($this->manifest())]);

        $this->artisan('pharos:update')
            ->expectsOutputToContain('no updater service is connected')
            ->expectsOutputToContain('docker compose pull && docker compose up -d')
            ->assertSuccessful();
        $this->assertFileDoesNotExist($this->requestFile());
    }

    // ---------- words ----------

    public function test_every_new_line_on_the_screen_has_a_translation(): void
    {
        $keys = [
            'Docker image, pulled by the updater service',
            'Install hands the release number to the updater service on the Docker host.',
            'It pulls :image, restarts the app and the scheduler, and starts the version you run now again if the new one does not come up healthy.',
            'Your SQLite database is copied to :folder first.',
            'Your database is copied to storage/app/backups first when it is MySQL; take a dump yourself for any other database, because the update runs migrations.',
            'The last attempt to install :version did not work.',
            'The updater service pulls the new image and restarts the app and the scheduler: Pharos is <strong>unavailable for about a minute</strong>. Your settings and data stay on their volumes, and a copy of the database is made first.',
            'The updater service runs, but cannot update this installation:',
            'One step, once, and Install works here too.',
            'The updater service in the current compose.yaml installs a release when you press Install. To add it on the Docker host:',
            'Installed with the installer: run it again.',
            'Installed from a clone of the repository: in that directory run',
            'Only compose.yaml and .env: in their directory run',
            'Or update by hand, as before.',
            'Before an update through the updater service the database is copied to :folder; the newest copy: :file.',
            'This installation does not run in Docker, so there is no updater service to ask.',
            'No updater service is connected. Add it once with the new compose.yaml (see the Updates screen), or on the Docker host run docker compose pull && docker compose up -d in the directory containing compose.yaml.',
            'The updater service cannot update this installation: :problem',
            'The updater service installs releases such as 1.5.1, not :version.',
            'Already on :current; the release server offers :version.',
            'An update is already running on the Docker host. Wait for it to finish.',
            'The database could not be copied, so the update was not started: :error',
            'Asked the updater service to install :version. The app restarts in a minute.',
            'Waiting for the updater service to take the request.',
            'The updater service did not take the request. On the Docker host, docker compose logs updater says why.',
            'The updater service stopped reporting during the update. On the Docker host, docker compose logs updater says why.',
        ];

        foreach (array_keys(Localization::LANGUAGES) as $locale) {
            $lines = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $lines, "$key is missing in $locale.json");
                $this->assertNotSame('', trim($lines[$key]), "$key is empty in $locale.json");
            }
        }
    }
}
