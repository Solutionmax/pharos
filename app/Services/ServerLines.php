<?php

namespace App\Services;

use App\Models\Component;
use App\Models\ServerAgent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A server on the public page whose admin ticked "Show the numbers on the public page": CPU and
 * RAM over the last 24 hours, one point per five minutes, two lines on one scale of 0 to 100%.
 * It takes the place of the 90 days of uptime bars, which read as nothing more than "100.00%"
 * for a server. Worked out here so the view only draws; the chart is complete without a script,
 * pharos-status.js only adds the readout on hover.
 */
class ServerLines
{
    /** Seconds per point, and points in the 24 hours. */
    public const STEP = 300;

    public const POINTS = 288;

    /** The coordinates of the lines: ten units per point across, tenths of a percent up. */
    public const WIDTH = self::POINTS * 10;

    public const HEIGHT = 1000;

    /** Hours between two time labels under the plot: four of them in a day, then "Now". */
    private const TICK_HOURS = 6;

    /** A label closer to the left end than this (percent) starts at its tick instead of centring on it. */
    private const TICK_EDGE = 6;

    public function __construct(private ServerStrip $strip) {}

    /**
     * The chart of a component, or null for every row that keeps its uptime bars: anything that
     * is not a server, and a server whose numbers are not public.
     *
     * @return array<string, mixed>|null
     */
    public function for(Component $component): ?array
    {
        $agent = $component->source === 'agent' ? $component->serverAgent : null;
        if ($agent === null || ! $agent->show_numbers) {
            return null;
        }

        $end = intdiv(now()->getTimestamp(), self::STEP) * self::STEP + self::STEP;
        $start = $end - self::STEP * self::POINTS;
        $values = $this->read($agent, $start);
        $zone = Clock::timezone();
        $now = $this->now($agent);
        $empty = array_filter([...$values['cpu'], ...$values['ram']], fn (?int $v) => $v !== null) === [];

        return [
            'cpu' => self::lines($values['cpu'], true),
            'ram' => self::lines($values['ram'], false),
            'empty' => $empty,
            'ticks' => self::ticks($start, $zone),
            'legend' => ['cpu' => $now['cpu'], 'ram' => $now['ram']],
            'notes' => array_values(array_filter([$now['disk'], $now['temp']], fn (?array $cell) => $cell !== null && ! $cell['off'])),
            'label' => self::label($component->name, $now, $empty),
            'data' => [
                'start' => $start,
                'step' => self::STEP,
                'zone' => $zone,
                'today' => Clock::now()->startOfDay()->getTimestamp(),
                'cpu' => array_map(self::percent(...), $values['cpu']),
                'ram' => array_map(self::percent(...), $values['ram']),
                'text' => [
                    'today' => __('Today'),
                    'yesterday' => __('Yesterday'),
                    'cpu' => __('CPU'),
                    'ram' => __('RAM'),
                    'none' => __('No measurements'),
                ],
            ],
        ];
    }

    /**
     * The average of every five minutes in tenths of a percent; null where no report came in.
     * One query, bounded by the window and served by the index on component and time.
     *
     * @return array{cpu: list<int|null>, ram: list<int|null>}
     */
    private function read(ServerAgent $agent, int $start): array
    {
        $sums = $counts = ['cpu' => array_fill(0, self::POINTS, 0), 'ram' => array_fill(0, self::POINTS, 0)];

        $rows = DB::table('server_samples')->where('component_id', $agent->component_id)
            ->where('reported_at', '>=', gmdate('Y-m-d H:i:s', $start))
            ->where('reported_at', '<', gmdate('Y-m-d H:i:s', $start + self::STEP * self::POINTS))
            ->select(['reported_at', 'cpu', 'ram'])->cursor();
        foreach ($rows as $row) {
            $at = strtotime($row->reported_at.' UTC');
            $i = $at === false ? -1 : intdiv($at - $start, self::STEP);
            if ($i < 0 || $i >= self::POINTS) {
                continue;
            }
            foreach (['cpu', 'ram'] as $measure) {
                if ($row->{$measure} !== null) {
                    $sums[$measure][$i] += (int) $row->{$measure};
                    $counts[$measure][$i]++;
                }
            }
        }

        $average = fn (int $sum, int $count) => $count === 0 ? null : (int) round($sum / $count);

        return [
            'cpu' => array_map($average, $sums['cpu'], $counts['cpu']),
            'ram' => array_map($average, $sums['ram'], $counts['ram']),
        ];
    }

