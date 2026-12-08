<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\ServerSample;
use App\Models\UptimeDay;
use App\Services\CheckRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Limits, "Too high for" and "No report for": the server goes through the same path as a check. */
class ServerAgentRulesTest extends TestCase
{
    use RefreshDatabase, ServerAgentHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** One report a minute with this CPU use, starting at the current test time. */
    private function minutes(string $key, array $cpu): void
    {
        foreach ($cpu as $value) {
            $this->report($key, ['cpu' => $value])->assertNoContent();
            Carbon::setTestNow(now()->addMinute());
        }
    }

    public function test_a_short_peak_changes_nothing(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();

        $this->minutes($key, [97, 97, 97, 97, 20]);

        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_above_the_limit_for_too_high_minutes_degrades_and_opens_an_incident(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();

        $this->minutes($key, [90, 90, 90, 90, 90]);
        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);
        $this->minutes($key, [90]);

        $this->assertSame(ComponentStatus::PerformanceIssues, $server->fresh()->status);
        $incident = Incident::sole();
        $this->assertSame('db-01: CPU above 85%', $incident->name);
        $this->assertSame('limit:'.$server->id, $incident->grouping_key);
        $this->assertTrue($incident->auto_resolve);
        $this->assertSame('check', $incident->source);
        $this->assertSame('2026-12-08 12:00:00', $incident->occurred_at->utc()->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('db-01', $incident->updates()->first()->message);
        $this->assertTrue((bool) $incident->updates()->first()->automatic);
        // A day with a degraded server colours its cell, as a slow check does.
        $this->assertSame(ComponentStatus::PerformanceIssues, UptimeDay::where('component_id', $server->id)->sole()->worst_status);

        // Back under the limit: three reports in a row close it.
        $this->minutes($key, [20, 20]);
        $this->assertNull($incident->fresh()->resolved_at);
        $this->assertSame(ComponentStatus::PerformanceIssues, $server->fresh()->status);
        $this->minutes($key, [20]);
        $this->assertSame(IncidentStatus::Resolved, $incident->fresh()->status);
        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);
    }

    public function test_above_the_outage_limit_is_a_partial_outage(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server('db-01', ['too_high_minutes' => 2]);

        $this->minutes($key, [99, 99, 99]);

        $this->assertSame(ComponentStatus::PartialOutage, $server->fresh()->status);
    }

    public function test_only_change_the_status_opens_no_incident(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server('db-01', ['too_high_minutes' => 1, 'too_high_incident' => 0]);

        $this->minutes($key, [90, 90]);

        $this->assertSame(ComponentStatus::PerformanceIssues, $server->fresh()->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_an_empty_limit_only_shows_the_number(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server('db-01', ['cpu_degraded' => '', 'cpu_outage' => '', 'too_high_minutes' => 1]);

        $this->minutes($key, [100, 100, 100]);

        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);
        $this->assertNull($server->serverAgent->fresh()->cpu_degraded);
    }

    public function test_the_disk_to_watch_decides_which_disk_counts(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server('db-01', ['disk_mount' => '/var/lib/mysql']);

        $this->report($key)->assertNoContent();

        $this->assertSame(100, ServerSample::where('component_id', $server->id)->sole()->disk);
    }

    public function test_no_report_for_the_set_minutes_is_down_and_one_report_brings_it_back(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();
        $this->report($key)->assertNoContent();
        $runner = app(CheckRunner::class);

        foreach ([1, 2, 3] as $minute) {
            Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00')->addMinutes($minute));
            $runner->runDue();
        }
        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);

        Carbon::setTestNow('2026-12-08 12:04:00');
        $runner->runDue();
        $this->assertSame(ComponentStatus::MajorOutage, $server->fresh()->status);
        $incident = Incident::sole();
        $this->assertSame('check:'.$server->id, $incident->grouping_key);
        $this->assertStringContainsString('stopped reporting', $incident->updates()->first()->message);

        Carbon::setTestNow('2026-12-08 12:10:00');
        $this->report($key)->assertNoContent();
        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);
        $this->assertSame(IncidentStatus::Resolved, $incident->fresh()->status);
    }

    public function test_a_server_that_never_reported_is_not_judged(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server] = $this->server();

        Carbon::setTestNow('2026-12-08 13:00:00');
        app(CheckRunner::class)->runDue();

        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_the_strip_says_how_long_a_measure_is_above_its_limit(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();
        $this->report($key, ['disks' => self::FULL_DISKS])->assertNoContent();
        Carbon::setTestNow('2026-12-08 12:12:00');
        $this->report($key, ['disks' => self::FULL_DISKS])->assertNoContent();

        $this->actingAs($this->admin())->get('/admin/components')->assertOk()
            ->assertSee('Checked by Pharos · agent', false)
            ->assertSee('12 min above 90%')
            ->assertSee('limit 85%')
            ->assertSee('54°C', false);
    }

    public function test_samples_are_pruned_with_the_check_results(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();
        $this->report($key)->assertNoContent();
        Carbon::setTestNow(now()->addDays((int) config('pharos.check_result_days') + 1));
        $this->report($key)->assertNoContent();

        $this->assertSame(1, ServerSample::prune());
        $this->assertSame(1, ServerSample::where('component_id', $server->id)->count());
        $this->artisan('schedule:list')->expectsOutputToContain('prune-server-samples')->assertSuccessful();
    }

    public function test_samples_older_than_two_days_are_thinned_to_one_per_quarter_hour(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server] = $this->server();
        $row = fn (string $at, ?int $cpu, ?int $temp) => ['component_id' => $server->id, 'reported_at' => $at, 'cpu' => $cpu, 'ram' => 500, 'disk' => 700, 'temp' => $temp];
        ServerSample::insert([
            $row('2026-12-05 10:00:00', 100, null), $row('2026-12-05 10:01:00', 300, null), $row('2026-12-05 10:14:59', 200, null),
            $row('2026-12-05 10:15:00', 400, 500),
            $row('2026-12-07 11:00:00', 100, null), $row('2026-12-07 11:01:00', 300, null),
        ]);

        $this->assertSame(2, ServerSample::thin());
        $this->assertSame(0, ServerSample::thin());

        $old = ServerSample::where('reported_at', '<', '2026-12-06')->orderBy('reported_at')->get();
        $this->assertSame([[200, 500, null], [400, 500, 500]], $old->map(fn ($s) => [$s->cpu, $s->ram, $s->temp])->all());
        $this->assertSame(2, ServerSample::where('reported_at', '>', '2026-12-07')->count());
        $this->artisan('schedule:list')->expectsOutputToContain('thin-server-samples')->assertSuccessful();
    }
}
