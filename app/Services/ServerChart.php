<?php

namespace App\Services;

use App\Models\ServerAgent;
use App\Support\Bytes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The server panel on a server's edit screen: the four numbers of now and one chart of
 * CPU, RAM, disk or temperature. Same panel and the same marks as the response time chart,
 * so it reads as one product; worked out here so the view only draws.
 */
class ServerChart
{
    /** Seconds per bar and bars per range: quarters of an hour, hours, quarters of a day. */
    public const RANGES = [
        '24h' => ['step' => 900, 'bars' => 96],
        '7d' => ['step' => 3600, 'bars' => 168],
        '30d' => ['step' => 21600, 'bars' => 120],
    ];

    /** Rows are read a day at a time, at most 1,440 for an agent that reports every minute. */
    private const SLICE = 86400;

    /** The measure to show: the one asked for, else the one above a limit now, else CPU. */
    public static function measure(mixed $value, ServerAgent $agent): string
    {
        if (is_string($value) && in_array($value, ServerAgent::MEASURES, true)) {
            return $value;
        }
        foreach (ServerAgent::MEASURES as $measure) {
            if (ServerLimits::above($agent->last[$measure] ?? null, $agent->limits($measure)[0])) {
                return $measure;
            }
        }

        return 'cpu';
    }

    /** @return array<string, string> measure => its name on the switch */
    public static function measureNames(): array
    {
        return ['cpu' => __('CPU'), 'ram' => __('RAM'), 'disk' => __('Disk'), 'temp' => __('Temp')];
    }

    /** @return array<string, mixed> */
    public function build(ServerAgent $agent, mixed $measure, mixed $range): array
    {
        $measure = self::measure($measure, $agent);
        $range = LatencyHistory::range($range);
        ['step' => $step, 'bars' => $count] = self::RANGES[$range];
        $end = self::windowEnd($step);
        $start = $end - $step * $count;
        [$buckets, $average, $peak, $reportsAbove] = $this->read($agent, $start, $end, $step, $count);

        $limit = $agent->limits($measure)[0];
        $values = $buckets[$measure];
        $top = $measure === 'temp' ? max(100, (int) ceil((max(array_filter($values, fn ($v) => $v !== null) ?: [0]) + 5) / 20) * 20) : 100;
        $zone = Clock::timezone();
        $unit = $measure === 'temp' ? ' °C' : '%';
        // Each report above the limit stands for the minute between two reports; bars whose
        // average was above it counted their whole hour or six hours.
        // ponytail: the agent reports once a minute; read the real gaps if that ever varies.
        $above = min($reportsAbove[$measure] * 60, $end - $start);

        return [
            'measure' => $measure,
            'range' => $range,
            'empty' => array_filter($values, fn ($v) => $v !== null) === [],
            'figures' => $this->figures($agent, $measure, $range, $average, $peak, $limit === null ? null : $above, $zone),
            'label' => $agent->component->name.', '.self::rangeLabel($range).'. '.self::measureLabel($measure).'.',
            'yTicks' => array_map(fn (int $v) => ['y' => self::y($v, $top), 'label' => (string) $v], range(0, $top, 20)),
            'xTicks' => LatencyChart::timeTicks($start, $end, $range, $zone),
            'limit' => $limit === null ? null : ['y' => self::y($limit, $top), 'label' => mb_strtoupper(__('Degraded above :limit', ['limit' => $limit.$unit]))],
            'bars' => $this->bars($values, $top, $limit, $start, $step, $zone, $range !== '24h', $unit),
            'legend' => [
                ['bar', __(match ($range) {
                    '7d' => ':measure per hour', '30d' => ':measure per 6 hours', default => ':measure per 15 minutes'
                }, ['measure' => self::useName($measure)])],
                ...($limit === null ? [] : [['bar slow', __('Above the limit')]]),
            ],
        ];
    }

    /**
     * Averages per bar of every measure, the average over the window, the highest reading
     * and how many reports were above each measure's Degraded limit.
     *
     * @return array{0: array<string, list<float|null>>, 1: array<string, float|null>, 2: array<string, array{v: float, at: int}|null>, 3: array<string, int>}
     */
    private function read(ServerAgent $agent, int $start, int $end, int $step, int $count): array
    {
        $sums = $counts = [];
        $total = $totalCount = array_fill_keys(ServerAgent::MEASURES, 0);
        $peak = array_fill_keys(ServerAgent::MEASURES, null);
        $above = array_fill_keys(ServerAgent::MEASURES, 0);
        foreach (ServerAgent::MEASURES as $m) {
            $sums[$m] = array_fill(0, $count, 0);
            $counts[$m] = array_fill(0, $count, 0);
        }

        for ($from = $start; $from < $end; $from += self::SLICE) {
            $rows = DB::table('server_samples')->where('component_id', $agent->component_id)
                ->where('reported_at', '>=', gmdate('Y-m-d H:i:s', $from))
                ->where('reported_at', '<', gmdate('Y-m-d H:i:s', min($end, $from + self::SLICE)))
                ->orderBy('reported_at')->select(['reported_at', ...ServerAgent::MEASURES])->cursor();
            foreach ($rows as $row) {
                $at = strtotime($row->reported_at.' UTC');
                $bucket = $at === false ? -1 : intdiv($at - $start, $step);
                if ($bucket < 0 || $bucket >= $count) {
                    continue;
                }
                foreach (ServerAgent::MEASURES as $m) {
                    if ($row->{$m} === null) {
                        continue;
                    }
                    $v = $row->{$m} / 10;
                    $sums[$m][$bucket] += $v;
                    $counts[$m][$bucket]++;
                    $total[$m] += $v;
                    $totalCount[$m]++;
                    if ($peak[$m] === null || $v >= $peak[$m]['v']) {
                        $peak[$m] = ['v' => $v, 'at' => (int) $at];
                    }
                    if (ServerLimits::above($v, $agent->limits($m)[0])) {
                        $above[$m]++;
                    }
                }
            }
        }

        $buckets = [];
        foreach (ServerAgent::MEASURES as $m) {
            $buckets[$m] = array_map(fn (float|int $sum, int $n) => $n ? round($sum / $n, 1) : null, $sums[$m], $counts[$m]);
        }
        $average = array_map(fn (string $m) => $totalCount[$m] ? $total[$m] / $totalCount[$m] : null, array_combine(ServerAgent::MEASURES, ServerAgent::MEASURES));

        return [$buckets, $average, $peak, $above];
    }

