<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToStatusPage;
use App\Models\Concerns\LocalTimestamps;
use App\Services\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Maintenance that comes back: the rule, and what every new window starts with.
 * The windows themselves are ordinary Maintenance rows, made one at a time by
 * the scheduler (MaintenanceScheduler::plan), so everything that reads a window
 * works the same for one that repeats.
 *
 * The rule runs on wall clock time in the zone of the series. first_start and
 * first_end hold that time without a zone; a day is written as Y-m-d.
 *
 * @property int $id
 * @property int $status_page_id
 * @property string $title
 * @property string|null $message
 * @property int $announce_minutes
 * @property string $frequency week or month
 * @property int $every weeks between two windows
 * @property string|null $month_day day, nth or last
 * @property string $timezone
 * @property CarbonImmutable $first_start
 * @property CarbonImmutable $first_end
 * @property string|null $until
 * @property list<string>|null $skipped
 * @property string|null $planned_on
 *
 * @phpstan-type Slot array{date: string, start: CarbonImmutable, end: CarbonImmutable}
 */
class MaintenanceSeries extends Model
{
    use Auditable, BelongsToStatusPage, LocalTimestamps;

    protected $table = 'maintenance_series';

    /** The window itself records its title and times; this adds what is about repeating. */
    protected $auditIgnore = ['title', 'message', 'announce_minutes', 'first_start', 'first_end', 'planned_on'];

    /** The weeks between two windows that can be chosen. */
    public const WEEKS = [1 => 'Every week', 2 => 'Every 2 weeks', 4 => 'Every 4 weeks'];

    private const NTH = [
        'The first :day|The first :day',
        'The second :day|The second :day',
        'The third :day|The third :day',
        'The fourth :day|The fourth :day',
    ];

    protected $guarded = [];

    protected $attributes = ['every' => 1];

    protected $casts = [
        'announce_minutes' => 'integer',
        'every' => 'integer',
        'first_start' => 'immutable_datetime',
        'first_end' => 'immutable_datetime',
        'skipped' => 'array',
        'created_at' => LocalTime::class,
        'updated_at' => LocalTime::class,
    ];

    protected static function booted(): void
    {
        // What was done stays, as windows that stand on their own; not a change to them, so no new updated_at.
        static::deleting(fn (self $series) => $series->windows()->toBase()->update(['maintenance_series_id' => null]));
    }

    public function auditAction(string $verb): string
    {
        return ['created' => 'maintenance.repeat_started', 'deleted' => 'maintenance.repeat_stopped'][$verb] ?? 'maintenance.'.$verb;
    }

