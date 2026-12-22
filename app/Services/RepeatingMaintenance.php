<?php

namespace App\Services;

use App\Models\Maintenance;
use App\Models\MaintenanceNotification;
use App\Models\MaintenanceSeries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What an editor does with maintenance that repeats: start, change, skip, put
 * back and stop. Making the windows themselves is up to MaintenanceScheduler.
 */
class RepeatingMaintenance
{
    public function __construct(protected MaintenanceScheduler $scheduler, protected OutgoingWebhook $webhook) {}

    /**
     * The series a form describes, not saved: a new one, or the one of $window
     * with the changes in it. The rule starts at the window in the form, unless
     * neither its times nor the rhythm changed.
     *
     * @param  array{frequency: string, every: int, month_day: ?string, until: ?string}  $rule
     */
    public function draft(array $rule, CarbonImmutable $start, CarbonImmutable $end, ?Maintenance $window = null): MaintenanceSeries
    {
        $current = $window?->series;
        $draft = $current ? clone $current : new MaintenanceSeries(['timezone' => Clock::timezone()]);
        $draft->fill($rule);
        $moved = $window === null || $window->movesTo($start, $end);
        if ($current !== null && ! $moved && ! $draft->isDirty(['frequency', 'every', 'month_day'])) {
            return $draft;
        }

        $wall = $start->setTimezone($draft->timezone);
        $length = CarbonImmutable::parse($wall->format('Y-m-d H:i:s'), 'UTC')
            ->diffInSeconds(CarbonImmutable::parse($end->setTimezone($draft->timezone)->format('Y-m-d H:i:s'), 'UTC'));
        $day = $wall->format('Y-m-d');
        if ($this->keepsDayOfMonth($draft, $window, $day)) {
            $day = $current->first_start->format('Y-m-d');
        }
        $draft->first_start = CarbonImmutable::parse($day.' '.$wall->format('H:i:s'), 'UTC');
        $draft->first_end = $draft->first_start->addSeconds((int) $length);

        return $draft;
    }

    /** Day 31 runs on 28 February: a change to that window must not turn the rule into day 28. */
    public function keepsDayOfMonth(MaintenanceSeries $draft, ?Maintenance $window, string $day): bool
    {
        $current = $window?->series;

        return $current !== null && $draft->month_day === 'day' && $current->month_day === 'day' && $window->occurrence_on === $day;
    }

    /**
     * Saves a new series and makes its first window.
     *
     * @param  array<string, mixed>  $content  title, message and announce_minutes
     * @param  list<int>  $components
     * @param  list<string>  $skipped
     */
    public function begin(MaintenanceSeries $draft, array $content, array $components, array $skipped): ?Maintenance
    {
        $draft->fill($content + ['skipped' => $skipped])->save();
        $draft->components()->sync($components);

        return $this->scheduler->plan($draft);
    }

    /**
     * Makes $window the first of the series in $draft: every later window follows it.
     * $window has its new times and texts already.
     *
     * @param  list<int>  $components
     * @param  list<string>  $skipped
     */
    public function changeFrom(Maintenance $window, MaintenanceSeries $draft, array $components, array $skipped): void
    {
        $before = $window->occurrence_on;
        $rescheduled = $draft->isDirty(['first_start', 'first_end']);
        $this->release($window, $draft);
        $date = $before === null || $rescheduled ? $window->starts_at->setTimezone($draft->timezone)->format('Y-m-d') : $before;
        // What was skipped before this window stays on the list, to be put back.
        $earlier = array_filter($draft->skipped ?? [], fn (string $day) => $before !== null && $day < $before);

        $draft->fill([
            'title' => $window->title,
            'message' => $window->message,
            'announce_minutes' => $window->announce_minutes,
            'planned_on' => $date,
            'skipped' => array_values($earlier),
        ])->save();
        $draft->components()->sync($components);
        $window->forceFill(['maintenance_series_id' => $draft->id, 'occurrence_on' => $date])->saveQuietly();
        $window->setRelation('series', $draft);
        foreach ($skipped as $day) {
            $this->skip($draft, $day);
        }
    }

