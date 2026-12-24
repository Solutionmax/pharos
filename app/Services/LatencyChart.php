<?php

namespace App\Services;

use App\Models\Component;
use Carbon\CarbonInterval;
use Illuminate\Support\Carbon;

/**
 * Everything the response time chart draws, worked out before the view sees it: the
 * figures, the scale, the ticks and the marks. Positions are percentages of the plot, so
 * the same picture fits a phone and a wide screen without a script.
 *
 * Two styles. Bars for the admin, with the slow limit and a choice of range. A band for
 * the public page: one day, and never the limit, because where slow begins is the
 * operator's business and not the visitor's.
 */
class LatencyChart
{
    public const BARS = 'bars';

    public const BAND = 'band';

    /** Buckets drawn as one bar: 24 hours reads best as quarters of an hour. */
    private const BAR_BUCKETS = ['24h' => 3, '7d' => 1, '30d' => 1];

    /** Buckets in one row of the public table: an hour, so the table stays 24 rows. */
    private const BAND_TABLE_BUCKETS = 12;

    /** The band's own coordinates; the SVG stretches them over the plot. */
    private const BAND_WIDTH = 1000;

    private const BAND_HEIGHT = 200;

    /** A check may run this much later than its interval before the space after it counts as a gap. */
    private const LATE_FACTOR = 1.5;

    public function __construct(private LatencyHistory $history) {}

    /**
     * @return array<string, mixed> 'empty' => true (with style, range and hint only) when nothing was measured
     */
    public function build(Component $component, string $style = self::BAND, mixed $range = null, ?int $limit = null): array
    {
        $style = $style === self::BARS ? self::BARS : self::BAND;
        // The public page gets one day and no limit, whatever it is handed.
        $range = $style === self::BARS ? LatencyHistory::range($range) : LatencyHistory::DEFAULT_RANGE;
        $limit = $style === self::BARS && $limit > 0 ? $limit : null;
        $interval = max(1, (int) ($component->check->interval_seconds ?? 60));

        return self::draw($this->history->for($component, $range, $limit), $style, $component->name, $style === self::BARS
            ? $component->name.' · '.__('checked every :interval', ['interval' => CarbonInterval::seconds($interval)->cascade()->forHumans()])
            : __('Last 24 hours'), $interval, $limit);
    }

    /**
     * The chart of any history in the shape of LatencyHistory, also one measured elsewhere.
     *
     * @param  array<string, mixed>  $history
     * @return array<string, mixed> 'empty' => true (with style, range and hint only) when nothing was measured
     */
    public static function draw(array $history, string $style, string $name, string $hint, int $interval, ?int $limit = null): array
    {
        $range = $history['range'];
        $chart = ['style' => $style, 'range' => $range, 'empty' => $history['checks'] === 0, 'hint' => $hint];
        if ($chart['empty']) {
            return $chart;
        }

        $zone = Clock::timezone();
        $now = now()->getTimestamp();
        $step = $history['step'];
        $size = $style === self::BARS ? self::BAR_BUCKETS[$range] : 1;
        $marks = self::withStates(self::fold($history['buckets'], $size, $step), $step * $size, $interval, $now);

        $peak = max(array_map(fn (array $mark) => (float) ($style === self::BARS ? $mark['avg'] : $mark['max']), $marks));
        [$top, $tick] = self::scale(max($peak, (float) $limit));
        $dated = $range !== '24h';

        $chart += [
            'figures' => self::figures($history, $limit, $interval, $now, $zone),
            'label' => $name.', '.self::rangeLabel($range).'. '.__('Response time in milliseconds. Gaps mean no measurements.'),
            'yTicks' => array_map(fn (int $value) => ['y' => self::y($value, $top), 'label' => number_format($value)], range(0, $top, $tick)),
            'xTicks' => self::timeTicks($history['start'], $history['end'], $range, $zone),
            'limit' => $limit === null ? null : [
                'y' => self::y($limit, $top),
                'label' => mb_strtoupper(__('Slow above :ms ms', ['ms' => number_format($limit)])),
            ],
            'data' => [
                'start' => $history['start'],
                'step' => $step * $size,
                'zone' => $zone,
                'top' => $top,
                'span' => $style === self::BARS,
                'dated' => $dated,
                'points' => array_map(fn (array $mark) => self::point($mark, $limit), $marks),
                'text' => array_filter([
                    'none' => __('No measurements'),
                    'range' => __('fastest :min · slowest :max'),
                    'to' => $style === self::BARS ? __(':from to :to') : null,
                    'slow' => $limit === null ? null : __('Above the slow limit'),
                ]),
            ],
        ];

        if ($style === self::BARS) {
            return $chart + [
                'bars' => self::bars($marks, $top, $limit),
                'rows' => self::rows($marks, $limit, $zone, $dated),
                'legend' => array_values(array_filter([
                    ['bar', self::perBarLabel($range)],
                    $limit === null ? null : ['bar slow', __('Above the slow limit')],
                    ['none', __('No measurements')],
                ])),
            ];
        }

        $hours = self::withStates(self::fold($history['buckets'], self::BAND_TABLE_BUCKETS, $step), $step * self::BAND_TABLE_BUCKETS, $interval, $now);

        return $chart + self::band($marks, $top, $interval) + [
            'rows' => self::rows($hours, null, $zone, $dated),
            'legend' => [['line', __('Average')], ['band', __('Fastest to slowest check')]],
        ];
    }