    /**
     * @param  array<string, float|null>  $average
     * @param  array<string, array{v: float, at: int}|null>  $peak
     * @return list<array{key: string, value: string, note: string}>
     */
    private function figures(ServerAgent $agent, string $measure, string $range, array $average, array $peak, ?int $aboveSeconds, string $zone): array
    {
        $last = $agent->last ?? [];
        $disk = $agent->watchedDisk($last['disks'] ?? []);
        $figures = [
            ['key' => __('CPU'), 'value' => self::percent($last['cpu'] ?? null), 'note' => $average['cpu'] === null ? '' : __('average :value, :range', ['value' => self::percent($average['cpu']), 'range' => self::rangeLabel($range)])],
            ['key' => __('RAM'), 'value' => self::percent($last['ram'] ?? null), 'note' => isset($last['mem_total']) ? __(':used of :total', ['used' => self::size($last['mem_used']), 'total' => self::size($last['mem_total'])]) : ''],
            ['key' => trim(__('Disk').' '.($disk['mount'] ?? '')), 'value' => $disk ? self::percent($disk['used'] / $disk['total'] * 100) : __('none'), 'note' => $disk ? __(':free free of :total', ['free' => self::size($disk['total'] - $disk['used']), 'total' => self::size($disk['total'])]) : ''],
        ];
        if (isset($last['temp'])) {
            $figures[] = ['key' => __('Temperature'), 'value' => self::degrees($last['temp']), 'note' => $peak['temp'] === null ? '' : __('highest :value at :time', [
                'value' => self::degrees($peak['temp']['v']),
                'time' => Carbon::createFromTimestamp($peak['temp']['at'], $zone)->translatedFormat($range === '24h' ? 'H:i' : 'D j M, H:i'),
            ])];
        }
        if ($aboveSeconds !== null) {
            $limit = $agent->limits($measure)[0];
            $figures[] = ['key' => __('Above the limit'), 'value' => LatencyChart::duration($aboveSeconds), 'note' => __(':measure, limit :limit', ['measure' => ['cpu' => __('CPU'), 'ram' => __('RAM'), 'disk' => __('disk'), 'temp' => __('temperature')][$measure], 'limit' => $limit.($measure === 'temp' ? ' °C' : '%')])];
        }

        return $figures;
    }

    /**
     * @param  list<float|null>  $values
     * @return list<array{x: float, w: float, y: float, tone: string, title: string}>
     */
    private function bars(array $values, int $top, ?int $limit, int $start, int $step, string $zone, bool $dated, string $unit): array
    {
        $slot = 100 / count($values);
        $bars = [];
        foreach ($values as $i => $value) {
            if ($value === null) {
                continue;
            }
            $at = Carbon::createFromTimestamp($start + $i * $step, $zone);
            $bars[] = [
                'x' => round($i * $slot + $slot * 0.1, 3),
                'w' => round($slot * 0.8, 3),
                'y' => min(99.0, self::y($value, $top)),
                'tone' => ServerLimits::above($value, $limit) ? 'slow' : 'ok',
                'title' => $at->translatedFormat($dated ? 'D j M, H:i' : 'H:i').' · '.rtrim(rtrim(number_format($value, 1), '0'), '.').$unit,
            ];
        }

        return $bars;
    }

    /** The end of the window: the first multiple of $step seconds past local midnight after now. */
    private static function windowEnd(int $step): int
    {
        $local = Clock::now();
        $sinceMidnight = $local->hour * 3600 + $local->minute * 60 + $local->second;

        return $local->getTimestamp() - $sinceMidnight % $step + $step;
    }

    private static function y(float $value, int $top): float
    {
        return round(100 - min(100, max(0, $value) / $top * 100), 2);
    }

    private static function rangeLabel(string $range): string
    {
        return match ($range) {
            '7d' => __('last 7 days'),
            '30d' => __('last 30 days'),
            default => __('last 24 hours'),
        };
    }

    private static function useName(string $measure): string
    {
        return match ($measure) {
            'ram' => __('RAM use'),
            'disk' => __('Disk use'),
            'temp' => __('Temperature'),
            default => __('CPU use'),
        };
    }

    private static function measureLabel(string $measure): string
    {
        return $measure === 'temp' ? __('Temperature in degrees Celsius') : __(':measure in percent', ['measure' => self::useName($measure)]);
    }

    public static function percent(float|int|null $value): string
    {
        return $value === null ? __('none') : (string) (int) round($value).'%';
    }

    public static function degrees(float|int|null $value): string
    {
        return $value === null ? __('none') : (string) (int) round($value).' °C';
    }

    /** A size in KiB as "500 GB" or "19.5 GB". */
    public static function size(int|float $kib): string
    {
        return str_replace('.0 ', ' ', Bytes::human((int) round($kib * 1024)));
    }
}
