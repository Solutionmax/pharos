<?php

namespace App\Services;

use App\Enums\ComponentStatus;
use App\Models\ServerAgent;
use App\Models\ServerSample;

/**
 * Judges the numbers of a server against its limits. A measure only counts once it has
 * been above its limit for "Too high for" minutes in a row, so one busy moment changes
 * nothing. When each measure went above its limit is kept on the agent row and updated
 * on every report, so judging costs no look through the history.
 */
class ServerLimits
{
    /**
     * Since when each measure is above each of its limits, as Unix times; a measure back
     * under a limit drops out. Keys: "cpu" for the degraded limit, "cpu_outage" for the other.
     *
     * @param  array<string, float|null>  $values
     * @return array<string, int>
     */
    public function track(ServerAgent $agent, array $values, \DateTimeInterface $now): array
    {
        $before = $agent->above_since ?? [];
        $after = [];
        foreach (ServerAgent::MEASURES as $measure) {
            [$degraded, $outage] = $agent->limits($measure);
            foreach ([$measure => $degraded, $measure.'_outage' => $outage] as $key => $limit) {
                if (self::above($values[$measure] ?? null, $limit)) {
                    $after[$key] = (int) ($before[$key] ?? $now->getTimestamp());
                }
            }
        }

        return $after;
    }

    /**
     * The worst limit that has held for long enough, or null.
     *
     * @return array{measure: string, status: ComponentStatus, since: int, limit: int}|null
     */
    public function breach(ServerAgent $agent, \DateTimeInterface $now): ?array
    {
        $needed = max(1, (int) $agent->too_high_minutes) * 60;
        $worst = null;
        foreach (ServerAgent::MEASURES as $measure) {
            [$degraded, $outage] = $agent->limits($measure);
            foreach ([[$measure.'_outage', ComponentStatus::PartialOutage, $outage], [$measure, ComponentStatus::PerformanceIssues, $degraded]] as [$key, $status, $limit]) {
                $since = $agent->above_since[$key] ?? null;
                if ($since === null || $limit === null || $now->getTimestamp() - (int) $since < $needed) {
                    continue;
                }
                if ($worst === null || $status->value > $worst['status']->value) {
                    $worst = ['measure' => $measure, 'status' => $status, 'since' => (int) $since, 'limit' => (int) $limit];
                }
                break;
            }
        }

        return $worst;
    }

    /** The last $reports reports were all under every degraded limit. */
    public function calm(ServerAgent $agent, int $reports): bool
    {
        $samples = ServerSample::where('component_id', $agent->component_id)
            ->orderByDesc('reported_at')->orderByDesc('id')->limit($reports)->get();

        return $samples->count() === $reports && $samples->every(function (ServerSample $sample) use ($agent) {
            foreach (ServerAgent::MEASURES as $measure) {
                $tenths = $sample->getAttribute($measure);
                if (self::above($tenths === null ? null : $tenths / 10, $agent->limits($measure)[0])) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * How long a measure has been above its highest limit it is over, for the strip.
     *
     * @return array{minutes: int, limit: int}|null
     */
    public function aboveFor(ServerAgent $agent, string $measure, \DateTimeInterface $now): ?array
    {
        [$degraded, $outage] = $agent->limits($measure);
        foreach ([$measure.'_outage' => $outage, $measure => $degraded] as $key => $limit) {
            $since = $agent->above_since[$key] ?? null;
            if ($since !== null && $limit !== null) {
                return ['minutes' => intdiv(max(0, $now->getTimestamp() - (int) $since), 60), 'limit' => (int) $limit];
            }
        }

        return null;
    }

    /** Above means above: a limit of 90 is not crossed at 90.0. */
    public static function above(?float $value, ?int $limit): bool
    {
        return $value !== null && $limit !== null && $value > $limit;
    }
}
