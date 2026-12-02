<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class SchedulerLockTest extends TestCase
{
    /**
     * A run that dies halfway leaves its overlap lock behind. With Laravel's default
     * of 24 hours that stopped checks and mail for a day; no task may hold it that long.
     */
    public function test_no_scheduled_task_keeps_its_overlap_lock_longer_than_half_an_hour(): void
    {
        $locked = collect(app(Schedule::class)->events())->filter(fn ($event) => $event->withoutOverlapping);

        $this->assertGreaterThanOrEqual(7, $locked->count());
        foreach ($locked as $event) {
            $this->assertLessThanOrEqual(30, $event->expiresAt, ($event->command ?? $event->description).' keeps its lock for '.$event->expiresAt.' minutes');
        }
        $check = $locked->first(fn ($event) => str_contains((string) $event->command, 'pharos:check'));
        $this->assertSame(10, $check?->expiresAt);
    }
}
