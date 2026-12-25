<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToStatusPage;
use App\Models\Concerns\LocalTimestamps;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Planned work on one page. The scheduler moves it through announced, started
 * and completed; cancelling stops it wherever it is.
 *
 * @property int $id
 * @property int $status_page_id
 * @property string $title
 * @property string|null $message
 * @property int $announce_minutes
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $announced_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $maintenance_series_id the series it belongs to, when it repeats
 * @property string|null $occurrence_on its day in that series (Y-m-d), also after it was moved
 * @property-read MaintenanceSeries|null $series
 */
class Maintenance extends Model
{
    use Auditable, BelongsToStatusPage, LocalTimestamps;

    protected $auditName = 'maintenance';

    /** Stamps the scheduler sets on its own; only a person's change is an event. */
    protected $auditIgnore = ['announced_at', 'started_at', 'completed_at', 'maintenance_series_id', 'occurrence_on'];

    protected $guarded = [];

    /** Minutes => label, for the "tell subscribers" choice. */
    public const LEAD_TIMES = [
        0 => 'Do not announce',
        60 => '1 hour before',
        360 => '6 hours before',
        1440 => '24 hours before',
        2880 => '2 days before',
        4320 => '3 days before',
        10080 => '1 week before',
    ];

    /** The column's default, also on a model that was just created and not read back. */
    protected $attributes = ['announce_minutes' => 1440];

    protected $casts = [
        'announce_minutes' => 'integer',
        'starts_at' => LocalTime::class,
        'ends_at' => LocalTime::class,
        'announced_at' => LocalTime::class,
        'started_at' => LocalTime::class,
        'completed_at' => LocalTime::class,
        'cancelled_at' => LocalTime::class,
        'created_at' => LocalTime::class,
        'updated_at' => LocalTime::class,
    ];

    /** @return BelongsToMany<Component, $this> */
    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Component::class)->withPivot('previous_status', 'applied_status')->orderBy('position')->orderBy('components.id');
    }

    /** @return BelongsTo<MaintenanceSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(MaintenanceSeries::class, 'maintenance_series_id');
    }

    /** Whether another window of its series follows; the last one is maintenance like any other. */
    public function repeats(): bool
    {
        return $this->series !== null && $this->series->after($this->occurrence_on, 1) !== [];
    }

    /** Not cancelled, not over: what the public page lists. */
    public function scopeVisible(Builder $query): Builder
    {
        return $this->scopeNextOfSeries($query->whereNull('cancelled_at')->whereNull('completed_at')->where('ends_at', '>', now()));
    }

    /**
     * Of a series only the next window. One after it that exists already (a skipped
     * window was put back before it) waits until it is announced or under way.
     */
    public function scopeNextOfSeries(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('maintenances.maintenance_series_id')
            ->orWhereNotNull('maintenances.announced_at')->orWhereNotNull('maintenances.started_at')
            ->orWhereNotExists(fn ($earlier) => $earlier->selectRaw('1')->from('maintenances as earlier')
                ->whereColumn('earlier.maintenance_series_id', 'maintenances.maintenance_series_id')
                ->whereColumn('earlier.occurrence_on', '<', 'maintenances.occurrence_on')
                ->whereNull('earlier.cancelled_at')->whereNull('earlier.completed_at')->where('earlier.ends_at', '>', now())));
    }

    /** Over and not cancelled: what the log of the public page keeps on its own day. */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at')
            ->where(fn (Builder $q) => $q->whereNotNull('completed_at')->orWhere('ends_at', '<=', now()));
    }

    /** When it was over: the planned end, or earlier when it was closed before that. */
    public function endedAt(): CarbonImmutable
    {
        return $this->completed_at !== null && $this->completed_at->lt($this->ends_at) ? $this->completed_at : $this->ends_at;
    }

    /** Whether these are other times to a reader: the form in the admin has no seconds, the API has. */
    public function movesTo(CarbonInterface $start, CarbonInterface $end): bool
    {
        $minute = fn (CarbonInterface $time) => intdiv($time->getTimestamp(), 60);

        return $minute($this->starts_at) !== $minute($start) || $minute($this->ends_at) !== $minute($end);
    }

    /** scheduled, in_progress, completed or cancelled, by the clock and the stamps. */
    public function state(): string
    {
        return match (true) {
            $this->cancelled_at !== null => 'cancelled',
            $this->completed_at !== null || $this->ends_at->lte(now()) => 'completed',
            $this->starts_at->lte(now()) => 'in_progress',
            default => 'scheduled',
        };
    }

    public function stateLabel(): string
    {
        return match ($this->state()) {
            'cancelled' => 'Cancelled',
            'completed' => 'Completed',
            'in_progress' => 'In progress',
            default => 'Scheduled',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this->state(), ['scheduled', 'in_progress'], true);
    }

    /** Whether a component is inside a window the scheduler has started and not ended. */
    public static function holds(int $componentId): bool
    {
        return self::query()->whereNotNull('started_at')->whereNull('completed_at')->whereNull('cancelled_at')
            ->whereHas('components', fn ($q) => $q->whereKey($componentId))->exists();
    }
}