    /** "24 h" and its neighbours, for the range switch. @return array<string, string> */
    public static function rangeNames(): array
    {
        return ['24h' => __('24 h'), '7d' => __('7 d'), '30d' => __('30 d')];
    }

    /**
     * Buckets folded $size at a time into the marks that get drawn. The average weighs every check equally.
     *
     * @param  list<array{at:int, avg:float|null, min:int|null, max:int|null, sum:int, count:int}>  $buckets
     * @return list<array{at:int, span:int, avg:float|null, min:int|null, max:int|null}>
     */
    private static function fold(array $buckets, int $size, int $step): array
    {
        $marks = [];
        foreach (array_chunk($buckets, $size) as $chunk) {
            $count = array_sum(array_column($chunk, 'count'));
            $measured = array_filter($chunk, fn (array $bucket) => $bucket['count'] > 0);
            $marks[] = [
                'at' => $chunk[0]['at'],
                'span' => $step * $size,
                'avg' => $count ? (float) (array_sum(array_column($chunk, 'sum')) / $count) : null,
                'min' => $count ? min(array_column($measured, 'min')) : null,
                'max' => $count ? max(array_column($measured, 'max')) : null,
            ];
        }

        return $marks;
    }

    /**
     * Gives every mark a state: 'data', 'gap' (a check was due and nothing was measured) or
     * 'idle' (nothing was due: the check runs less often than one mark is long, or its turn
     * has not come yet). Only a gap is drawn as missing.
     *
     * @param  list<array{at:int, span:int, avg:float|null, min:int|null, max:int|null}>  $marks
     * @return list<array{at:int, span:int, avg:float|null, min:int|null, max:int|null, state:string}>
     */
    private static function withStates(array $marks, int $span, int $interval, int $now): array
    {
        $reach = self::reach($span, $interval);
        $notDueBefore = $now - (int) (self::LATE_FACTOR * $interval);
        $measured = array_keys(array_filter($marks, fn (array $mark) => $mark['avg'] !== null));
        $previous = null;
        $pointer = 0;

        foreach ($marks as $i => $mark) {
            if ($mark['avg'] !== null) {
                $marks[$i]['state'] = 'data';
                $previous = $i;

                continue;
            }
            while (isset($measured[$pointer]) && $measured[$pointer] < $i) {
                $pointer++;
            }
            $next = $measured[$pointer] ?? null;
            $idle = match (true) {
                $previous !== null && $next !== null => $next - $previous <= $reach,
                $next !== null => $next < $reach,
                default => $mark['at'] > $notDueBefore,
            };
            $marks[$i]['state'] = $idle ? 'idle' : 'gap';
        }

        return $marks;
    }

