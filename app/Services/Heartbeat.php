<?php

namespace App\Services;

use App\Models\Component;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * One signal a day so the makers know how many installs run which version. Besides the
 * version it carries three words that thousands of installs share: how it was installed,
 * its age and its size, each in a broad band. No domain, no ID, nothing that tells two
 * installs apart; the portal counts every field on its own. Follows the update check:
 * switched off there, or without an update address, nothing is sent.
 */
final class Heartbeat
{
    /** The install types the portal knows; PHAROS_INSTALL_TYPE may name one of them. */
    public const TYPES = ['docker', 'zip', 'installer', 'dokploy'];

    public function __construct(private Updater $updater) {}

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
            $sent = Http::timeout(5)->withUserAgent('Pharos')->post($url, $this->payload())->successful();
        } catch (\Throwable) {
            $sent = false;
        }
        if (! $sent) {
            Cache::forget($key); // not counted: the next hour tries again
        }

        return $sent;
    }

    /**
     * What the signal carries: the version, the type, the age (left out before the first
     * account exists) and the size.
     *
     * @return array<string, string>
     */
    public function payload(): array
    {
        return array_filter([
            'version' => (string) config('pharos.version'),
            'type' => $this->type(),
            'age' => $this->age(),
            'size' => $this->size(),
        ], fn (?string $value): bool => $value !== null);
    }

    /** Named by the installer or the Dokploy template, else Docker when its entrypoint manages the files, else a zip. */
    private function type(): string
    {
        $named = config('pharos.update.install_type');
        if (in_array($named, self::TYPES, true)) {
            return $named;
        }

        return $this->updater->managed() ? 'docker' : 'zip';
    }

    /** Time since the first account was made: under a week, a month (28 days), three months (91 days), or more. */
    private function age(): ?string
    {
        $first = User::query()->min('created_at');
        if ($first === null) {
            return null;
        }
        $days = CarbonImmutable::parse($first, 'UTC')->diffInDays(now(), true);

        return match (true) {
            $days < 7 => '0-1w',
            $days < 28 => '1-4w',
            $days < 91 => '1-3m',
            default => '3m+',
        };
    }

    /** The number of components: up to 5, up to 20, or more. */
    private function size(): string
    {
        $components = Component::query()->count();

        return $components <= 5 ? '0-5' : ($components <= 20 ? '6-20' : '21+');
    }
}
