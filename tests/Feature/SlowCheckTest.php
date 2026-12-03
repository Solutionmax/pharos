<?php

namespace Tests\Feature;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Enums\Impact;
use App\Enums\IncidentStatus;
use App\Models\Check;
use App\Models\CheckResult;
use App\Models\Component;
use App\Models\Incident;
use App\Models\UptimeDay;
use App\Services\CheckRunner;
use App\Services\OutgoingWebhook;
use App\Services\Probe;
use App\Services\ProbeResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Probe stub that answers with the next response time from a list; null is a failed attempt. */
class TimedProbe extends Probe
{
    public int $attempts = 0;

    /** @param  list<int|null>  $times */
    public function __construct(public array $times) {}

    public function run(Check $check): ProbeResult
    {
        $ms = $this->times[$this->attempts++] ?? null;

        return $ms === null ? new ProbeResult(false, null, 'No response') : new ProbeResult(true, $ms, 'HTTP 200');
    }
}

/** A check that answers, but too slowly, counts as degraded and not as healthy. */
class SlowCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function makeCheck(array $attributes = []): Check
    {
        $component = Component::create(['name' => 'web-03', 'status' => ComponentStatus::Operational]);

        return Check::create(array_merge([
            'component_id' => $component->id,
            'type' => CheckType::Http,
            'target' => 'https://example.net/',
            'interval_seconds' => 60,
            'retries' => 2,
            'slow_ms' => 1500,
            'slow_runs' => 3,
        ], $attributes));
    }

    /**
     * Runs the check once a minute, one answer per run.
     *
     * @param  list<int|null>  $times
     */
    protected function runMinutes(Check $check, array $times): TimedProbe
    {
        $probe = new TimedProbe($times);
        $runner = new CheckRunner($probe, app(OutgoingWebhook::class));
        $start = Carbon::now()->startOfMinute();
        $ran = CheckResultCount::of($check);
        foreach ($times as $i => $_) {
            Carbon::setTestNow($start->copy()->addMinutes($ran + $i));
            $runner->runOne($check->fresh());
        }

        return $probe;
    }

    public function test_slow_answers_below_the_count_change_nothing(): void
    {
        $check = $this->makeCheck();
        $this->runMinutes($check, [1800, 1900]);

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_enough_slow_answers_in_a_row_degrade_the_component_and_open_a_slow_incident(): void
    {
        $check = $this->makeCheck();
        $this->runMinutes($check, [1800, 1900, 1820]);

        $this->assertSame(ComponentStatus::PerformanceIssues, $check->component->fresh()->status);
        $incident = Incident::sole();
        $this->assertSame('web-03 is responding slowly', $incident->name);
        $this->assertSame(Impact::Minor, $incident->impact);
        $this->assertSame('slow:'.$check->component_id, $incident->grouping_key);
        $this->assertTrue($incident->auto_resolve);
        $this->assertSame(ComponentStatus::PerformanceIssues->value, (int) $incident->components->first()->pivot->status);
        $update = $incident->updates->sole();
        $this->assertTrue($update->automatic);
        $this->assertSame('web-03 answers slowly: 1840 ms on the last 3 checks, where 1500 ms is the limit.', $update->message);
    }

    public function test_the_slow_incident_starts_at_the_first_slow_answer(): void
    {
        $check = $this->makeCheck();
        $start = Carbon::now()->startOfMinute();
        $this->runMinutes($check, [200, 1800, 1900, 1820]);

        $this->assertTrue(Incident::sole()->occurred_at->equalTo($start->copy()->addMinute()));
    }

    public function test_a_fast_answer_in_between_starts_the_count_again(): void
    {
        $check = $this->makeCheck();
        $this->runMinutes($check, [1800, 1900, 200, 1800, 1900]);

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_it_stays_degraded_and_opens_no_second_incident_while_it_stays_slow(): void
    {
        $check = $this->makeCheck();
        $this->runMinutes($check, [1800, 1900, 1820, 1700, 300, 1750]);

        $this->assertSame(ComponentStatus::PerformanceIssues, $check->component->fresh()->status);
        $this->assertSame(1, Incident::count());
        $this->assertNull(Incident::sole()->resolved_at);
    }

    public function test_three_fast_answers_in_a_row_close_the_slow_incident(): void
    {
        $check = $this->makeCheck();
        $start = Carbon::now()->startOfMinute();
        $this->runMinutes($check, [1800, 1900, 1820, 300, 280, 310]);

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $incident = Incident::sole();
        $this->assertSame(IncidentStatus::Resolved, $incident->status);
        // Ends at the first fast answer, not at the one that made Pharos sure.
        $this->assertTrue($incident->resolved_at->equalTo($start->copy()->addMinutes(3)));
        $this->assertSame('web-03 answers within 1500 ms again and has stayed fast for 3 checks in a row.', $incident->updates()->latest('id')->first()->message);
    }

    public function test_the_status_to_show_can_be_partial_outage(): void
    {
        $check = $this->makeCheck(['slow_status' => ComponentStatus::PartialOutage->value]);
        $this->runMinutes($check, [1800, 1900, 1820]);

        $this->assertSame(ComponentStatus::PartialOutage, $check->component->fresh()->status);
    }

    public function test_without_a_limit_a_slow_answer_is_just_an_answer(): void
    {
        $check = $this->makeCheck(['slow_ms' => null]);
        $this->runMinutes($check, [8000, 8000, 8000, 8000]);

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_a_slow_answer_never_costs_a_second_request(): void
    {
        $check = $this->makeCheck();
        $probe = $this->runMinutes($check, [1800, 1900, 1820, 1700]);

        $this->assertSame(4, $probe->attempts);
    }

    public function test_planned_maintenance_is_left_alone(): void
    {
        $check = $this->makeCheck();
        $check->component->update(['status' => ComponentStatus::UnderMaintenance]);
        $this->runMinutes($check, [1800, 1900, 1820]);

        $this->assertSame(ComponentStatus::UnderMaintenance, $check->component->fresh()->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_slow_answers_from_before_a_pause_do_not_count(): void
    {
        $check = $this->makeCheck();
        $this->runMinutes($check, [1800, 1900]);
        Carbon::setTestNow(Carbon::now()->addHours(5));
        (new CheckRunner(new TimedProbe([1850]), app(OutgoingWebhook::class)))->runOne($check->fresh());

        $this->assertSame(0, Incident::count());
    }

    public function test_a_slow_day_shows_as_degraded_in_the_uptime_bar_and_still_counts_as_up(): void
    {
        $check = $this->makeCheck();
        $this->runMinutes($check, [1800, 1900, 1820]);

        $day = UptimeDay::where('component_id', $check->component_id)->sole();
        $this->assertSame(ComponentStatus::PerformanceIssues, $day->worst_status);
        $this->assertSame(0, (int) $day->down_seconds);
    }

    public function test_an_outage_during_a_slow_spell_keeps_the_slow_incident_until_it_is_fast_again(): void
    {
        $check = $this->makeCheck();
        // Each failed run of a healthy check is tried twice on the spot, hence the doubled nulls.
        $probe = new TimedProbe([1800, 1900, 1820, null, null, null, 300, 280, 310]);
        $runner = new CheckRunner($probe, app(OutgoingWebhook::class));
        $start = Carbon::now()->startOfMinute();
        foreach (range(0, 4) as $minute) {
            Carbon::setTestNow($start->copy()->addMinutes($minute));
            $runner->runOne($check->fresh());
        }
        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);
        $this->assertSame(2, Incident::whereNull('resolved_at')->count());

        foreach (range(5, 7) as $minute) {
            Carbon::setTestNow($start->copy()->addMinutes($minute));
            $runner->runOne($check->fresh());
        }
        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(0, Incident::whereNull('resolved_at')->count());
    }

    public function test_a_healthy_check_reads_no_history_when_nothing_is_open(): void
    {
        $check = $this->makeCheck(['slow_ms' => null]);
        $this->runMinutes($check, [200, 200, 200, 200]);

        DB::enableQueryLog();
        $this->runMinutes($check, [200]);
        $history = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "check_results"') && str_contains($sql, 'order by'));
        DB::disableQueryLog();

        // The streak is only worked out once there is an incident to close.
        $this->assertCount(0, $history);
    }

    public function test_planned_maintenance_does_not_colour_the_day_while_a_slow_incident_is_open(): void
    {
        $check = $this->makeCheck();
        $this->runMinutes($check, [1800, 1900, 1820]);
        $tomorrow = Carbon::now()->addDay()->startOfDay()->addHours(3);
        Carbon::setTestNow($tomorrow);
        $check->component->update(['status' => ComponentStatus::UnderMaintenance]);
        UptimeDay::create(['component_id' => $check->component_id, 'day' => $tomorrow->copy()->utc()->startOfDay(), 'up_seconds' => 60, 'down_seconds' => 0, 'worst_status' => ComponentStatus::Operational->value]);

        (new CheckRunner(new TimedProbe([1850]), app(OutgoingWebhook::class)))->runOne($check->fresh());

        $this->assertSame(ComponentStatus::Operational, UptimeDay::where('component_id', $check->component_id)->orderByDesc('day')->first()->worst_status);
    }
}

/** How many runs a check already has, so a second batch of minutes continues after the first. */
class CheckResultCount
{
    public static function of(Check $check): int
    {
        return CheckResult::where('component_id', $check->component_id)->count();
    }
}