    /** How many marks two measurements may lie apart and still belong together. */
    private static function reach(int $span, int $interval): int
    {
        return max(1, (int) floor(self::LATE_FACTOR * $interval / $span));
    }

    /**
     * The top of the scale and the distance between its lines: round numbers, three to five lines above zero.
     *
     * @return array{0:int, 1:int}
     */
    private static function scale(float $peak): array
    {
        $peak = max(1.0, $peak * 1.08);
        $rough = $peak / 5;
        $magnitude = 10 ** floor(log10(max(1.0, $rough)));
        $step = 10 * $magnitude;
        foreach ($magnitude >= 10 ? [1, 2, 2.5, 5] : [1, 2, 5] as $factor) {
            if ($factor * $magnitude >= $rough) {
                $step = $factor * $magnitude;
                break;
            }
        }
        $step = (int) $step;

        return [(int) ceil($peak / $step) * $step, $step];
    }

    /** A value as a distance from the top of the plot, in percent. */
    private static function y(float $value, int $top): float
    {
        return round(100 - min(100, $value / $top * 100), 2);
    }

    /**
     * @param  array{checks:int, average:float|null, slowest:array{ms:int, at:int}|null, latest:int|null, above:int, start:int, end:int, step:int, range:string, buckets:list<array<string, mixed>>}  $history
     * @return list<array{key:string, value:string, note:string}>
     */
    private static function figures(array $history, ?int $limit, int $interval, int $now, string $zone): array
    {
        $measured = array_values(array_filter($history['buckets'], fn (array $bucket) => $bucket['avg'] !== null));
        $averages = array_column($measured, 'avg');
        sort($averages);
        $last = $measured[count($measured) - 1];
        $average = (float) $history['average'];
        $step = $history['step'];
        $dated = $history['range'] !== '24h';

        // "Now" only while checks still come in: a paused check keeps its last answer, with its time.
        $fresh = $now - ($last['at'] + $step) <= max($step, (int) (self::LATE_FACTOR * $interval));
        $difference = $average > 0 ? (int) round(($average - $last['avg']) / $average * 100) : 0;
        $figures = [
            $fresh ? [
                'key' => __('Now'),
                'value' => self::ms($last['avg']),
                'note' => match (true) {
                    $difference > 0 => __(':percent% under the average', ['percent' => $difference]),
                    $difference < 0 => __(':percent% above the average', ['percent' => -$difference]),
                    default => __('equal to the average'),
                },
            ] : [
                'key' => __('Last measured'),
                'value' => self::ms($last['avg']),
                'note' => self::moment((int) $history['latest'], $zone, true),
            ],
            ['key' => __('Average'), 'value' => self::ms($average), 'note' => self::rangeLabel($history['range'])],
            // Of the buckets, so of the time: one slow check does not move it, a slow hour does.
            ['key' => __('95% under'), 'value' => self::ms($averages[min(count($averages) - 1, (int) floor(count($averages) * 0.95))]), 'note' => __('of the time')],
            [
                'key' => __('Slowest'),
                'value' => self::ms($history['slowest']['ms']),
                'note' => $dated ? self::moment($history['slowest']['at'], $zone, true) : __('at :time', ['time' => self::moment($history['slowest']['at'], $zone, false)]),
            ],
        ];
        if ($limit !== null) {
            // The slow checks times the interval, not the buckets with a slow average: an
            // hour with 25 slow minutes is 25 minutes, not the whole hour or six of them.
            $above = min($history['above'] * $interval, $history['end'] - $history['start']);
            $figures[] = ['key' => __('Above the limit'), 'value' => self::duration($above), 'note' => __('limit :ms ms', ['ms' => number_format($limit)])];
        }

        return $figures;
    }

