<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\ServerSample;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Services\PrivatePages;
use App\Services\ServerLines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** A server with public numbers: CPU and RAM over 24 hours on the public page, in place of 90 days of uptime. */
class ServerLinesTest extends TestCase
{
    use RefreshDatabase, ServerAgentHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        // Two minutes into a five minute point: the window runs from 12:05 yesterday to 12:05 today.
        Carbon::setTestNow('2026-12-08 12:02:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_server_with_public_numbers_shows_its_24_hours_instead_of_the_bars(): void
    {
        [$server, $key] = $this->server();
        $this->samples($server, '2026-12-08 10:00:00', 60, cpu: 40.0, ram: 50.0);
        $this->report($key, ['disks' => self::FULL_DISKS])->assertNoContent();
        $server->serverAgent->update(['show_numbers' => true]);
        auth()->logout();

        $row = $this->row($this->get('/')->assertOk()->getContent(), $server);

        $this->assertStringContainsString('<svg class="sl-svg" role="img" aria-label="db-01, CPU and RAM use over the last 24 hours, in percent. Now: CPU 23%, RAM 61%." width="100%" height="100%" tabindex="0"', $row);
        $this->assertStringContainsString('class="sl-cpu"', $row);
        $this->assertStringContainsString('class="sl-ram"', $row);
        $this->assertStringContainsString('class="sl-fill"', $row);
        // The bars and the uptime are gone from this row; the time axis is its own, ending at now.
        $this->assertStringNotContainsString('class="track"', $row);
        $this->assertStringNotContainsString('100.00%', $row);
        $this->assertStringContainsString('<span class="end">Now</span>', $row);
        // CPU and RAM in the key, disk and temperature under the name, then the span of the chart.
        $this->assertStringContainsString('<div class="pc sl-key when"><span class="cpu"><i></i>CPU <b class="">23%</b></span><span class="ram"><i></i>RAM <b class="">61%</b></span></div>', $row);
        $this->assertMatchesRegularExpression('#<span class="desc mx when"><span class="p">Disk <b[^>]*>94%</b></span> <span class="sep">·</span> <span class="p">Temp <b[^>]*>54°C</b></span> <span class="sep">·</span> <span class="p">Last 24 hours</span></span>#u', $row);
    }

    public function test_a_server_without_public_numbers_keeps_its_bars_and_uptime(): void
    {
        [$server, $key] = $this->server();
        $this->samples($server, '2026-12-08 10:00:00', 60, cpu: 40.0, ram: 50.0);
        $this->report($key)->assertNoContent();
        $website = Component::create(['name' => 'Website']);
        auth()->logout();

        $html = $this->get('/')->assertOk()->assertDontSee('sl-svg')->assertDontSee('desc mx', false)->getContent();

        foreach ([$server, $website] as $component) {
            $row = $this->row($html, $component);
            $this->assertStringContainsString('<div class="track" aria-hidden="true">', $row);
            $this->assertMatchesRegularExpression('#<div class="pc">[^<]+</div>#', $row);
            $this->assertStringNotContainsString(' server"', $row);
        }
        $this->assertNull(app(ServerLines::class)->for($website));
    }

    public function test_five_minutes_without_a_report_break_the_line(): void
    {
        [$server] = $this->server();
        $server->serverAgent->update(['show_numbers' => true]);
        $this->samples($server, '2026-12-08 08:00:00', 30, cpu: 20.0, ram: 30.0);
        // 08:30 to 09:00 nothing, then 09:00 to 09:30 again; 10:00 is a report on its own.
        $this->samples($server, '2026-12-08 09:00:00', 30, cpu: 60.0, ram: 30.0);
        $this->samples($server, '2026-12-08 10:00:00', 1, cpu: 80.0, ram: 70.0);

        $lines = app(ServerLines::class)->for($server->fresh());

        $this->assertCount(2, $lines['cpu']['runs']);
        $this->assertCount(2, $lines['cpu']['fills']);
        $this->assertCount(2, $lines['ram']['runs']);
        // The point on its own has nothing to join, so it is a dot: 80% sits a fifth from the top.
        $this->assertSame([['x' => round(263.5 / 288 * 100, 3), 'y' => 20.0]], $lines['cpu']['dots']);
        $this->assertSame(30.0, $lines['ram']['dots'][0]['y']);

        // The window starts at 12:05 yesterday, so 08:00 is point 239 and 10:00 point 263.
        $cpu = $lines['data']['cpu'];
        $this->assertSame([20, 20, 20, 20, 20, 20], array_slice($cpu, 239, 6));
        $this->assertSame(array_fill(0, 6, null), array_slice($cpu, 245, 6));
        $this->assertSame([60, 60, 60, 60, 60, 60], array_slice($cpu, 251, 6));
        $this->assertNull($cpu[257]);
        $this->assertSame(80, $cpu[263]);
        $this->assertCount(288, $cpu);
        $this->assertCount(288 - 13, array_filter($cpu, fn (?int $v) => $v === null));

        // In the page: two paths, nothing drawn across the gap.
        auth()->logout();
        $row = $this->row($this->get('/')->assertOk()->getContent(), $server);
        $this->assertSame(2, substr_count($row, 'class="sl-cpu"'));
        $this->assertSame(1, substr_count($row, 'class="sl-dot cpu"'));
    }

    public function test_a_five_minute_point_is_the_average_of_its_reports(): void
    {
        [$server] = $this->server();
        $server->serverAgent->update(['show_numbers' => true]);
        foreach ([[10.0, 30.0], [20.0, 31.0], [60.0, 32.0]] as $minute => [$cpu, $ram]) {
            ServerSample::create(['component_id' => $server->id, 'reported_at' => Carbon::parse('2026-12-08 11:00:00')->addMinutes($minute), 'cpu' => (int) ($cpu * 10), 'ram' => (int) ($ram * 10)]);
        }

        $lines = app(ServerLines::class)->for($server->fresh());

        // 11:00 is point 275 of the window that starts at 12:05 yesterday: (10 + 20 + 60) / 3 and (30 + 31 + 32) / 3.
        $this->assertSame(30, $lines['data']['cpu'][275]);
        $this->assertSame(31, $lines['data']['ram'][275]);
        $this->assertSame([['x' => round(275.5 / 288 * 100, 3), 'y' => 70.0]], $lines['cpu']['dots']);
    }

    public function test_nothing_of_another_server_or_of_before_the_window_comes_in(): void
    {
        [$web] = $this->server('web-01');
        [$db] = $this->server('db-01');
        $web->serverAgent->update(['show_numbers' => true]);
        $this->samples($web, '2026-12-08 06:00:00', 120, cpu: 20.0, ram: 40.0);
        $this->samples($db, '2026-12-08 06:00:00', 120, cpu: 90.0, ram: 95.0);
        // Older than the 24 hours of the chart.
        $this->samples($web, '2026-12-07 11:00:00', 60, cpu: 77.0, ram: 77.0);

        $data = app(ServerLines::class)->for($web->fresh())['data'];

        $this->assertSame([20], array_values(array_unique(array_filter($data['cpu'], fn (?int $v) => $v !== null))));
        $this->assertSame([40], array_values(array_unique(array_filter($data['ram'], fn (?int $v) => $v !== null))));
        $this->assertNull(app(ServerLines::class)->for($db->fresh()));
    }

    public function test_a_server_that_stopped_has_no_numbers_of_now(): void
    {
        [$server, $key] = $this->server();
        $this->report($key)->assertNoContent();
        $server->serverAgent->update(['show_numbers' => true]);
        Carbon::setTestNow('2026-12-08 12:30:00');
        auth()->logout();

        $row = $this->row($this->get('/')->assertOk()->getContent(), $server);

        // The 12:02 report is still in the chart, but nothing is "now": the key only says which line is which.
        $this->assertStringContainsString('<div class="pc sl-key when"><span class="cpu"><i></i>CPU</span><span class="ram"><i></i>RAM</span></div>', $row);
        $this->assertStringContainsString('<span class="desc mx when"><span class="p">Last 24 hours</span></span>', $row);
        $this->assertStringContainsString('aria-label="db-01, CPU and RAM use over the last 24 hours, in percent."', $row);
        $this->assertStringContainsString('class="sl-dot cpu"', $row);
    }

    public function test_a_server_that_never_reported_says_so_in_the_chart(): void
    {
        [$server] = $this->server();
        $server->serverAgent->update(['show_numbers' => true]);
        auth()->logout();

        $row = $this->row($this->get('/')->assertOk()->getContent(), $server);

        $this->assertStringContainsString('No reports in the last 24 hours.</text>', $row);
        $this->assertStringContainsString('aria-label="db-01, CPU and RAM use over the last 24 hours, in percent. No reports in the last 24 hours."', $row);
        $this->assertStringNotContainsString('class="sl-cpu"', $row);
    }

    public function test_the_time_axis_and_the_readout_use_the_zone_of_the_installation(): void
    {
        Setting::put('app.timezone', 'Europe/Madrid');
        [$server] = $this->server();
        $server->serverAgent->update(['show_numbers' => true]);

        $lines = app(ServerLines::class)->for($server->fresh());

        // 12:02 UTC is 13:02 in Madrid; the window starts at 13:05 yesterday, so the first whole hour is 14:00.
        $this->assertSame(['14:00', '20:00', '02:00', '08:00'], array_column($lines['ticks'], 'label'));
        $this->assertSame([true, false, false, false], array_column($lines['ticks'], 'start'));
        $this->assertSame(round(55 / 1440 * 100, 2), $lines['ticks'][0]['x']);
        $this->assertSame('Europe/Madrid', $lines['data']['zone']);
        $this->assertSame(Carbon::parse('2026-12-07 23:00:00')->getTimestamp(), $lines['data']['today']);
        $this->assertSame(Carbon::parse('2026-12-07 12:05:00')->getTimestamp(), $lines['data']['start']);
        $this->assertSame(['today' => 'Today', 'yesterday' => 'Yesterday', 'cpu' => 'CPU', 'ram' => 'RAM', 'none' => 'No measurements'], $lines['data']['text']);
    }

    /** The live refresh brings the moving parts up to date in place, and two renders of the same moment are the same. */
    public function test_the_chart_updates_in_place_on_the_live_refresh(): void
    {
        [$server, $key] = $this->server();
        $this->samples($server, '2026-12-08 10:00:00', 60, cpu: 40.0, ram: 50.0);
        $this->report($key)->assertNoContent();
        $server->serverAgent->update(['show_numbers' => true]);
        auth()->logout();

        $row = $this->row($this->get('/')->assertOk()->getContent(), $server);

        $this->assertSame($row, $this->row($this->get('/')->assertOk()->getContent(), $server));
        foreach (['<span class="desc mx when">', '<div class="sl-plot when">', '<div class="pc sl-key when">', '<div class="sl-ticks when" aria-hidden="true">'] as $part) {
            $this->assertStringContainsString($part, $row);
        }
        // The row's status, which the refresh compares for news, is still on the row itself.
        $this->assertStringContainsString('data-live-key="component-'.$server->id.'" data-live-value="1"', $row);
        // The readout lives in the public page's own script, which the page loads.
        $this->get('/')->assertSee('assets/pharos-status.js', false);
        $this->assertStringContainsString("closest('svg.sl-svg')", (string) file_get_contents(public_path('assets/pharos-status.js')));
        $this->assertStringContainsString('.row.server{--room:40px;position:relative;z-index:1;background:var(--bg)', (string) file_get_contents(public_path('assets/pharos-status.css')));
    }

    public function test_a_private_page_keeps_the_chart_behind_its_lock(): void
    {
        [$server, $key] = $this->server();
        $this->report($key)->assertNoContent();
        $server->serverAgent->update(['show_numbers' => true]);
        $page = StatusPage::default();
        $page->forceFill(['is_published' => true, 'is_private' => true, 'private_password' => 'correct horse battery staple'])->save();
        PrivatePages::renewKey($page);
        // A visitor: no admin session, and no flash left from adding the server.
        auth()->logout();
        $this->flushSession();

        $this->get('/')->assertRedirect('/access');
        $this->get('/access?to=/')->assertOk()->assertSee('Enter the password')
            ->assertDontSee('db-01')->assertDontSee('sl-svg')->assertDontSee('data-lines', false);
    }

    /** One report a minute from $from, for $minutes minutes. */
    private function samples(Component $server, string $from, int $minutes, float $cpu, float $ram): void
    {
        $start = Carbon::parse($from);
        ServerSample::insert(array_map(fn (int $minute) => [
            'component_id' => $server->id,
            'reported_at' => $start->copy()->addMinutes($minute)->format('Y-m-d H:i:s'),
            'cpu' => (int) round($cpu * 10),
            'ram' => (int) round($ram * 10),
        ], range(0, $minutes - 1)));
    }

    /** The row of one component on the public page, up to the next row or the end of the chart. */
    private function row(string $html, Component $component): string
    {
        $found = preg_match('#<div class="row[^"]*" data-live-key="component-'.$component->id.'".*?(?=<div class="row|<details|<div class="axis|</section>)#s', $html, $match);
        $this->assertSame(1, $found, 'no row for '.$component->name);

        return $match[0];
    }
}
