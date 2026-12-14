<?php

namespace App\Services\Hero;

use App\Models\Incident;
use App\Models\Maintenance;
use App\Services\StatusTimeline;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The Line headline: the past 12 hours as one line that runs into now. Incidents of those hours
 * colour their stretch of it, planned work under way runs on past now to its end, and the next
 * planned work waits behind it as a dotted line. Positions are percentages, drawn by CSS alone.
 */
final class LineScene
{
    public const HOURS = 12;

    /** Hours between two labels under the line. */
    private const TICK_HOURS = 2;

    /** No label this close to now: the dot of now sits there. */
    private const LAST_TICK = 95.0;

    /**
     * @param  Collection<int, Incident>  $incidents  public incidents that ran in the past 12 hours, open or over
     * @param  Collection<int, Maintenance>  $live  planned work under way, the subject of the headline first
     * @return array{past: float, segments: list<array{left: float, width: float, tone: string}>, start: ?array{at: float, label: string}, now: string, ticks: list<array{at: float, label: string}>, ends: ?string, next: ?array{id: int, when: string, title: string, span: string}}
     */
    public static function build(CarbonInterface $now, Collection $incidents, ?Incident $subject, Collection $live, ?Maintenance $next): array
    {
        $end = $now->getTimestamp();
        $begin = $end - self::HOURS * 3600;
        $at = fn (CarbonInterface $moment) => round(max(0, min(100, ($moment->getTimestamp() - $begin) / ($end - $begin) * 100)), 2);

        // Milder first, so a worse stretch is drawn over a milder one where they overlap.
        $segments = $incidents
            ->map(fn (Incident $incident) => ['from' => $incident->occurred_at, 'to' => $incident->resolved_at ?? $now, 'tone' => StatusTimeline::tone($incident)])
            ->concat($live->map(fn (Maintenance $work) => ['from' => $work->starts_at, 'to' => $now, 'tone' => 'm']))
            ->filter(fn (array $s) => $s['to']->getTimestamp() > $begin && $s['from']->getTimestamp() < $end)
            ->sortBy(fn (array $s) => array_search($s['tone'], ['m', 'w', 'p', 'b'], true))
            ->map(fn (array $s) => ['left' => $at($s['from']), 'width' => max(0.6, round($at($s['to']) - $at($s['from']), 2)), 'tone' => $s['tone']])
            ->values()->all();

        $work = $subject ? null : $live->first();
        $began = $subject->occurred_at ?? $work?->starts_at;
        $start = $began && $began->getTimestamp() > $begin
            ? ['at' => $at($began), 'label' => $subject ? $began->format('H:i') : __('Started :time', ['time' => $began->format('H:i')])]
            : null;

        $ends = $work ? __('Ends :time', ['time' => self::moment($work->ends_at, $now)]) : null;

        return [
            // The past takes the whole width unless something waits after now.
            'past' => $ends ? 60.0 : ($next ? 78.0 : 100.0),
            'segments' => $segments,
            'start' => $start,
            'now' => $now->format('H:i'),
            'ticks' => self::ticks($begin, $end, $now),
            'ends' => $ends,
            'next' => $next ? [
                'id' => (int) $next->id,
                'when' => self::pinned(StatusTimeline::daysUntil($next->starts_at, $now)),
                'title' => $next->title,
                'span' => __(':from to :to', [
                    'from' => $next->starts_at->translatedFormat('D j M, H:i'),
                    'to' => $next->ends_at->isSameDay($next->starts_at) ? $next->ends_at->format('H:i') : $next->ends_at->translatedFormat('D j M, H:i'),
                ]),
            ] : null,
        ];
    }

    /** "Pinned, in 2 days": the planned work that the headline points at, and how far off it is. */
    public static function pinned(int $days): string
    {
        return match ($days) {
            0 => __('Pinned, today'),
            1 => __('Pinned, tomorrow'),
            default => __('Pinned, in :n days', ['n' => $days]),
        };
    }

    /** "23:59" today, "Sun 13 Dec, 23:59" on another day. */
    public static function moment(CarbonInterface $moment, CarbonInterface $now): string
    {
        $local = $moment->copy()->setTimezone($now->getTimezone());

        return $local->isSameDay($now) ? $local->format('H:i') : $local->translatedFormat('D j M, H:i');
    }

    /** @return list<array{at: float, label: string}> every second full hour of the window, in the page's zone */
    private static function ticks(int $begin, int $end, CarbonInterface $now): array
    {
        $first = $now->copy()->subHours(self::HOURS)->addHour()->startOfHour();
        if ($first->hour % self::TICK_HOURS !== 0) {
            $first = $first->addHour();
        }

        $ticks = [];
        for ($tick = $first; $tick->getTimestamp() < $end; $tick = $tick->copy()->addHours(self::TICK_HOURS)) {
            $at = round(($tick->getTimestamp() - $begin) / ($end - $begin) * 100, 2);
            if ($at <= self::LAST_TICK) {
                $ticks[] = ['at' => $at, 'label' => $tick->format('H:i')];
            }
        }

        return $ticks;
    }
}