    /**
     * Time labels on round wall clock times in the display zone, however the buckets happen to fall.
     *
     * @return list<array{x:float, label:string, alt:bool}>
     */
    public static function timeTicks(int $start, int $end, string $range, string $zone): array
    {
        [$hours, $format] = match ($range) {
            '24h' => [4, 'H:i'],
            '7d' => [24, 'D j'],
            default => [120, 'j M'],
        };
        $ticks = [];
        $cursor = Carbon::createFromTimestamp($start, $zone)->startOfDay();
        while ($cursor->getTimestamp() < $end) {
            $x = round(($cursor->getTimestamp() - $start) / ($end - $start) * 100, 2);
            // A label right on an edge would hang outside the plot.
            if ($x >= 3 && $x <= 97) {
                $ticks[] = ['x' => $x, 'label' => $cursor->translatedFormat($format), 'alt' => count($ticks) % 2 === 1];
            }
            // Days by the calendar, so a tick stays on midnight across a change of summer time.
            $cursor = $hours < 24 ? $cursor->copy()->addHours($hours) : $cursor->copy()->addDays(intdiv($hours, 24))->startOfDay();
        }

        return $ticks;
    }

    /**
     * @param  list<array{at:int, span:int, avg:float|null, min:int|null, max:int|null, state:string}>  $marks
     * @return list<array{i:int, x:float, w:float, y:float|null, tone:string}>
     */
    private static function bars(array $marks, int $top, ?int $limit): array
    {
        $slot = 100 / count($marks);
        $bars = [];
        foreach ($marks as $i => $mark) {
            if ($mark['state'] === 'idle') {
                continue;
            }
            $bars[] = [
                'i' => $i,
                'x' => round($i * $slot + $slot * 0.1, 3),
                'w' => round($slot * 0.8, 3),
                // Never flatter than one percent: a bar of 2 ms on a scale of 2,500 is still a bar.
                'y' => $mark['avg'] === null ? null : min(99.0, self::y($mark['avg'], $top)),
                'tone' => match (true) {
                    $mark['avg'] === null => 'none',
                    $limit !== null && $mark['avg'] > $limit => 'slow',
                    default => 'ok',
                },
            ];
        }

        return $bars;
    }

    /**
     * The band and its line, one pair of paths per unbroken run; a measurement on its own becomes a dot.
     *
     * @param  list<array{at:int, span:int, avg:float|null, min:int|null, max:int|null, state:string}>  $marks
     * @return array{runs:list<array{band:string, line:string}>, dots:list<array{x:float, y:float, from:float, to:float}>, end:array{x:float, y:float}}
     */
    private static function band(array $marks, int $top, int $interval): array
    {
        $count = count($marks);
        $reach = self::reach($marks[0]['span'], $interval);
        $groups = [];
        $previous = null;
        foreach ($marks as $i => $mark) {
            if ($mark['avg'] === null) {
                continue;
            }
            if ($previous === null || $i - $previous > $reach) {
                $groups[] = [];
            }
            $groups[count($groups) - 1][] = $i;
            $previous = $i;
        }

        $x = fn (int $i) => round(($i + 0.5) / $count * self::BAND_WIDTH, 1);
        $y = fn (float $value) => round(self::BAND_HEIGHT - min(1, $value / $top) * self::BAND_HEIGHT, 1);
        $path = fn (array $indexes, string $key) => implode(' L', array_map(fn (int $i) => $x($i).','.$y((float) $marks[$i][$key]), $indexes));
        $percent = fn (int $i) => round(($i + 0.5) / $count * 100, 3);

        $runs = [];
        $dots = [];
        foreach ($groups as $indexes) {
            if (count($indexes) === 1) {
                $mark = $marks[$indexes[0]];
                $dots[] = ['x' => $percent($indexes[0]), 'y' => self::y($mark['avg'], $top), 'from' => self::y((float) $mark['max'], $top), 'to' => self::y((float) $mark['min'], $top)];

                continue;
            }
            $runs[] = [
                'band' => 'M'.$path($indexes, 'max').' L'.$path(array_reverse($indexes), 'min').' Z',
                'line' => 'M'.$path($indexes, 'avg'),
            ];
        }

        return ['runs' => $runs, 'dots' => $dots, 'end' => ['x' => $percent($previous), 'y' => self::y($marks[$previous]['avg'], $top)]];
    }

