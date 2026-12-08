<?php

namespace App\Services;

use App\Models\ServerAgent;
use App\Models\ServerContainer;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The strip under a server or a container on the Components screen: per measure the number
 * of now, a bar with a mark where the limit is, and one line under it. Orange above a limit,
 * with how long already ("12 min above 90%").
 *
 * A cell: key, value, width (percent of the bar, null for no bar), mark (percent, or null),
 * note, hi (above a limit), off (nothing to measure).
 */
class ServerStrip
{
    public function __construct(protected ServerLimits $limits) {}

    /** "14 s ago", "3 min ago", else the usual words. */
    public static function ago(\DateTimeInterface $moment): string
    {
        $seconds = max(0, now()->getTimestamp() - $moment->getTimestamp());

        return match (true) {
            $seconds < 60 => __(':count s ago', ['count' => $seconds]),
            $seconds < 3600 => __(':count min ago', ['count' => intdiv($seconds, 60)]),
            default => Carbon::instance($moment)->diffForHumans(),
        };
    }

    /** @return list<array<string, mixed>>|null null while the agent has never reported */
    public function server(ServerAgent $agent): ?array
    {
        $last = $agent->last;
        if ($agent->reported_at === null || $last === null) {
            return null;
        }
        $names = ['cpu' => __('CPU'), 'ram' => __('RAM'), 'disk' => __('Disk'), 'temp' => __('Temp')];
        $cells = [];
        foreach (ServerAgent::MEASURES as $measure) {
            $value = $last[$measure] ?? null;
            if ($measure === 'disk') {
                $disk = $agent->watchedDisk($last['disks'] ?? []);
                $value = $disk === null ? null : round($disk['used'] / $disk['total'] * 100, 1);
            }
            $unit = $measure === 'temp' ? ' °C' : '%';
            if ($value === null) {
                $cells[] = ['key' => $names[$measure], 'value' => $measure === 'temp' ? __('no sensor') : __('none'), 'width' => null, 'mark' => null, 'note' => '', 'hi' => false, 'off' => true];

                continue;
            }
            $limit = $agent->limits($measure)[0];
            $above = ServerLimits::above($value, $limit) ? $this->limits->aboveFor($agent, $measure, now()) : null;
            $cells[] = [
                'key' => $names[$measure],
                'value' => ($measure === 'temp' ? ServerChart::degrees($value) : ServerChart::percent($value)),
                'width' => min(100.0, max(0.0, (float) $value)),
                'mark' => $limit === null ? null : min(100, $limit),
                'note' => match (true) {
                    $above !== null => __(':minutes min above :limit', ['minutes' => $above['minutes'], 'limit' => $above['limit'].$unit]),
                    $limit === null => __('no limit'),
                    default => __('limit :limit', ['limit' => $limit.$unit]),
                },
                'hi' => $above !== null,
                'off' => false,
            ];
        }

        return $cells;
    }

    /** @return list<array<string, mixed>> */
    public function container(ServerContainer $container, ServerAgent $agent): array
    {
        $running = $container->state === 'running';
        $gone = $container->isGone();
        $stopped = $gone || ! $running;
        $since = $container->state_since ?? $container->seen_at;

        $memTotal = $container->mem_limit_kib ?: ($agent->last['mem_total'] ?? null);
        $ram = $container->mem_kib !== null && $memTotal ? round($container->mem_kib / $memTotal * 100, 1) : null;
        $ramLimit = $agent->ram_degraded;
        $cpu = $container->cpu === null ? null : $container->cpu / 10;
        $lastHour = $container->restartsWithin(3600);
        $tooOften = $lastHour > (int) $agent->restart_limit;

        return [
            [
                'key' => __('State'), 'value' => $gone ? __('gone') : $container->state, 'width' => null, 'mark' => null,
                'note' => $running && $container->started_at && ! $gone
                    ? __('up :time', ['time' => $container->started_at->diffForHumans(['syntax' => CarbonInterface::DIFF_ABSOLUTE])])
                    : __('since :time', ['time' => $since?->translatedFormat($since->isToday() ? 'H:i' : 'j M H:i') ?? '']),
                'hi' => $stopped, 'off' => false,
            ],
            [
                'key' => __('CPU'), 'value' => $cpu === null ? __('none') : ServerChart::percent($cpu),
                'width' => $cpu === null ? null : min(100.0, $cpu), 'mark' => null,
                'note' => __('100% is one core'), 'hi' => false, 'off' => $cpu === null,
            ],
            [
                'key' => __('RAM'), 'value' => $ram === null ? __('none') : ($ram < 1 && $ram > 0 ? number_format($ram, 1).'%' : ServerChart::percent($ram)),
                'width' => $ram, 'mark' => $ramLimit,
                'note' => $container->mem_kib === null ? '' : ($container->mem_limit_kib
                    ? __(':used of :limit', ['used' => ServerChart::size($container->mem_kib), 'limit' => ServerChart::size($container->mem_limit_kib)])
                    : __(':used, no limit', ['used' => ServerChart::size($container->mem_kib)])),
                'hi' => ServerLimits::above($ram, $ramLimit), 'off' => $ram === null,
            ],
            [
                'key' => __('Restarts'), 'value' => (string) ($tooOften ? $lastHour : $container->restartsWithin(86400)), 'width' => null, 'mark' => null,
                'note' => $tooOften ? __('limit :count per hour', ['count' => $agent->restart_limit]) : __('last 24 hours'),
                'hi' => $tooOften, 'off' => false,
            ],
            [
                'key' => __('Health'),
                'value' => $stopped ? __('none') : ($container->health === 'none' ? __('no check') : $container->health),
                'width' => null, 'mark' => null,
                'note' => match (true) {
                    $stopped => __('not running'),
                    $container->health === 'none' => __('not in the image'),
                    default => __('own HEALTHCHECK'),
                },
                'hi' => ! $stopped && $container->health === 'unhealthy', 'off' => $stopped || $container->health !== 'healthy',
            ],
        ];
    }
}
