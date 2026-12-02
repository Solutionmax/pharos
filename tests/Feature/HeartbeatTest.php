<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Heartbeat;
use App\Services\InstallSettings;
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

    public function test_it_sends_only_the_version_once_a_day(): void
    {
        $this->assertTrue(app(Heartbeat::class)->send());
        $this->assertFalse(app(Heartbeat::class)->send());

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === self::URL && $r->data() === ['version' => config('pharos.version')]);

        $this->travel(1)->days();
        $this->assertTrue(app(Heartbeat::class)->send());
        Http::assertSentCount(2);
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
