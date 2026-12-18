<?php

namespace Tests\Feature;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Models\Check;
use App\Models\CheckResult;
use App\Models\Component;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Setting;
use App\Models\UptimeDay;
use App\Models\User;
use App\Services\CheckHistory;
use App\Services\CheckRunner;
use App\Services\OutgoingWebhook;
use App\Services\Probe;
use App\Services\ProbeResult;
use App\Services\StatusTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Probe stub: the runner is what we are testing, not the network. */
class FakeProbe extends Probe
{
    public function __construct(public bool $ok = true, public ?string $message = 'stub') {}

    public function run(Check $check): ProbeResult
    {
        return new ProbeResult($this->ok, 12, $this->message);
    }
}

/** Probe stub that answers from a script, one outcome per attempt, and counts the attempts. */
class ScriptedProbe extends Probe
{
    public int $attempts = 0;

    /** @param  list<bool>  $outcomes */
    public function __construct(public array $outcomes) {}

    public function run(Check $check): ProbeResult
    {
        $ok = $this->outcomes[$this->attempts++] ?? false;

        return new ProbeResult($ok, 12, $ok ? 'HTTP 200' : 'Timed out');
    }
}

class CheckRunnerTest extends TestCase
{
    use RefreshDatabase;

    protected function makeCheck(array $attributes = []): Check
    {
        $component = Component::create(['name' => 'web-06', 'status' => ComponentStatus::Operational]);

        return Check::create(array_merge([
            'component_id' => $component->id,
            'type' => CheckType::Http,
            'target' => 'https://example.net/',
            'interval_seconds' => 60,
            'retries' => 2,
        ], $attributes));
    }

    protected function runner(bool $ok): CheckRunner
    {
        return new CheckRunner(new FakeProbe($ok, $ok ? 'HTTP 200' : 'No response'), app(OutgoingWebhook::class));
    }

    /** A check that is up only because it followed a redirect shows where it ended in the history strip. */
    public function test_the_history_strip_shows_where_a_redirect_ended(): void
    {
        $check = $this->makeCheck();
        (new CheckRunner(new FakeProbe(true, 'Redirected to https://example.org/ (1 redirect)'), app(OutgoingWebhook::class)))->runOne($check);

        $tip = CheckHistory::strip($check->component)['beats'][0]['tip'];

        $this->assertStringEndsWith(' · 12 ms · Redirected to https://example.org/ (1 redirect)', $tip);
    }

    /** The title says what went wrong, as the first update does; "unreachable" only when it was. */
    public function test_the_incident_title_follows_the_cause(): void
    {
        $titles = [
            'HTTP 503' => 'web-06 returns errors',
            'HTTP 404, redirected to https://example.org/old (1 redirect)' => 'web-06 returns errors',
            'Expected text is missing' => 'web-06 shows unexpected content',
            'Expected text is missing, redirected to https://example.org/ (2 redirects)' => 'web-06 shows unexpected content',
            'Redirect refused: target is never allowed' => 'web-06 unreachable',
            'Expected DNS record is missing' => 'web-06 DNS record is wrong',
            'Never reported in' => 'web-06 missed its check in',
            'No heartbeat since 10:00' => 'web-06 missed its check in',
            'No report from the agent' => 'web-06 stopped reporting',
            'Container stopped' => 'web-06 is not running',
            'Connection refused' => 'web-06 unreachable',
            'No response' => 'web-06 unreachable',
        ];

        foreach ($titles as $reason => $title) {
            Incident::query()->delete();
            Component::query()->delete();
            $check = $this->makeCheck(['retries' => 1]);
            (new CheckRunner(new FakeProbe(false, $reason), app(OutgoingWebhook::class)))->runOne($check);

            $this->assertSame($title, Incident::sole()->name, $reason);
        }
    }

    public function test_one_failure_is_not_enough_to_declare_an_outage(): void
    {
        $check = $this->makeCheck();
        $this->runner(false)->runOne($check);

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(0, Incident::count());
    }