    /**
     * Brings the skipped windows from $from on in line with the form.
     *
     * @param  list<string>  $dates
     */
    public function syncSkipped(MaintenanceSeries $series, string $from, array $dates): void
    {
        $now = array_filter($series->skipped ?? [], fn (string $day) => $day >= $from);
        foreach (array_diff($now, $dates) as $day) {
            $this->putBack($series, $day);
        }
        foreach (array_diff($dates, $now) as $day) {
            $this->skip($series, $day);
        }
    }

    public function skip(MaintenanceSeries $series, string $date): void
    {
        $window = $series->windows()->where('occurrence_on', $date)->whereNull('cancelled_at')->first();
        // Cancelling notes the day as well.
        $window !== null ? $this->scheduler->cancel($window) : $series->skip($date);
        $series->refresh();
    }

    /** False once the window would have started, or when nothing was skipped on that day. */
    public function putBack(MaintenanceSeries $series, string $date): bool
    {
        // Two clicks at once would make the window twice.
        MaintenanceSeries::whereKey($series->id)->lockForUpdate()->first();
        $skipped = $this->skipped($series->refresh())->firstWhere('date', $date);
        if ($skipped === null) {
            return false;
        }
        $series->skip($date, false);
        $window = $skipped['window'];
        if ($window === null) {
            // The scheduler only looks ahead: a day it has passed gets its window here.
            if ($series->planned_on !== null && $date <= $series->planned_on && ($slot = $series->slotOn($date)) !== null) {
                $this->scheduler->make($series, $slot, audited: true);
            }

            return true;
        }

        Maintenance::whereKey($window->id)->update(['cancelled_at' => null]);
        // Mail that was still waiting when it was skipped goes out after all.
        MaintenanceNotification::where('maintenance_id', $window->id)->whereNull('sent_at')->update(['attempts' => 0, 'error' => null]);
        if ($window->announced_at !== null) {
            $this->webhook->maintenanceChanged($window->fresh('components'), 'maintenance.scheduled', 'back:'.now()->timestamp);
        }

        return true;
    }

    /** Nothing after $window; that one still runs, and what was done stays. */
    public function stop(Maintenance $window): void
    {
        $series = $window->series;
        if ($series !== null) {
            $this->release($window, $series);
            $series->delete();
        }
    }

    /**
     * What was left out and can still be put back, in order.
     *
     * @return Collection<int, array{date: string, start: CarbonImmutable, window: ?Maintenance}>
     */
    public function skipped(MaintenanceSeries $series): Collection
    {
        $days = $series->skipped ?? [];
        $windows = $days === [] ? [] : $series->windows()->whereIn('occurrence_on', $days)->get()->keyBy('occurrence_on')->all();
        $skipped = [];
        foreach ($days as $day) {
            $window = $windows[$day] ?? null;
            $start = $window !== null ? $window->starts_at : $series->slotOn($day)['start'] ?? null;
            if ($start !== null && $start->gt(now()) && ($window === null || $window->cancelled_at !== null)) {
                $skipped[] = ['date' => $day, 'start' => $start, 'window' => $window];
            }
        }

        return collect($skipped);
    }

    /** Lets go of the windows after $window: they are cancelled when they were announced, else removed. */
    protected function release(Maintenance $window, MaintenanceSeries $series): void
    {
        if (! $series->exists || $window->occurrence_on === null) {
            return;
        }
        foreach ($series->windows()->where('occurrence_on', '>', $window->occurrence_on)->get() as $later) {
            Maintenance::whereKey($later->id)->toBase()->update(['maintenance_series_id' => null]);
            if (! $later->isOpen()) {
                continue;
            }
            $later->announced_at !== null || $later->started_at !== null
                ? $this->scheduler->cancel($later)
                : Maintenance::whereKey($later->id)->delete();
        }
    }
}
