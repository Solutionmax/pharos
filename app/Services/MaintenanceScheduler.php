<?php

namespace App\Services;

use App\Enums\ComponentStatus;
use App\Models\Component;
use App\Models\Maintenance;
use App\Models\MaintenanceNotification;
use App\Models\MaintenanceSeries;
use App\Models\StatusPage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Moves maintenance windows along: announce, start, complete, and for one that
 * repeats, plan the next. Every step claims its own timestamp (planning: its
 * day) with a conditional update first, so a run that is late, or one that
 * overlaps another, finds the step already taken and does nothing.
 */
class MaintenanceScheduler
{
    public function __construct(protected OutgoingWebhook $webhook, protected MaintenanceNotifier $notifier) {}

    /** @return array{announced: int, started: int, completed: int} */
    public function run(): array
    {
        $counts = ['announced' => 0, 'started' => 0, 'completed' => 0];
        $lock = Cache::lock('pharos:maintenance', 300);
        if (! $lock->get()) {
            return $counts;
        }

        try {
            foreach (StatusPage::query()->whereNull('archived_at')->orderBy('id')->pluck('id') as $pageId) {
                app(PageContext::class)->run($pageId, function () use (&$counts) {
                    foreach (Maintenance::whereNull('cancelled_at')->whereNull('completed_at')->orderBy('starts_at')->get() as $maintenance) {
                        $this->advance($maintenance, $counts);
                    }
                    foreach (MaintenanceSeries::orderBy('id')->get() as $series) {
                        if ($next = $this->plan($series)) {
                            $this->advance($next, $counts);
                        }
                    }
                });
            }
        } finally {
            $lock->release();
        }

        return $counts;
    }

    /** @param array{announced: int, started: int, completed: int} $counts */
    protected function advance(Maintenance $maintenance, array &$counts): void
    {
        $now = now();

        // Over before it was ever started (the scheduler was down): close it quietly.
        // Setting components to maintenance for a window that already ended would only lie.
        if ($maintenance->ends_at->lte($now)) {
            if ($maintenance->started_at === null) {
                $this->claim($maintenance, 'completed_at');

                return;
            }
            if ($this->complete($maintenance)) {
                $counts['completed']++;
            }

            return;
        }

        $announceFrom = $maintenance->starts_at->subMinutes($maintenance->announce_minutes);
        if ($maintenance->announce_minutes > 0 && $maintenance->announced_at === null && $announceFrom->lte($now) && $this->announce($maintenance)) {
            $counts['announced']++;
        }

        if ($maintenance->started_at === null && $maintenance->starts_at->lte($now) && $this->start($maintenance)) {
            $counts['started']++;
        }
    }

    /**
     * Makes the next window of a series once it is needed: when none is left
     * open, or when it is time to announce it. Only a window that is still to
     * end counts, so after weeks without a scheduler there is one, not a pile.
     */
    public function plan(MaintenanceSeries $series): ?Maintenance
    {
        $next = $series->next();
        $open = $series->windows()->whereNull('cancelled_at')->whereNull('completed_at')->where('ends_at', '>', now())->exists();
        if ($next === null) {
            if (! $open) {
                $series->delete();
            }

            return null;
        }
        if ($open && $next['start']->subMinutes($series->announce_minutes)->gt(now())) {
            return null;
        }

        return DB::transaction(function () use ($series, $next) {
            $first = $series->planned_on === null;
            $claimed = MaintenanceSeries::whereKey($series->id)->where('planned_on', $series->planned_on)
                ->update(['planned_on' => $next['date']]) === 1;
            if (! $claimed) {
                return null;
            }

            // The first is what someone just scheduled; the ones after it are nobody's action in the audit log.
            return $this->make($series->refresh(), $next, audited: $first);
        });
    }

    /**
     * One window of a series, as an ordinary one.
     *
     * @param  array{date: string, start: CarbonImmutable, end: CarbonImmutable}  $slot
     */
    public function make(MaintenanceSeries $series, array $slot, bool $audited): Maintenance
    {
        $maintenance = new Maintenance([
            'status_page_id' => $series->status_page_id,
            'maintenance_series_id' => $series->id,
            'occurrence_on' => $slot['date'],
            'title' => $series->title,
            'message' => $series->message,
            'announce_minutes' => $series->announce_minutes,
            'starts_at' => $slot['start'],
            'ends_at' => $slot['end'],
        ]);
        $audited ? $maintenance->save() : $maintenance->saveQuietly();
        $maintenance->components()->sync($series->components()->pluck('components.id'));

        return $maintenance;
    }