    public function test_it_opens_an_incident_once_retries_are_exhausted(): void
    {
        $check = $this->makeCheck(['retries' => 2]);
        $runner = $this->runner(false);

        $runner->runOne($check);
        $runner->runOne($check->fresh());

        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);

        $incident = Incident::first();
        $this->assertNotNull($incident);
        $this->assertSame('web-06 unreachable', $incident->name);
        $this->assertSame('check', $incident->source);
        $this->assertTrue($incident->auto_resolve);
        $this->assertTrue($incident->updates->first()->automatic);
        $this->assertSame('web-06 did not respond. We are looking into it.', $incident->updates->first()->message);
    }

    public function test_it_does_not_open_a_second_incident_while_one_is_open(): void
    {
        $check = $this->makeCheck(['retries' => 1]);
        $runner = $this->runner(false);

        $runner->runOne($check);
        $runner->runOne($check->fresh());
        $runner->runOne($check->fresh());

        $this->assertSame(1, Incident::count());
    }

    public function test_it_resolves_itself_after_a_recovery_streak(): void
    {
        $check = $this->makeCheck(['retries' => 1]);
        $this->runner(false)->runOne($check);
        $this->assertSame(1, Incident::count());

        $up = $this->runner(true);
        for ($i = 0; $i < CheckRunner::RECOVERY_STREAK; $i++) {
            $up->runOne($check->fresh());
        }

        $incident = Incident::first()->fresh('updates');
        $this->assertSame(IncidentStatus::Resolved, $incident->status);
        $this->assertNotNull($incident->resolved_at);
        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertTrue($incident->updates->first()->automatic);
        $this->assertSame('web-06 is working again and has stayed up for 3 checks in a row.', $incident->updates->firstWhere('status', IncidentStatus::Resolved)->message);
    }

    /** Runs the check as the scheduler would at that moment, with the clock there too. */
    protected function runAt(Check $check, bool $ok, string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'UTC'));
        $this->runner($ok)->runOne($check->fresh(), now());
    }

    /**
     * The record says when the service was down, not when Pharos was sure of it: it opened on
     * the second failed check and closed on the third good one, which read as four minutes
     * for a site that hung for two.
     */
    public function test_an_incident_runs_from_the_first_failed_check_to_the_first_good_one(): void
    {
        $check = $this->makeCheck(['retries' => 2]);
        $this->runAt($check, true, '2026-10-28 17:38:03');
        $this->runAt($check, false, '2026-10-28 17:39:03');
        $this->assertSame(0, Incident::count());
        $this->runAt($check, false, '2026-10-28 17:40:03');

        $incident = Incident::sole();
        $this->assertSame('2026-10-28 17:39:03', $incident->occurred_at->utc()->format('Y-m-d H:i:s'));
        // The first message sits at the start too, so the course strip and the duration agree.
        $this->assertSame('2026-10-28 17:39:03', $incident->updates->sole()->created_at->utc()->format('Y-m-d H:i:s'));

        $this->runAt($check, true, '2026-10-28 17:41:03');
        $this->runAt($check, true, '2026-10-28 17:42:03');
        $this->assertNull($incident->fresh()->resolved_at);
        $this->runAt($check, true, '2026-10-28 17:43:03');

        $incident = $incident->fresh('updates');
        $this->assertSame('2026-10-28 17:41:03', $incident->resolved_at->utc()->format('Y-m-d H:i:s'));
        $closing = $incident->updates->firstWhere('status', IncidentStatus::Resolved);
        $this->assertSame('2026-10-28 17:41:03', $closing->created_at->utc()->format('Y-m-d H:i:s'));
        // Newest first: the closing message still leads the timeline.
        $this->assertTrue($incident->updates->first()->is($closing));
        $this->assertSame(2, StatusTimeline::incidentMinutes($incident, now()));
    }

    /** A miss from before a pause is not the start of the outage that comes hours later. */
    public function test_an_old_miss_from_before_a_pause_does_not_stretch_the_incident(): void
    {
        $check = $this->makeCheck(['retries' => 3]);
        $this->runAt($check, true, '2026-10-28 11:59:03');
        $this->runAt($check, false, '2026-10-28 12:00:03');
        $this->runAt($check, false, '2026-10-28 17:39:03');
        $this->runAt($check, false, '2026-10-28 17:40:03');

        $this->assertSame('2026-10-28 17:39:03', Incident::sole()->occurred_at->utc()->format('Y-m-d H:i:s'));
    }

    /** Someone who writes about the outage after the first good check is not contradicted by an earlier "resolved". */
    public function test_an_update_posted_during_recovery_keeps_the_incident_open_until_it_is_confirmed(): void
    {
        $check = $this->makeCheck(['retries' => 1]);
        $this->runAt($check, false, '2026-10-28 17:39:03');
        $this->runAt($check, true, '2026-10-28 17:40:03');
        $this->travelTo(Carbon::parse('2026-10-28 17:40:30', 'UTC'));
        $note = IncidentUpdate::create(['incident_id' => Incident::sole()->id, 'status' => IncidentStatus::Identified, 'message' => 'A switch is being replaced.']);
        $this->runAt($check, true, '2026-10-28 17:41:03');
        $this->runAt($check, true, '2026-10-28 17:42:03');

        $incident = Incident::sole()->fresh('updates');
        $this->assertSame('2026-10-28 17:42:03', $incident->resolved_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(IncidentStatus::Resolved, $incident->updates->first()->status);
        $this->assertTrue($incident->updates->first()->created_at->gt($note->created_at));
    }

    /** With one failure enough, the incident starts at that failure and not at an older one from before a good check. */
    public function test_the_start_does_not_reach_back_past_a_good_check(): void
    {
        $check = $this->makeCheck(['retries' => 2]);
        $this->runAt($check, false, '2026-10-28 17:30:03');
        $this->runAt($check, true, '2026-10-28 17:31:03');
        $this->runAt($check, false, '2026-10-28 17:39:03');
        $this->runAt($check, false, '2026-10-28 17:40:03');

        $this->assertSame('2026-10-28 17:39:03', Incident::sole()->occurred_at->utc()->format('Y-m-d H:i:s'));
    }

    /**
     * Most single misses are a lost packet between the probe and the service, not the
     * service: a healthy check that misses gets one more try on the spot before it counts.
     */
    public function test_a_healthy_check_that_misses_is_tried_once_more_before_it_counts(): void
    {
        $check = $this->makeCheck(['retries' => 2]);
        $probe = new ScriptedProbe([false, true]);

        $result = (new CheckRunner($probe, app(OutgoingWebhook::class)))->runOne($check);

        $this->assertTrue($result->ok);
        $this->assertSame(2, $probe->attempts);
        $this->assertSame([true], CheckResult::pluck('ok')->all());
        $this->assertSame(0, $check->fresh()->consecutive_failures);
    }

    public function test_two_misses_in_a_row_count_as_one_failed_check(): void
    {
        $check = $this->makeCheck(['retries' => 2]);
        $probe = new ScriptedProbe([false, false]);

        $result = (new CheckRunner($probe, app(OutgoingWebhook::class)))->runOne($check);

        $this->assertFalse($result->ok);
        $this->assertSame(2, $probe->attempts);
        $this->assertSame([false], CheckResult::pluck('ok')->all());
        $this->assertSame(1, $check->fresh()->consecutive_failures);
        $this->assertSame(0, Incident::count());
    }

    /** A service that is already failing is not asked twice: a round of checks would take twice as long during an outage. */
    public function test_a_check_that_is_already_failing_gets_no_second_try(): void
    {
        $check = $this->makeCheck(['retries' => 2]);
        (new CheckRunner(new ScriptedProbe([false, false]), app(OutgoingWebhook::class)))->runOne($check);
        $probe = new ScriptedProbe([false, true]);

        (new CheckRunner($probe, app(OutgoingWebhook::class)))->runOne($check->fresh());

        $this->assertSame(1, $probe->attempts);
        $this->assertSame(1, Incident::count());
    }

    /** A heartbeat is not something to ask again: it either called in or it did not. */
    public function test_a_heartbeat_gets_no_second_try(): void
    {
        $check = $this->makeCheck(['type' => CheckType::Heartbeat, 'target' => 'nightly', 'retries' => 2]);
        $probe = new ScriptedProbe([false, true]);

        (new CheckRunner($probe, app(OutgoingWebhook::class)))->runOne($check);

        $this->assertSame(1, $probe->attempts);
    }

    /** Visitors read these on the status page: the service by name, the reason in plain words. */
    public function test_an_opened_incident_says_what_went_wrong_in_plain_words(): void
    {
        foreach ([
            'Timed out' => 'web-06 did not answer within 7 seconds. We are looking into it.',
            'HTTP 503' => 'web-06 answered with an error (HTTP 503). We are looking into it.',
            'HTTP 404, redirected to https://example.org/old (1 redirect)' => 'web-06 answered with an error (HTTP 404). We are looking into it.',
            'Redirect refused: target is on a private network' => 'web-06 could not be checked. We are looking into it.',
            'Too many redirects' => 'web-06 could not be checked. We are looking into it.',
            'Redirect loop' => 'web-06 could not be checked. We are looking into it.',
            'Name does not resolve' => 'web-06 could not be reached (its address could not be found). We are looking into it.',
            'TLS certificate problem' => 'web-06 could not be reached (a problem with its security certificate). We are looking into it.',
            'Connection refused' => 'web-06 could not be reached (the connection was refused). We are looking into it.',
            'Expected text is missing' => 'web-06 answered, but without the content we expect. We are looking into it.',
            'Expected text is missing, redirected to https://example.org/ (1 redirect)' => 'web-06 answered, but without the content we expect. We are looking into it.',
            'No heartbeat since 3 hours ago' => 'web-06 did not check in on time. We are looking into it.',
            'Location quorum failed' => 'web-06 could not be reached from most of our check locations. We are looking into it.',
            'No route to host' => 'web-06 could not be reached. We are looking into it.',
        ] as $reason => $message) {
            $check = $this->makeCheck(['retries' => 1, 'timeout_seconds' => 7]);
            (new CheckRunner(new FakeProbe(false, $reason), app(OutgoingWebhook::class)))->runOne($check);

            $this->assertSame($message, Incident::where('grouping_key', 'check:'.$check->component_id)->first()->updates->first()->message, $reason);
        }
    }

    public function test_automatic_messages_are_written_in_the_language_of_the_page(): void
    {
        Setting::put('page.locale', 'nl');
        $check = $this->makeCheck(['retries' => 1, 'timeout_seconds' => 10]);
        (new CheckRunner(new FakeProbe(false, 'Timed out'), app(OutgoingWebhook::class)))->runOne($check);

        $this->assertSame('web-06 gaf binnen 10 seconden geen antwoord. We zoeken het uit.', Incident::first()->updates->first()->message);
    }

    /**
     * The form promises "a built-in check overwrites this on its next run".
     * A hand-set Degraded must therefore not survive a passing check; only
     * Under maintenance is deliberate and stays until someone clears it.
     */
    public function test_a_passing_check_clears_a_hand_set_degraded_status(): void
    {
        $check = $this->makeCheck();
        $check->component->update(['status' => ComponentStatus::PerformanceIssues]);

        $this->runner(true)->runOne($check->fresh());

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
    }

    public function test_a_passing_check_leaves_maintenance_alone(): void
    {
        $check = $this->makeCheck();
        $check->component->update(['status' => ComponentStatus::UnderMaintenance]);

        $this->runner(true)->runOne($check->fresh());

        $this->assertSame(ComponentStatus::UnderMaintenance, $check->component->fresh()->status);
    }

    public function test_a_check_is_only_due_once_its_interval_has_passed(): void
    {
        $check = $this->makeCheck(['interval_seconds' => 300, 'last_run_at' => now()]);

        $this->assertFalse($check->isDue(now()->addMinutes(4)));
        $this->assertTrue($check->isDue(now()->addMinutes(6)));
    }

    public function test_a_minute_check_runs_on_every_tick_however_the_tick_drifts_within_the_minute(): void
    {
        // Cron starts schedule:run a few seconds into the minute, and never at the
        // same second twice. These are tick times as a live installation logged them.
        $check = $this->makeCheck(['interval_seconds' => 60]);
        $runner = $this->runner(true);

        foreach (['14:46:03', '14:47:02', '14:48:04', '14:49:03', '14:50:05'] as $tick) {
            $runner->runDue(Carbon::parse('2026-11-17 '.$tick, 'UTC'));
        }

        $this->assertSame(5, CheckResult::count());
    }

    public function test_a_check_does_not_run_twice_in_the_same_minute(): void
    {
        $check = $this->makeCheck(['interval_seconds' => 60, 'last_run_at' => Carbon::parse('2026-11-17 14:46:03', 'UTC')]);

        $this->assertFalse($check->isDue(Carbon::parse('2026-11-17 14:46:59', 'UTC')));
        $this->assertTrue($check->isDue(Carbon::parse('2026-11-17 14:47:00', 'UTC')));
    }

    public function test_a_five_minute_check_runs_on_the_fifth_tick_even_when_that_tick_starts_earlier(): void
    {
        $check = $this->makeCheck(['interval_seconds' => 300, 'last_run_at' => Carbon::parse('2026-11-17 14:46:03', 'UTC')]);

        $this->assertFalse($check->isDue(Carbon::parse('2026-11-17 14:50:05', 'UTC')));
        // 4 min 59 s after the last run: the fifth tick, which used to wait a sixth.
        $this->assertTrue($check->isDue(Carbon::parse('2026-11-17 14:51:02', 'UTC')));
    }

    public function test_disabled_checks_never_run(): void
    {
        $this->makeCheck(['enabled' => false]);

        $this->assertSame(0, $this->runner(false)->runDue());
    }

    public function test_it_records_uptime_per_day(): void
    {
        $this->travelTo(Carbon::parse('2026-08-27 12:00:00'));
        $check = $this->makeCheck();
        $this->runner(true)->runOne($check);

        $day = UptimeDay::first();
        $this->assertSame(60, $day->up_seconds);
        $this->assertSame(0, $day->down_seconds);
        $this->assertSame(100.0, $day->percentage());
    }

    public function test_uptime_credits_the_wall_time_between_runs_not_the_interval(): void
    {
        $this->travelTo(Carbon::parse('2026-08-27 12:00:00'));
        $check = $this->makeCheck(['interval_seconds' => 60]);
        $runner = $this->runner(true);

        $runner->runOne($check);
        $this->travel(60)->seconds();
        $runner->runOne($check->fresh());
        $this->travel(60)->seconds();
        $runner->runOne($check->fresh());

        $this->assertSame(180, UptimeDay::first()->up_seconds);
    }

    public function test_a_stalled_scheduler_does_not_back_fill_more_than_one_interval(): void
    {
        $this->travelTo(Carbon::parse('2026-08-27 12:00:00'));
        $check = $this->makeCheck(['interval_seconds' => 60]);
        $runner = $this->runner(true);

        $runner->runOne($check);
        $this->travel(3)->hours();
        $runner->runOne($check->fresh());

        $this->assertSame(120, UptimeDay::first()->up_seconds);
    }

    public function test_a_run_just_after_midnight_does_not_credit_yesterday_to_today(): void
    {
        $this->travelTo(Carbon::parse('2026-08-27 23:59:40'));
        $check = $this->makeCheck(['interval_seconds' => 60]);
        $runner = $this->runner(true);

        $runner->runOne($check);
        $this->travel(40)->seconds();
        $runner->runOne($check->fresh());

        $today = UptimeDay::where('day', Carbon::parse('2026-08-28'))->first();
        $this->assertSame(20, $today->up_seconds);
    }

    /**
     * Regression: a due heartbeat is evaluated on every scheduler tick, and each
     * tick credited the full 24 h interval. One day of "Backups" reached
     * up_seconds = 101,952,000.
     */
    public function test_a_heartbeat_evaluated_every_tick_never_exceeds_the_day(): void
    {
        $this->travelTo(Carbon::parse('2026-08-27 03:30:00'));
        $check = $this->makeCheck([
            'type' => CheckType::Heartbeat,
            'target' => 'hb_backups',
            'interval_seconds' => 86400,
            'last_run_at' => now(),
        ]);
        $runner = new CheckRunner(new Probe, app(OutgoingWebhook::class));

        // Next day, the ping is late but within grace: due on every tick from here on.
        $this->travel(1)->day();
        $this->assertTrue($check->fresh()->isDue(now()));
        $runner->runOne($check->fresh(), now());
        $afterFirst = UptimeDay::first()->up_seconds;

        $this->travel(1)->minute();
        $runner->runOne($check->fresh(), now());
        $this->travel(1)->minute();
        $runner->runOne($check->fresh(), now());

        $day = UptimeDay::first();
        $total = $day->up_seconds + $day->down_seconds;

        $this->assertSame($afterFirst + 120, $day->up_seconds, 'each tick credits the elapsed minute');
        $this->assertLessThanOrEqual(now()->secondsSinceMidnight(), $total);
        $this->assertLessThanOrEqual(86400, $total);
        $this->assertSame(100.0, $day->percentage());
    }

    public function test_a_stale_heartbeat_accrues_down_time_per_tick(): void
    {
        $this->travelTo(Carbon::parse('2026-08-27 12:00:00'));
        $check = $this->makeCheck([
            'type' => CheckType::Heartbeat,
            'target' => 'hb_backups',
            'interval_seconds' => 86400,
            'last_run_at' => now()->subDays(3),
            'retries' => 1,
        ]);
        $runner = new CheckRunner(new Probe, app(OutgoingWebhook::class));

        $runner->runOne($check->fresh(), now());
        $afterFirst = UptimeDay::first()->down_seconds;
        $this->travel(1)->minute();
        $runner->runOne($check->fresh(), now());

        $day = UptimeDay::first();
        $this->assertSame($afterFirst + 60, $day->down_seconds);
        $this->assertSame(0, $day->up_seconds);
        $this->assertLessThanOrEqual(86400, $day->down_seconds);
        $this->assertSame(0.0, $day->percentage());
    }

    public function test_a_failure_marks_the_day_as_degraded(): void
    {
        $this->travelTo(Carbon::parse('2026-08-27 12:00:00'));
        $check = $this->makeCheck();
        $this->runner(false)->runOne($check);

        $day = UptimeDay::first();
        $this->assertSame(60, $day->down_seconds);
        $this->assertSame(ComponentStatus::MajorOutage, $day->worst_status);
    }

    public function test_a_heartbeat_that_stops_calling_in_is_an_outage(): void
    {
        $check = $this->makeCheck([
            'type' => CheckType::Heartbeat,
            'target' => 'hb_test',
            'interval_seconds' => 3600,
            'last_run_at' => now()->subHours(5),
            'retries' => 1,
        ]);

        // The real probe, because staleness is exactly what we are testing.
        (new CheckRunner(new Probe, app(OutgoingWebhook::class)))->runOne($check);

        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);
    }

    /** A job that never called in yet is not judged, as a server whose agent never reported. */
    public function test_a_new_heartbeat_waits_for_its_first_call_before_it_is_judged(): void
    {
        $check = $this->makeCheck(['type' => CheckType::Heartbeat, 'target' => 'hb_new', 'interval_seconds' => 60, 'last_run_at' => null]);
        $runner = new CheckRunner(new Probe, app(OutgoingWebhook::class));

        foreach ([0, 2, 10, 60] as $minutes) {
            $this->assertSame(0, $runner->runDue(now()->addMinutes($minutes)));
        }
        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(0, Incident::count());

        $this->postJson('/api/v1/heartbeat/hb_new')->assertOk();
        $this->assertTrue($check->fresh()->isDue(now()->addMinutes(2)));
    }

    /** Switching a component to a heartbeat starts its clock with the first call, not the last HTTP run. */
    public function test_switching_a_check_to_a_heartbeat_forgets_the_last_run_of_the_old_check(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $check = $this->makeCheck(['type' => CheckType::Http, 'target' => 'https://example.com', 'last_run_at' => now()->subHour(), 'consecutive_failures' => 3]);
        $component = $check->component;

        $this->actingAs($admin)->put("/admin/components/{$component->id}", [
            'name' => $component->name, 'status' => 1, 'source' => 'heartbeat', 'check_interval' => 60, 'enabled' => 1,
        ])->assertSessionHasNoErrors();

        $check = $check->fresh();
        $this->assertSame(CheckType::Heartbeat, $check->type);
        $this->assertNull($check->last_run_at);
        $this->assertSame(0, $check->consecutive_failures);
    }

    public function test_a_fresh_heartbeat_is_healthy(): void
    {
        $check = $this->makeCheck([
            'type' => CheckType::Heartbeat,
            'target' => 'hb_test',
            'interval_seconds' => 3600,
            'last_run_at' => now()->subMinutes(5),
        ]);

        (new CheckRunner(new Probe, app(OutgoingWebhook::class)))->runOne($check);

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
    }

    public function test_pinging_a_heartbeat_endpoint_keeps_it_alive(): void
    {
        $check = $this->makeCheck([
            'type' => CheckType::Heartbeat,
            'target' => 'hb_secret',
            'last_run_at' => now()->subDay(),
        ]);

        $this->postJson('/api/v1/heartbeat/hb_secret')->assertOk()->assertJson(['ok' => true]);

        $this->assertTrue($check->fresh()->last_run_at->isAfter(now()->subMinute()));
    }

    /** `curl -fsS URL` and wget from a cron job send GET; HEAD comes with it. */
    public function test_a_heartbeat_also_takes_get_and_head(): void
    {
        $check = $this->makeCheck([
            'type' => CheckType::Heartbeat,
            'target' => 'hb_get',
            'last_run_at' => now()->subDay(),
        ]);

        $this->get('/api/v1/heartbeat/hb_get')->assertOk()->assertJson(['ok' => true]);
        $this->assertTrue($check->fresh()->last_run_at->isAfter(now()->subMinute()));
        $this->call('HEAD', '/api/v1/heartbeat/hb_get')->assertOk();
    }

    public function test_a_single_ping_clears_a_heartbeat_outage(): void
    {
        $check = $this->makeCheck([
            'type' => CheckType::Heartbeat,
            'target' => 'hb_secret',
            'interval_seconds' => 86400,
            'last_run_at' => now()->subDays(3),
            'retries' => 1,
        ]);

        // Silence first, the way a missed nightly backup gets there.
        (new CheckRunner(new Probe, app(OutgoingWebhook::class)))->runOne($check);
        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);
        $this->assertSame(1, Incident::whereNull('resolved_at')->count());

        $this->postJson('/api/v1/heartbeat/hb_secret')->assertOk();

        // The job reporting in IS the recovery. Waiting for two more daily cycles
        // would keep the page red for days after the backup demonstrably ran.
        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(0, Incident::whereNull('resolved_at')->count());
    }

    public function test_an_unknown_heartbeat_token_is_a_404(): void
    {
        $this->postJson('/api/v1/heartbeat/nope')->assertStatus(404);
    }

    public function test_a_second_run_is_skipped_while_one_is_still_going(): void
    {
        $check = $this->makeCheck(['retries' => 0]);

        $lock = Cache::lock('pharos:checks', 300);
        $this->assertTrue($lock->get());

        $this->artisan('pharos:check --force')->assertSuccessful();

        $this->assertSame(0, CheckResult::count());

        $lock->release();
    }
}