    /**
     * One mark for the script that shows a readout: [average, fastest, slowest], with a 1 behind
     * it when the average is above the limit; null for a gap, 0 for a mark where nothing was due.
     *
     * @param  array{avg:float|null, min:int|null, max:int|null, state:string}  $mark
     * @return list<int>|int|null
     */
    private static function point(array $mark, ?int $limit): array|int|null
    {
        return match ($mark['state']) {
            'idle' => 0,
            'gap' => null,
            default => [(int) round($mark['avg']), $mark['min'], $mark['max'], ...($limit !== null && $mark['avg'] > $limit ? [1] : [])],
        };
    }

    /**
     * The same marks as a table, for a screen reader and for anyone without the script.
     *
     * @param  list<array{at:int, span:int, avg:float|null, min:int|null, max:int|null, state:string}>  $marks
     * @return list<array{when:string, avg:string|null, min:string|null, max:string|null, slow:bool}>
     */
    private static function rows(array $marks, ?int $limit, string $zone, bool $dated): array
    {
        $rows = [];
        foreach ($marks as $mark) {
            if ($mark['state'] === 'idle') {
                continue;
            }
            $rows[] = [
                'when' => __(':from to :to', ['from' => self::moment($mark['at'], $zone, $dated), 'to' => self::moment($mark['at'] + $mark['span'], $zone, false)]),
                'avg' => $mark['avg'] === null ? null : self::ms($mark['avg']),
                'min' => $mark['avg'] === null ? null : self::ms($mark['min']),
                'max' => $mark['avg'] === null ? null : self::ms($mark['max']),
                'slow' => $limit !== null && $mark['avg'] !== null && $mark['avg'] > $limit,
            ];
        }

        return $rows;
    }

    private static function perBarLabel(string $range): string
    {
        return match ($range) {
            '7d' => __('Average per hour'),
            '30d' => __('Average per 6 hours'),
            default => __('Average per 15 minutes'),
        };
    }

    private static function rangeLabel(string $range): string
    {
        return match ($range) {
            '7d' => __('last 7 days'),
            '30d' => __('last 30 days'),
            default => __('last 24 hours'),
        };
    }

    private static function ms(float|int $value): string
    {
        return number_format((int) round($value)).' ms';
    }

    /** "09:15", or "Mon 30 Nov, 09:15" where the day is not obvious. */
    private static function moment(int $timestamp, string $zone, bool $dated): string
    {
        return Carbon::createFromTimestamp($timestamp, $zone)->translatedFormat($dated ? 'D j M, H:i' : 'H:i');
    }

    /** "45 m", "1 h 15 m" or "2 d 6 h"; a whole number of hours or days stands alone ("5 h"). */
    public static function duration(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);
        $hours = intdiv($minutes, 60);

        return match (true) {
            $minutes < 60 => __(':minutes m', ['minutes' => $minutes]),
            $minutes < 1440 => $minutes % 60 === 0 ? __(':hours h', ['hours' => $hours]) : __(':hours h :minutes m', ['hours' => $hours, 'minutes' => $minutes % 60]),
            default => $hours % 24 === 0 ? __(':days d', ['days' => intdiv($hours, 24)]) : __(':days d :hours h', ['days' => intdiv($hours, 24), 'hours' => $hours % 24]),
        };
    }
}