    public function announce(Maintenance $maintenance): bool
    {
        if (! $this->claim($maintenance, 'announced_at')) {
            return false;
        }
        // Announced before means the times changed since: everyone hears it again, and nobody the old times.
        MaintenanceNotification::where('maintenance_id', $maintenance->id)->delete();
        $page = app(PageContext::class)->page();
        if ($page->is_published && $page->archived_at === null && Subscriptions::anyOn()) {
            $this->notifier->queue($maintenance);
        }
        $fresh = $maintenance->fresh('components');
        $this->webhook->maintenanceChanged($fresh, 'maintenance.scheduled', (string) $fresh->announced_at?->timestamp);

        return true;
    }

    public function start(Maintenance $maintenance): bool
    {
        $started = DB::transaction(function () use ($maintenance) {
            if (! $this->claim($maintenance, 'started_at')) {
                return false;
            }
            foreach ($maintenance->components()->get() as $component) {
                $maintenance->components()->updateExistingPivot($component->id, [
                    'previous_status' => $this->statusBefore($component, $maintenance),
                    'applied_status' => ComponentStatus::UnderMaintenance->value,
                ]);
                if ($component->status !== ComponentStatus::UnderMaintenance) {
                    $component->update(['status' => ComponentStatus::UnderMaintenance]);
                }
            }

            return true;
        });
        if ($started) {
            $this->webhook->maintenanceChanged($maintenance->fresh('components'), 'maintenance.started');
        }

        return $started;
    }

    public function complete(Maintenance $maintenance): bool
    {
        $done = DB::transaction(function () use ($maintenance) {
            if (! $this->claim($maintenance, 'completed_at')) {
                return false;
            }
            $this->restore($maintenance);

            return true;
        });
        if ($done) {
            $this->webhook->maintenanceChanged($maintenance->fresh('components'), 'maintenance.completed');
        }

        return $done;
    }

    /** False when it was already over or cancelled; nothing changes then. */
    public function cancel(Maintenance $maintenance): bool
    {
        $fresh = $maintenance->fresh();
        if ($fresh === null || $fresh->completed_at !== null || $fresh->ends_at->lte(now())) {
            return false;
        }
        $cancelled = DB::transaction(function () use ($fresh) {
            if (! $this->claim($fresh, 'cancelled_at')) {
                return false;
            }
            if ($fresh->started_at !== null) {
                $this->restore($fresh);
            }
            $fresh->series?->skip((string) $fresh->occurrence_on);

            return true;
        });
        // Only worth telling if anyone was told it would happen.
        if ($cancelled && ($fresh->announced_at !== null || $fresh->started_at !== null)) {
            // The moment is part of it: a skipped window can be put back and skipped once more.
            $this->webhook->maintenanceChanged($fresh->fresh('components'), 'maintenance.cancelled', (string) $fresh->cancelled_at?->timestamp);
        }
        if ($cancelled && $fresh->series !== null) {
            $this->plan($fresh->series);
        }

        return $cancelled;
    }

    /**
     * Puts each component back, unless someone changed it during the window or
     * another running window still holds it.
     */
    protected function restore(Maintenance $maintenance): void
    {
        foreach ($maintenance->components()->get() as $component) {
            $pivot = $component->getRelation('pivot');
            $applied = $pivot->getAttribute('applied_status');
            $previous = $pivot->getAttribute('previous_status');
            if ($applied === null || $previous === null || $component->status->value !== (int) $applied) {
                continue;
            }
            if ($this->heldElsewhere($component, $maintenance)) {
                continue;
            }
            $component->update(['status' => ComponentStatus::from((int) $previous)]);
        }
    }

    /** With overlapping windows the status to go back to is the one before the first. */
    protected function statusBefore(Component $component, Maintenance $maintenance): int
    {
        if ($component->status === ComponentStatus::UnderMaintenance) {
            $other = $this->otherRunning($component, $maintenance)->first();
            $previous = $other?->components->firstWhere('id', $component->id)?->getRelation('pivot')->getAttribute('previous_status');
            if ($previous !== null) {
                return (int) $previous;
            }
        }

        return $component->status->value;
    }

    protected function heldElsewhere(Component $component, Maintenance $maintenance): bool
    {
        return $this->otherRunning($component, $maintenance)->isNotEmpty();
    }

    /** @return Collection<int, Maintenance> */
    protected function otherRunning(Component $component, Maintenance $maintenance)
    {
        return Maintenance::with('components')->whereKeyNot($maintenance->id)
            ->whereNotNull('started_at')->whereNull('completed_at')->whereNull('cancelled_at')
            ->whereHas('components', fn ($q) => $q->whereKey($component->id))->get();
    }

    /** One conditional update: whoever gets the row count of one owns the step. */
    protected function claim(Maintenance $maintenance, string $column): bool
    {
        $claimed = Maintenance::whereKey($maintenance->id)->whereNull($column)->whereNull('cancelled_at')
            ->update([$column => now()->utc()->format('Y-m-d H:i:s')]) === 1;
        if ($claimed) {
            $maintenance->refresh();
        }

        return $claimed;
    }
}
