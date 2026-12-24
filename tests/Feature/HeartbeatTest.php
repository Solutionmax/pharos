<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\Setting;
use App\Models\User;
use App\Services\Heartbeat;
use App\Services\InstallSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://releases.example.test/webhooks/heartbeat';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['pharos.update.heartbeat_url' => self::URL, 'pharos.update.manifest_url' => 'https://releases.example.test/latest.json', 'pharos.update.check_enabled' => true]);
        Http::fake([self::URL => Http::response('', 204)]);
    }

    public function test_it_sends_the_version_and_three_broad_words_once_a_day(): void
    {
        $this->assertTrue(app(Heartbeat::class)->send());
        $this->assertFalse(app(Heartbeat::class)->send());

        Http::assertSentCount(1);
        // a fresh zip install: no account yet, so no age, and no components
        Http::assertSent(fn (Request $r) => $r->url() === self::URL && $r->data() === ['version' => config('pharos.version'), 'type' => 'zip', 'size' => '0-5']);

        $this->travel(1)->days();
        $this->assertTrue(app(Heartbeat::class)->send());
        Http::assertSentCount(2);
    }

    public function test_an_hour_without_a_signal_is_no_failed_task_in_the_log(): void
    {
        $task = collect(app(Schedule::class)->events())->firstOrFail(fn ($event) => $event->description === 'heartbeat');

        $task->run(app());
        $this->assertSame(0, $task->exitCode, 'the hour that sends');
        $task->run(app());
        $this->assertSame(0, $task->exitCode, 'a later hour of the same day');

        Cache::flush();
        config(['pharos.update.check_enabled' => false]);
        $task->run(app());
        $this->assertSame(0, $task->exitCode, 'switched off');

        Http::assertSentCount(1);
    }

    public function test_the_payload_holds_nothing_that_tells_installs_apart(): void
    {
        User::factory()->create(['email' => 'owner@example.com', 'name' => 'Owner']);
        Component::create(['name' => 'Checkout API']);

        $sent = app(Heartbeat::class)->payload();

        $this->assertSame(['version', 'type', 'age', 'size'], array_keys($sent));
        $flat = json_encode($sent);
        foreach (['example.com', 'Owner', 'Checkout', (string) config('app.url')] as $private) {
            $this->assertStringNotContainsString($private, $flat);
        }
    }

    public function test_the_type_comes_from_the_install(): void
    {
        $this->assertSame('zip', app(Heartbeat::class)->payload()['type']);

        foreach (['installer', 'dokploy', 'docker'] as $type) {
            config(['pharos.update.install_type' => $type]);
            $this->assertSame($type, app(Heartbeat::class)->payload()['type']);
        }

        // an unknown word is not passed on; a container written by the Docker entrypoint is docker
        config(['pharos.update.install_type' => 'kubernetes', 'pharos.update.status_file' => $file = tempnam(sys_get_temp_dir(), 'ota')]);
        try {
            $this->assertSame('docker', app(Heartbeat::class)->payload()['type']);
        } finally {
            unlink($file);
        }
    }

    public function test_the_age_counts_from_the_first_account_in_four_bands(): void
    {
        $this->travelTo('2027-01-20 12:00:00');
        $user = User::factory()->create();

        foreach (['2027-01-14 12:00:00' => '0-1w', '2027-01-13 11:00:00' => '1-4w', '2026-12-24 12:00:00' => '1-4w', '2026-12-23 11:00:00' => '1-3m',
            '2026-10-22 12:00:00' => '1-3m', '2026-10-21 11:00:00' => '3m+', '2024-05-01 00:00:00' => '3m+'] as $made => $band) {
            $user->forceFill(['created_at' => $made])->save();
            $this->assertSame($band, app(Heartbeat::class)->payload()['age'], $made);
        }
    }

    public function test_the_size_is_the_number_of_components_in_three_bands(): void
    {
        foreach ([5 => '0-5', 6 => '6-20', 20 => '6-20', 21 => '21+'] as $total => $band) {
            while (Component::count() < $total) {
                Component::create(['name' => 'C'.Component::count()]);
            }
            $this->assertSame($band, app(Heartbeat::class)->payload()['size'], (string) $total);
        }
    }

    public function test_the_update_check_switch_stops_it(): void
    {
        Setting::put(InstallSettings::UPDATE_CHECK, '0');
        $this->assertFalse(app(Heartbeat::class)->send());
        Http::assertNothingSent();
    }

    public function test_an_empty_address_or_no_update_server_stops_it(): void
    {
        config(['pharos.update.heartbeat_url' => '']);
        $this->assertFalse(app(Heartbeat::class)->send());
        config(['pharos.update.heartbeat_url' => self::URL, 'pharos.update.manifest_url' => '']);
        $this->assertFalse(app(Heartbeat::class)->send());
        Http::assertNothingSent();
    }

    public function test_a_failed_send_is_tried_again_the_next_hour(): void
    {
        $url = 'https://releases.example.test/webhooks/heartbeat-retry'; // the fake from setUp would answer first
        config(['pharos.update.heartbeat_url' => $url]);
        Http::fake([$url => Http::sequence()->push('', 503)->push('', 204)]);

        $this->assertFalse(app(Heartbeat::class)->send());
        $this->assertTrue(app(Heartbeat::class)->send());
        $this->assertFalse(app(Heartbeat::class)->send());

        Http::assertSentCount(2);
    }

    public function test_an_unreachable_server_is_no_error(): void
    {
        Http::fake([self::URL => fn () => throw new ConnectionException('down')]);
        $this->assertFalse(app(Heartbeat::class)->send());
    }

    public function test_the_scheduler_asks_every_hour(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('heartbeat')->assertSuccessful();
    }
}
