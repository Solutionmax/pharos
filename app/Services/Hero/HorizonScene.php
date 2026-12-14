<?php

namespace App\Services\Hero;

use App\Models\Component;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Services\LatencyHistory;
use App\Services\StatusTimeline;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The Horizon headline: the response time of the past 24 hours as the skyline under the
 * headline, from the first service on the page that shows its response time. An incident
 * colours the line from the moment it began; planned work under way lies over it as a band.
 * The curve is drawn on the server as SVG, so it needs no script and refreshes with the page.
 */
final class HorizonScene
{
    /** Points on the curve: 24 hours of 15 minutes. */
    public const POINTS = 96;

    public const WIDTH = 1000;

    public const HEIGHT = 150;

    /** The curve never touches the top: room for the label of now. */
    private const DRAWN = 132;

    /** Hours between two labels under the curve. */
    private const TICK_HOURS = 4;

    public function __construct(private LatencyHistory $history) {}

    /** The service whose response time the headline shows: the first on the page that shows one. */
    public static function source(Collection $loose, Collection $groups): ?Component
    {
        return $loose->concat($groups->flatMap(fn ($group) => $group->components))
            ->first(fn (Component $component) => $component->show_latency && $component->check);
    }

    /**
     * null when nothing was measured in the past 24 hours: the page then shows the classic headline.
     *
     * @param  Collection<int, Maintenance>  $live
     * @return ?array{name: string, line: string, area: string, now: string, nowY: float, tone: string, cut: ?array{at: float, label: string}, band: ?array{at: float, since: string, until: string}, ticks: list<array{at: float, label: string}>}
     */
    public function build(Component $component, CarbonInterface $now, ?Incident $subject, Collection $live): ?array
    {
        // ponytail: reads the same 24 hours the component's own chart reads on this page, uncached like it.
        // Cache both per component and 5 minute bucket if busy pages with fast checks feel slow.
        $history = $this->history->for($component, LatencyHistory::DEFAULT_RANGE);
        if ($history['checks'] === 0) {
            return null;
        }

        $values = self::fill(self::fold($history['buckets']));
        $top = self::top($values);
        $ys = array_map(fn (float $ms) => round(self::HEIGHT - min($ms, $top) / $top * self::DRAWN, 1), $values);
        $line = self::curve($ys);
        [$start, $end] = [$history['start'], $history['end']];
        $at = fn (CarbonInterface $moment) => round(max(0, min(100, ($moment->getTimestamp() - $start) / ($end - $start) * 100)), 2);

        $work = $subject ? null : $live->first();
        $began = $subject?->occurred_at;

        return [
            'name' => $component->name,
            'line' => $line,
            'area' => $line.' L'.self::WIDTH.','.self::HEIGHT.' L0,'.self::HEIGHT.' Z',
            'now' => __('Now, :ms ms', ['ms' => number_format((int) round(end($values)))]),
            'nowY' => round(end($ys) / self::HEIGHT * 100, 1),
            'tone' => $subject ? StatusTimeline::tone($subject) : 'ok',
            'cut' => $began && $began->getTimestamp() > $start ? ['at' => $at($began), 'label' => $began->format('H:i')] : null,
            'band' => $work ? [
                'at' => $at($work->starts_at),
                'since' => __('Maintenance since :time', ['time' => LineScene::moment($work->starts_at, $now)]),
                'until' => __('until :time', ['time' => LineScene::moment($work->ends_at, $now)]),
            ] : null,
            'ticks' => self::ticks($start, $end, $now),
        ];
    }

    /**
     * The buckets of five minutes folded into quarters: the average of every check in the quarter.
     *
     * @param  list<array{sum: int|float, count: int}>  $buckets
     * @return list<?float>
     */
    private static function fold(array $buckets): array
    {
        $size = max(1, intdiv(count($buckets), self::POINTS));

        return array_map(function (array $chunk) {
            $count = array_sum(array_column($chunk, 'count'));

            return $count ? array_sum(array_column($chunk, 'sum')) / $count : null;
        }, array_chunk($buckets, $size));
    }

    /**
     * A quarter without measurements takes the value before it, or the first one after it at the
     * start: a skyline with holes reads as an outage, and the cards below show the real gaps.
     *
     * @param  list<?float>  $values
     * @return list<float>
     */
    private static function fill(array $values): array
    {
        $known = array_values(array_filter($values, fn ($v) => $v !== null));
        $last = $known[0];

        return array_map(function (?float $value) use (&$last) {
            return $last = $value ?? $last;
        }, $values);
    }

    /** The value at the top of the drawing: a calm day lies low, a spike still fits. */
    private static function top(array $values): float
    {
        $sorted = $values;
        sort($sorted);
        $median = $sorted[intdiv(count($sorted), 2)];

        return max(10.0, max($values) * 1.15, $median * 2.4);
    }

    /** A curve through the midpoints of the points, so it never overshoots a measurement. */
    private static function curve(array $ys): string
    {
        $n = count($ys) - 1;
        if ($n < 1) {
            return 'M0,'.$ys[0].' L'.self::WIDTH.','.$ys[0];
        }
        $x = fn (int $i) => round($i / $n * self::WIDTH, 1);
        $path = 'M0,'.$ys[0];
        for ($i = 1; $i < $n; $i++) {
            $path .= ' Q'.$x($i).','.$ys[$i].' '.round(($x($i) + $x($i + 1)) / 2, 1).','.round(($ys[$i] + $ys[$i + 1]) / 2, 1);
        }

        return $path.' L'.self::WIDTH.','.$ys[$n];
    }

    /** @return list<array{at: float, label: string}> */
    private static function ticks(int $start, int $end, CarbonInterface $now): array
    {
        $ticks = [];
        $tick = $now->copy()->setTimestamp($start)->startOfHour();
        while ($tick->getTimestamp() < $end) {
            if ($tick->getTimestamp() >= $start && $tick->hour % self::TICK_HOURS === 0) {
                $at = round(($tick->getTimestamp() - $start) / ($end - $start) * 100, 2);
                if ($at <= 92) {
                    $ticks[] = ['at' => $at, 'label' => $tick->format('H:i')];
                }
            }
            $tick = $tick->copy()->addHour();
        }

        return $ticks;
    }
}