    /** @return BelongsToMany<Component, $this> */
    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Component::class);
    }

    /** @return HasMany<Maintenance, $this> */
    public function windows(): HasMany
    {
        return $this->hasMany(Maintenance::class);
    }

    /** "Every 2 weeks": a key for __(), and what the API says. */
    public function label(): string
    {
        return $this->frequency === 'month' ? 'Every month' : (self::WEEKS[$this->every] ?? self::WEEKS[1]);
    }

    /** The same for a visitor. */
    public function publicLabel(): string
    {
        return ['Every week' => 'Repeats every week', 'Every 2 weeks' => 'Repeats every 2 weeks', 'Every 4 weeks' => 'Repeats every 4 weeks', 'Every month' => 'Repeats every month'][$this->label()];
    }

    public function isSkipped(string $date): bool
    {
        return in_array($date, $this->skipped ?? [], true);
    }

    /** Leaves one day out, or takes it back in. Days that are long past are dropped on the way. */
    public function skip(string $date, bool $skipped = true): void
    {
        $days = array_filter($this->skipped ?? [], fn (string $day) => $day !== $date && $day >= now()->subDays(2)->toDateString());
        $days = $skipped ? [...$days, $date] : $days;
        sort($days);
        $this->update(['skipped' => $days]);
    }

    /**
     * The next windows after a day (null: from the first), without the ones that
     * were skipped or are over already.
     *
     * @return list<Slot>
     */
    public function after(?string $date, int $count): array
    {
        $found = [];
        foreach ($this->slots($date) as $slot) {
            if ($this->isSkipped($slot['date']) || $slot['end']->lte(now())) {
                continue;
            }
            $found[] = $slot;
            if (count($found) === $count) {
                break;
            }
        }

        return $found;
    }

    /**
     * The window the scheduler makes next, or null when the series is at its end.
     *
     * @return Slot|null
     */
    public function next(): ?array
    {
        return $this->after($this->planned_on, 1)[0] ?? null;
    }

    /**
     * The window of the rule on one day, or null when it has none there.
     *
     * @return Slot|null
     */
    public function slotOn(string $date): ?array
    {
        foreach ($this->slots(CarbonImmutable::parse($date, 'UTC')->subDay()->toDateString()) as $slot) {
            return $slot['date'] === $date ? $slot : null;
        }

        return null;
    }

    /**
     * Every window of the rule in order, skipped ones included, after a day.
     *
     * @return \Generator<int, Slot>
     */
    public function slots(?string $after = null): \Generator
    {
        // One step early: the exact day is compared below.
        $step = max(0, $this->stepsUntil($after ?? now()->toDateString()) - 1);
        for (; ; $step++) {
            $start = $this->day($step);
            $date = $start->format('Y-m-d');
            if ($this->until !== null && $date > $this->until) {
                return;
            }
            if ($after === null || $date > $after) {
                yield $this->slot($start);
            }
        }
    }

    /**
     * What "every month" can mean for a window that starts on this day: a choice
     * and its words. A fifth weekday is only offered as the last one.
     *
     * @return array<string, string>
     */
    public static function monthDays(CarbonImmutable $start, ?int $day = null): array
    {
        // Two forms, picked by the weekday (0 is Sunday): in Italian and Portuguese weekdays differ in gender.
        $weekday = fn (string $words) => trans_choice($words, $start->dayOfWeek, ['day' => $start->translatedFormat('l')]);
        $choices = ['day' => __('Day :day of the month', ['day' => $day ?? $start->day])];
        if ($start->day <= 28) {
            $choices['nth'] = $weekday(self::NTH[intdiv($start->day - 1, 7)]);
        }
        if ($start->day + 7 > $start->daysInMonth) {
            $choices['last'] = $weekday('The last :day|The last :day');
        }

        return $choices;
    }

    /** The shortest time between two windows, in days. */
    public function shortestGap(): int
    {
        return $this->frequency === 'month' ? 28 : 7 * $this->every;
    }

    /** How many times the rule fits between the first window and a day; may be one off. */
    private function stepsUntil(string $date): int
    {
        $first = $this->first_start->startOfDay();
        $day = CarbonImmutable::parse($date, 'UTC');

        return $this->frequency === 'month'
            ? ($day->year - $first->year) * 12 + $day->month - $first->month
            : intdiv((int) $first->diffInDays($day), 7 * $this->every);
    }

    /** The start of one window, on the wall clock. */
    private function day(int $step): CarbonImmutable
    {
        $first = $this->first_start;
        if ($this->frequency !== 'month') {
            return $first->addDays(7 * $this->every * $step);
        }
        $month = $first->startOfMonth()->addMonths($step);
        if ($this->month_day === 'day') {
            // A month without that day uses its last one.
            $day = min($first->day, $month->daysInMonth);
        } else {
            $day = 1 + ($first->dayOfWeek - $month->dayOfWeek + 7) % 7;
            $day += 7 * ($this->month_day === 'nth' ? intdiv($first->day - 1, 7) : intdiv($month->daysInMonth - $day, 7));
        }

        return $month->setDay($day)->setTimeFrom($first);
    }

    /** @return Slot */
    private function slot(CarbonImmutable $wall): array
    {
        $length = (int) $this->first_start->diffInSeconds($this->first_end);
        $moment = fn (CarbonImmutable $time) => CarbonImmutable::parse($time->format('Y-m-d H:i:s'), $this->timezone);
        $start = $moment($wall);
        $end = $moment($wall->addSeconds($length));

        return [
            'date' => $wall->format('Y-m-d'),
            'start' => $start->setTimezone(Clock::timezone()),
            // In the night the clock goes forward the start can land past the end.
            'end' => ($end->gt($start) ? $end : $start->addSeconds($length))->setTimezone(Clock::timezone()),
        ];
    }
}