    /**
     * One path per unbroken run of points: a five minutes without a report breaks the line, nothing
     * is drawn across it. A point on its own has no neighbour to join, so it becomes a dot. With
     * $fill each run also gets the area under it.
     *
     * @param  list<int|null>  $tenths
     * @return array{runs: list<string>, fills: list<string>, dots: list<array{x: float, y: float}>}
     */
    private static function lines(array $tenths, bool $fill): array
    {
        $runs = [];
        $run = [];
        foreach ([...$tenths, null] as $i => $value) {
            if ($value !== null) {
                $run[$i] = $value;
            } elseif ($run !== []) {
                $runs[] = $run;
                $run = [];
            }
        }

        $x = fn (int $i) => $i * 10 + 5;
        $y = fn (int $value) => self::HEIGHT - max(0, min(self::HEIGHT, $value));
        $lines = ['runs' => [], 'fills' => [], 'dots' => []];
        foreach ($runs as $run) {
            if (count($run) === 1) {
                $i = (int) array_key_first($run);
                $lines['dots'][] = ['x' => round(($i + 0.5) / self::POINTS * 100, 3), 'y' => round($y($run[$i]) / self::HEIGHT * 100, 2)];

                continue;
            }
            $path = 'M'.implode('L', array_map(fn (int $i, int $value) => $x($i).','.$y($value), array_keys($run), $run));
            $lines['runs'][] = $path;
            if ($fill) {
                $lines['fills'][] = $path.'L'.$x((int) array_key_last($run)).','.self::HEIGHT.'L'.$x((int) array_key_first($run)).','.self::HEIGHT.'Z';
            }
        }

        return $lines;
    }

    /**
     * Four labels on whole hours of the display zone, six hours apart, from the first whole hour
     * in the window. "Now" closes the row at the right end; the view adds it.
     *
     * @return list<array{x: float, label: string, start: bool}>
     */
    private static function ticks(int $start, string $zone): array
    {
        $span = self::STEP * self::POINTS;
        $first = Carbon::createFromTimestamp($start, $zone)->startOfHour()->getTimestamp();
        if ($first < $start) {
            $first += 3600;
        }

        $ticks = [];
        for ($at = $first; $at < $start + $span - 3 * 3600; $at += self::TICK_HOURS * 3600) {
            $x = round(($at - $start) / $span * 100, 2);
            $ticks[] = ['x' => $x, 'label' => Carbon::createFromTimestamp($at, $zone)->format('H:i'), 'start' => $x < self::TICK_EDGE];
        }

        return $ticks;
    }

    /**
     * The numbers of now, the same as the Components screen: only while the agent reports, as a
     * server that stopped has no "now". A measure without a value keeps its place in the key.
     *
     * @return array{cpu: array{key: string, value: string|null, hi: bool}, ram: array{key: string, value: string|null, hi: bool}, disk: array<string, mixed>|null, temp: array<string, mixed>|null}
     */
    private function now(ServerAgent $agent): array
    {
        $cells = $agent->isSilent() ? null : $this->strip->server($agent);
        $cells = $cells === null ? [] : array_combine(ServerAgent::MEASURES, $cells);
        $key = fn (string $measure, string $name) => [
            'key' => $name,
            'value' => isset($cells[$measure]) && ! $cells[$measure]['off'] ? (string) $cells[$measure]['value'] : null,
            'hi' => (bool) ($cells[$measure]['hi'] ?? false),
        ];

        return [
            'cpu' => $key('cpu', __('CPU')),
            'ram' => $key('ram', __('RAM')),
            'disk' => $cells['disk'] ?? null,
            'temp' => $cells['temp'] ?? null,
        ];
    }

    /** @param  array{cpu: array{value: string|null}, ram: array{value: string|null}}  $now */
    private static function label(string $name, array $now, bool $empty): string
    {
        $label = __(':name, CPU and RAM use over the last 24 hours, in percent.', ['name' => $name]);
        if ($empty) {
            return $label.' '.__('No reports in the last 24 hours.');
        }
        if ($now['cpu']['value'] !== null && $now['ram']['value'] !== null) {
            $label .= ' '.__('Now: CPU :cpu, RAM :ram.', ['cpu' => $now['cpu']['value'], 'ram' => $now['ram']['value']]);
        }

        return $label;
    }

    /** Tenths of a percent as a whole percent, for the readout. */
    private static function percent(?int $tenths): ?int
    {
        return $tenths === null ? null : (int) round($tenths / 10);
    }
}
