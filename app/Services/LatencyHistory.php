<?php

namespace App\Services;

use App\Models\Component;
use Illuminate\Support\Facades\DB;

/**
 * The measured response times of one component, folded into buckets of a fixed length:
 * per bucket the average, the fastest and the slowest check.
 *
 * Three ranges, each short enough to draw: 24 hours in 5 minute buckets, 7 days in hours,
 * 30 days in quarters of a day. The window ends on a round wall clock time in the display
 * zone, so the buckets are the ones a person would name ("09:15 to 09:30").
 */
class LatencyHistory
{
    public const DEFAULT_RANGE = '24h';

    /**
     * step: seconds per bucket. edge: the window ends on a multiple of this many seconds
     * past local midnight (24 hours ends on a quarter, so three buckets make one bar).
     *
     * @var array<string, array{step:int, buckets:int, edge:int}>
     */
    public const RANGES = [
        '24h' => ['step' => 300, 'buckets' => 288, 'edge' => 900],
        '7d' => ['step' => 3600, 'buckets' => 168, 'edge' => 3600],
        '30d' => ['step' => 21600, 'buckets' => 120, 'edge' => 21600],
    ];

    /**
     * Rows are read a day at a time. At the shortest check interval (30 seconds) a day is
     * 2,880 rows, so no more than that is ever in memory, whichever way the database driver
     * buffers a result. The bucket of a row is worked out here and not in SQL: every database
     * has its own way to turn a timestamp into a number.
     */
    private const SLICE_SECONDS = 86400;

    /** The range to show for whatever came in from a query string: one of RANGES, else the default. */
    public static function range(mixed $value): string
    {
        return is_string($value) && isset(self::RANGES[$value]) ? $value : self::DEFAULT_RANGE;
    }

    /**
     * @return array{
     *   range:string, step:int, start:int, end:int, checks:int, average:float|null,
     *   slowest:array{ms:int, at:int}|null, latest:int|null, above:int,
     *   buckets:list<array{at:int, avg:float|null, min:int|null, max:int|null, sum:int, count:int}>
     * }
     */
    public function for(Component $component, string $range = self::DEFAULT_RANGE, ?int $limit = null): array
    {
        $range = self::range($range);
        ['step' => $step, 'buckets' => $count] = self::RANGES[$range];
        $end = self::windowEnd(self::RANGES[$range]['edge']);
        $start = $end - $step * $count;

        $sums = array_fill(0, $count, 0);
        $counts = array_fill(0, $count, 0);
        $fastest = [];
        $slowest = [];
        $worst = null;
        $latest = null;
        $above = 0;

        for ($from = $start; $from < $end; $from += self::SLICE_SECONDS) {
            $rows = DB::table('check_results')
                ->where('component_id', $component->id)
                ->where('checked_at', '>=', self::stored($from))
                ->where('checked_at', '<', self::stored(min($end, $from + self::SLICE_SECONDS)))
                ->whereNotNull('latency_ms')
                ->orderBy('checked_at')
                ->select(['checked_at', 'latency_ms'])
                ->cursor();

            foreach ($rows as $row) {
                $at = strtotime($row->checked_at.' UTC');
                $bucket = $at === false ? -1 : intdiv($at - $start, $step);
                if ($bucket < 0 || $bucket >= $count) {
                    continue;
                }
                $ms = (int) $row->latency_ms;
                $sums[$bucket] += $ms;
                $counts[$bucket]++;
                $fastest[$bucket] = min($fastest[$bucket] ?? $ms, $ms);
                $slowest[$bucket] = max($slowest[$bucket] ?? $ms, $ms);
                if ($worst === null || $ms > $worst['ms']) {
                    $worst = ['ms' => $ms, 'at' => $at];
                }
                $latest = $at;
                if ($limit !== null && $ms > $limit) {
                    $above++;
                }
            }
        }

        $buckets = [];
        foreach ($counts as $i => $n) {
            $buckets[] = [
                'at' => $start + $i * $step,
                'avg' => $n ? round($sums[$i] / $n, 1) : null,
                'min' => $fastest[$i] ?? null,
                'max' => $slowest[$i] ?? null,
                'sum' => $sums[$i],
                'count' => $n,
            ];
        }

        return self::result($range, $start, $end, $buckets, $worst, $latest, $above);
    }

    /**
     * The same, of times that were not measured here: the last day in points of five minutes,
     * each with its Unix time, average, fastest, slowest and number of checks.
     *
     * @param  list<array{int, float, int, int, int}>  $points
     * @return array{
     *   range:string, step:int, start:int, end:int, checks:int, average:float|null,
     *   slowest:array{ms:int, at:int}|null, latest:int|null, above:int,
     *   buckets:list<array{at:int, avg:float|null, min:int|null, max:int|null, sum:int, count:int}>
     * }
     */
    public static function ofPoints(array $points): array
    {
        ['step' => $step, 'buckets' => $count, 'edge' => $edge] = self::RANGES['24h'];
        $end = self::windowEnd($edge);
        $start = $end - $step * $count;
        $buckets = array_map(fn (int $i) => ['at' => $start + $i * $step, 'avg' => null, 'min' => null, 'max' => null, 'sum' => 0, 'count' => 0], range(0, $count - 1));
        $worst = $latest = null;
        foreach ($points as [$at, $average, $fastest, $slowest, $checks]) {
            $bucket = intdiv($at - $start, $step);
            if ($at < $start || $bucket >= $count || $checks < 1) {
                continue;
            }
            $buckets[$bucket] = ['at' => $start + $bucket * $step, 'avg' => round($average, 1), 'min' => $fastest, 'max' => $slowest, 'sum' => (int) round($average * $checks), 'count' => $checks];
            $worst = $worst === null || $slowest > $worst['ms'] ? ['ms' => $slowest, 'at' => $at] : $worst;
            $latest = max($latest, $at);
        }

        return self::result('24h', $start, $end, $buckets, $worst, $latest, 0);
    }

    /**
     * @param  list<array{at:int, avg:float|null, min:int|null, max:int|null, sum:int, count:int}>  $buckets
     * @param  array{ms:int, at:int}|null  $worst
     * @return array{
     *   range:string, step:int, start:int, end:int, checks:int, average:float|null,
     *   slowest:array{ms:int, at:int}|null, latest:int|null, above:int,
     *   buckets:list<array{at:int, avg:float|null, min:int|null, max:int|null, sum:int, count:int}>
     * }
     */
    private static function result(string $range, int $start, int $end, array $buckets, ?array $worst, ?int $latest, int $above): array
    {
        $checks = array_sum(array_column($buckets, 'count'));

        return [
            'range' => $range,
            'step' => self::RANGES[$range]['step'],
            'start' => $start,
            'end' => $end,
            'checks' => $checks,
            'average' => $checks ? (float) (array_sum(array_column($buckets, 'sum')) / $checks) : null,
            'slowest' => $worst,
            'latest' => $latest,
            // Checks slower than the limit: each stands for one interval of time above it.
            'above' => $above,
            'buckets' => $buckets,
        ];
    }

    /** The first multiple of $edge seconds past local midnight that lies after now, as a Unix time. */
    private static function windowEnd(int $edge): int
    {
        $local = Clock::now();
        $sinceMidnight = $local->hour * 3600 + $local->minute * 60 + $local->second;

        return $local->getTimestamp() - $sinceMidnight % $edge + $edge;
    }

    /** A Unix time the way checked_at is stored: UTC, without a zone. */
    private static function stored(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
