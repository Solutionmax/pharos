<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * A dead scheduler or server cannot report itself. So after every check run Pharos
 * asks one outside address for a page, and whatever listens there raises the alarm
 * when that stops. Any heartbeat service will do: it is one bare GET, without a
 * version, a domain or an ID in it.
 *
 * Whoever knows the address can check in for this install, so it is kept as a
 * secret: encrypted, redacted in the audit log by its key, and never logged.
 */
final class OutsideWatch
{
    /** Holds "secret" on purpose: Setting::auditFilter() withholds the value of such a key. */
    public const KEY = 'watch.secret_address';

    public const TIMEOUT_SECONDS = 5;

    /** The run is meant to come every minute; older than this and it is no longer good news. */
    public const RECENT_MINUTES = 5;

    /**
     * How the last check in went. In the cache and not in a setting: it changes every
     * minute, is no setting anyone made, and losing it costs one minute of status.
     */
    private const LAST = 'outside-watch.last';

    /** What our watch saw of the page, held for a minute. */
    private const SEEN = 'outside-watch.seen';

    private const SEEN_SECONDS = 60;

    /** The screen waits for this, so not long. */
    private const SEEN_TIMEOUT = 3;

    /** A heartbeat service answers with a word. More than this is dropped, so it cannot fill the memory of the run. */
    private const MAX_BODY = 65536;

    public function __construct(private SafeHttp $safe) {}

    /** The address, or null when none is set or it cannot be read (APP_KEY changed). */
    public function address(): ?string
    {
        if (! $this->isSet()) {
            return null;
        }

        try {
            return Crypt::decryptString((string) Setting::get(self::KEY));
        } catch (DecryptException) {
            return null;
        }
    }

    public function isSet(): bool
    {
        return filled(Setting::get(self::KEY));
    }

    /** Whether the address is one of our own Outside watch, and not of another heartbeat service. */
    public function isOurs(): bool
    {
        $host = strtolower((string) parse_url((string) $this->address(), PHP_URL_HOST));
        $home = strtolower((string) parse_url((string) config('pharos.watch_url'), PHP_URL_HOST));

        return $home !== '' && ($host === $home || str_ends_with($host, '.'.$home));
    }

    public function save(?string $address): void
    {
        $address = (string) $address;
        // The same address encrypts to something else every time: saving it again is no change.
        if ($address === (string) $this->address() && ($address !== '' || ! $this->isSet())) {
            return;
        }

        Setting::put(self::KEY, $address === '' ? '' : Crypt::encryptString($address));
        Cache::forget(self::LAST);
        Cache::forget(self::SEEN);
    }

    /** Whether the address is one Pharos would send to: public, whatever the internal hosts list says. */
    public function mayReach(string $address): bool
    {
        try {
            $this->safe->toPublic($address);

            return true;
        } catch (\Throwable) {
            return false; // not public, or not a name at all: the lookup of an endless one warns, and Laravel throws that
        }
    }

    /** One check in. Never throws: a receiver that is down, slow or odd is not a problem of the run. */
    public function checkIn(): bool
    {
        try {
            if (! $this->isSet()) {
                return false;
            }
            $address = $this->address();
            $last = $address === null ? $this->outcome('unreadable') : $this->send($address);
            Cache::forever(self::LAST, $last);

            return $last['ok'];
        } catch (\Throwable) {
            return false; // the cache or the database is gone; the run itself says so
        }
    }

    /**
     * What the screen shows.
     *
     * @return array{state: 'off'|'waiting'|'ok'|'stale'|'failed', at: Carbon|null, code: int|null, ms: int|null, reason: string|null}
     */
    public function status(): array
    {
        $last = $this->isSet() ? Cache::get(self::LAST) : null;
        if (! is_array($last)) {
            return ['state' => $this->isSet() ? 'waiting' : 'off', 'at' => null, 'code' => null, 'ms' => null, 'reason' => null];
        }
        $at = Carbon::createFromTimestamp($last['at'], Clock::timezone());

        return [
            'state' => match (true) {
                ! $last['ok'] => 'failed',
                // A check in by hand reaches the receiver too, so the run itself has to be recent.
                ! $this->recent($at) || ! $this->recent(Setting::get('checks.last_run_at')) => 'stale',
                default => 'ok',
            },
            'at' => $at, 'code' => $last['code'], 'ms' => $last['ms'], 'reason' => $last['reason'],
        ];
    }

