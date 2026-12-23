<?php

namespace Tests\Feature;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Models\Check;
use App\Models\Component;
use App\Models\Incident;
use App\Services\OwnDowntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * While Pharos itself is away nobody can call in. Once it is back, that silence is its own and
 * may not count as an outage of a job, a server or a container.
 */
class OwnDowntimeTest extends TestCase
{
    use RefreshDatabase, ServerAgentHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-23 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function heartbeat(int $interval = 60, int $retries = 1): Check
    {
        $component = Component::create(['name' => 'Nightly job', 'status' => ComponentStatus::Operational]);

        return Check::create([
            'component_id' => $component->id, 'type' => CheckType::Heartbeat, 'target' => 'job-token',
            'interval_seconds' => $interval, 'retries' => $retries, 'last_run_at' => now(),
        ]);
    }

    private function runs(int $times = 1, int $every = 1, ?\Closure $before = null): void
    {
        for ($i = 0; $i < $times; $i++) {
            if ($before !== null) {
                $before();
            }
            $this->artisan('pharos:check')->assertSuccessful();
            Carbon::setTestNow(now()->addMinutes($every));
        }
    }

    public function test_a_job_is_not_down_because_pharos_was_away(): void
    {
        $check = $this->heartbeat();
        $this->runs(3, before: fn () => $this->get('/api/v1/heartbeat/job-token')->assertOk());

        Carbon::setTestNow(now()->addMinutes(30));
        $this->runs();

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(0, Incident::count());

        // The job calls in again: nothing ever happened.
        $this->runs(5, before: fn () => $this->get('/api/v1/heartbeat/job-token')->assertOk());
        $this->assertSame(0, Incident::count());
    }

    public function test_a_job_that_stays_silent_after_that_is_down_all_the_same(): void
    {
        $check = $this->heartbeat();
        $this->runs(3, before: fn () => $this->get('/api/v1/heartbeat/job-token')->assertOk());

        Carbon::setTestNow(now()->addMinutes(30));
        $this->runs(5);

        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);
        $this->assertSame(1, Incident::count());
    }

    public function test_an_outage_that_was_open_stays_open(): void
    {
        $check = $this->heartbeat();
        $this->runs(6);
        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);

        Carbon::setTestNow(now()->addMinutes(30));
        $this->runs();

        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);
        $this->assertNull(Incident::sole()->resolved_at);
    }

    /** Some hosts run cron every five minutes at most. That is their rhythm, not an outage of Pharos. */
    public function test_a_scheduler_that_runs_every_five_minutes_still_sees_a_silent_job(): void
    {
        $check = $this->heartbeat();
        $this->runs(4, every: 5);

        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);
    }

    public function test_a_server_is_not_down_because_pharos_was_away(): void
    {
        [$server, $key] = $this->server();
        $this->runs(3, before: fn () => $this->report($key)->assertNoContent());

        Carbon::setTestNow(now()->addMinutes(30));
        $this->runs();
        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);

        $this->runs(8);
        $this->assertSame(ComponentStatus::MajorOutage, $server->fresh()->status);
    }

    public function test_nothing_is_held_back_before_the_first_run(): void
    {
        $this->assertFalse(app(OwnDowntime::class)->excuses(60));
        app(OwnDowntime::class)->runStarts();
        $this->assertFalse(app(OwnDowntime::class)->excuses(60));
    }
}
