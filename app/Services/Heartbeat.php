<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * One signal a day with only the version number, so the makers know how many installs
 * run which version. No domain, no ID, nothing that tells two installs apart. Follows the
 * update check: switched off there, or without an update address, nothing is sent.
 */
final class Heartbeat
{
    public function send(): bool
    {
        $url = (string) config('pharos.update.heartbeat_url');
        if ($url === '' || ! config('pharos.update.manifest_url') || ! InstallSettings::updateCheckEnabled()) {
            return false;
        }
        // The scheduler asks every hour, so an install that was down at midnight still counts;
        // the first ask of the day sends. ponytail: a cleared cache can send a second one that day.
        $key = 'heartbeat.sent.'.now()->toDateString();
        if (! Cache::add($key, true, now()->addHours(26))) {
            return false;
        }

        try {
            $sent = Http::timeout(5)->withUserAgent('Pharos')->post($url, ['version' => (string) config('pharos.version')])->successful();
        } catch (\Throwable) {
            $sent = false;
        }
        if (! $sent) {
            Cache::forget($key); // not counted: the next hour tries again
        }

        return $sent;
    }
}