    /**
     * How fast the page answered our watch in the last day. Null when the address is of another
     * service, or our watch has ended or does not answer: also that is held for a minute, so it
     * costs the screen one wait. Asking is no check in, that stays the work of the scheduler.
     *
     * @return array{page: string, location: string, points: list<array{int, float, int, int, int}>}|null
     */
    public function seen(): ?array
    {
        $address = (string) $this->address();
        if (! $this->isOurs() || ! preg_match('#^https://[^/?\#@]+/in/[A-Za-z0-9]{24,64}$#D', $address)) {
            return null;
        }

        return Cache::remember(self::SEEN, self::SEEN_SECONDS, fn () => ['seen' => $this->ask($address.'/page')])['seen'];
    }

    /** @return array{page: string, location: string, points: list<array{int, float, int, int, int}>}|null */
    private function ask(string $address): ?array
    {
        try {
            $response = $this->safe->toPublic($address)
                ->withOptions(TransferLimits::options(self::MAX_BODY, self::SEEN_TIMEOUT))
                ->withUserAgent('Pharos')->acceptJson()->get($address);
            $seen = $response->successful() ? $response->json() : null;
        } catch (\Throwable) {
            return null; // the message of the exception holds the address
        }
        if (! is_array($seen) || ! is_string($seen['page'] ?? null) || ! is_string($seen['location'] ?? null) || ! is_array($seen['points'] ?? null)) {
            return null;
        }
        $points = array_filter($seen['points'], fn (mixed $point) => is_array($point) && array_is_list($point) && count($point) === 5 && array_filter($point, fn (mixed $n) => is_int($n) || is_float($n)) === $point);

        return [
            'page' => mb_substr($seen['page'], 0, 253), 'location' => mb_substr($seen['location'], 0, 100),
            'points' => array_values(array_map(fn (array $p) => [(int) $p[0], (float) $p[1], (int) $p[2], (int) $p[3], (int) $p[4]], $points)),
        ];
    }

    public static function label(string $state): string
    {
        return match ($state) {
            'ok' => __('Checking in'),
            'failed' => __('Check in failed'),
            'stale' => __('No recent run'),
            'waiting' => __('Waiting for the next run'),
            default => __('Off'),
        };
    }

    /**
     * The dot on the menu entry: something is wrong with the check ins.
     *
     * @return array{level: string, label: string}|null
     */
    public function dot(): ?array
    {
        $state = $this->status()['state'];
        $level = ['failed' => 'required', 'stale' => 'recommended'][$state] ?? null;

        return $level === null ? null : ['level' => $level, 'label' => self::label($state)];
    }

    private function recent(Carbon|string|null $moment): bool
    {
        return filled($moment) && Carbon::parse($moment)->gte(now()->subMinutes(self::RECENT_MINUTES));
    }

    /** @return array{at: int, ok: bool, code: int|null, ms: int|null, reason: string|null} */
    private function send(string $address): array
    {
        try {
            // Vetted at every check in, not only when it was saved: a name can move to a private address.
            $request = $this->safe->toPublic($address);
        } catch (\Throwable) {
            return $this->outcome('refused');
        }

        $start = microtime(true);
        try {
            $response = $request
                ->withOptions(TransferLimits::options(self::MAX_BODY, self::TIMEOUT_SECONDS))
                ->withUserAgent('Pharos')
                ->get($address);
        } catch (\Throwable) {
            return $this->outcome('no_answer'); // the message of the exception holds the address
        }

        return $this->outcome(null, $response->successful(), $response->status(), (int) round((microtime(true) - $start) * 1000));
    }

    /** @return array{at: int, ok: bool, code: int|null, ms: int|null, reason: string|null} */
    private function outcome(?string $reason, bool $ok = false, ?int $code = null, ?int $ms = null): array
    {
        return ['at' => now()->getTimestamp(), 'ok' => $ok, 'code' => $code, 'ms' => $ms, 'reason' => $reason];
    }
}
