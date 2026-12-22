<?php

namespace App\Services;

use App\Models\Check;
use App\Models\ProbeLocation;
use App\Models\ProbeSample;

class ProbeQuorum
{
    public function combine(Check $check, ProbeResult $local): ProbeResult
    {
        // One that cannot run this check has no vote, or the others would wait for it for ever.
        $locations = $check->locations()->where('enabled', true)->get()->filter(fn (ProbeLocation $location) => $location->obstacle($check) === null);
        if ($locations->isEmpty()) {
            return $local;
        }
        // Neither has this server when it could not measure anything itself.
        $voters = $locations->count() + ($local->inconclusive ? 0 : 1);
        $up = $local->ok ? 1 : 0;
        $down = $local->ok || $local->inconclusive ? 0 : 1;
        $stale = 0;
        foreach ($locations as $location) {
            if (! $location->canProbe()) {
                $stale++;

                continue;
            }
            $sample = ProbeSample::where('check_id', $check->id)->where('probe_location_id', $location->id)->latest('checked_at')->latest('id')->first();
            if (! $sample || $sample->checked_at < now()->subSeconds(max(120, $check->interval_seconds * 2))) {
                $stale++;

                continue;
            } $sample->ok ? $up++ : $down++;
        }
        $needed = intdiv($voters, 2) + 1;
        $summary = "$up healthy, $down failed, $stale missing or stale; $needed required";
        $check->update(['quorum_summary' => $summary]);
        if ($up >= $needed) {
            return new ProbeResult(true, $local->latencyMs, 'Location quorum healthy', $local->tlsExpiresAt, $local->degraded);
        }
        if ($down >= $needed) {
            return new ProbeResult(false, $local->latencyMs, 'Location quorum failed', $local->tlsExpiresAt);
        }

        return new ProbeResult(false, null, 'Waiting for location quorum', null, false, true);
    }
}
