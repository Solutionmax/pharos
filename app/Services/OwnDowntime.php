<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * A job, a server or a container is judged by its silence. While this server was off nobody
 * could call in, so that silence is our own: after coming back everyone gets the time to
 * report that they always have, and only then does silence count again.
 */
final class OwnDowntime
{
    /** Runs come every minute; a gap up to this long is a slow run or a quick restart. */
    private const NORMAL_SECONDS = 180;

    /**
     * Before the checks of a run. Some hosts run cron every five or fifteen minutes: a gap
     * that is as long as the one before is the rhythm, not an outage. Without that, every
     * run there would excuse the silence and no alarm would ever go off.
     */
    public function runStarts(): void
    {
        $last = Setting::get('checks.last_run_at');
        if (blank($last)) {
            return;
        }
        $gap = (int) Carbon::parse($last)->diffInSeconds(now(), true);
        $usual = (int) Setting::get('checks.last_gap', 60);
        if ($gap > self::NORMAL_SECONDS && $gap > 2 * $usual) {
            Setting::put('checks.resumed_at', now()->toIso8601String());
        }
        Setting::put('checks.last_gap', (string) $gap);
    }

    /** Whether we came back so recently that a silence this long says nothing yet. */
    public function excuses(int $seconds): bool
    {
        $resumed = Setting::get('checks.resumed_at');

        return filled($resumed) && Carbon::parse($resumed)->addSeconds($seconds)->isFuture();
    }
}
