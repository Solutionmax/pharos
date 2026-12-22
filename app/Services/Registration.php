<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Registering this install with the maker of Pharos: optional, and nothing leaves before an
 * administrator presses Register. The other side mails a link and the registration counts once
 * it was opened, so this install needs no mail server for it. It knows nothing of the daily
 * heartbeat (App\Services\Heartbeat), which stays anonymous.
 */
class Registration
{
    /** The note that offers it on the Overview of an install from before this existed. */
    public const NOTE = 'overview.register';

    /** "secret" in the name keeps the value out of the audit log (Setting::auditFilter). */
    private const SECRET = 'registration.secret';

    /** The last answer of the other side: status, domain, email, since. */
    private const STATE = 'registration.state';

    private const ASKED = 'registration.asked';

    /** An empty PHAROS_REGISTER_URL takes every trace of it out of the admin. */
    public static function available(): bool
    {
        return (string) config('pharos.register_url') !== '';
    }

    /** @return array{status: 'none'|'waiting'|'registered', domain: string, email: string, since: ?Carbon} */
    public function state(): array
    {
        $state = json_decode((string) Setting::get(self::STATE), true);
        $status = is_array($state) ? ($state['status'] ?? null) : null;

        return [
            'status' => in_array($status, ['waiting', 'registered'], true) ? $status : 'none',
            'domain' => (string) ($state['domain'] ?? ''),
            'email' => (string) ($state['email'] ?? ''),
            'since' => preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($state['since'] ?? '')) ? Carbon::parse($state['since']) : null,
        ];
    }

    /** The address to fill in beforehand: where this install says it lives, or where it is open now. */
    public static function suggestedDomain(string $requestHost): string
    {
        foreach ([(string) License::thisHost(), License::normaliseHost($requestHost)] as $host) {
            if (self::isDomain($host) && filter_var($host, FILTER_VALIDATE_IP) === false) {
                return $host;
            }
        }

        return '';
    }

    public static function isDomain(string $host): bool
    {
        return str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /** Registers, changes or sends the link again. Null when it worked, otherwise what to tell the administrator. */
    public function register(string $domain, string $email): ?string
    {
        // Kept before it is sent: when the answer gets lost, the next try is the same registration and not a second one.
        $secret = (string) (Setting::get(self::SECRET) ?: bin2hex(random_bytes(32)));
        Setting::put(self::SECRET, $secret);
        $response = $this->post('', [
            'secret' => $secret, 'domain' => $domain, 'email' => $email, 'version' => (string) config('pharos.version'),
        ], timeout: 10);

        if (! $response?->successful() || ! $this->remember($response)) {
            return match ($response?->status()) {
                422 => 'The address or the email was refused. Check both fields.',
                429 => 'Too many tries. Wait an hour and try again.',
                default => 'The registration could not be sent. Pharos works as before; try again later.',
            };
        }

        // A pause that belongs to the state before this one would keep the opened link out of sight.
        Cache::forget(self::ASKED);

        return null;
    }

    /** False when the other side could not be reached: then nothing was deleted there, and it still shows here. */
    public function remove(): bool
    {
        if (! $this->post('/remove', ['secret' => (string) Setting::get(self::SECRET)], timeout: 10)?->successful()) {
            return false;
        }
        $this->forget();

        return true;
    }

    /**
     * Whether the link was opened by now, or the registration was ended from a mail. Runs while
     * a page loads, so it is asked rarely and never waits long.
     */
    public function refresh(): void
    {
        $status = $this->state()['status'];
        if (! self::available() || $status === 'none' || ! Cache::add(self::ASKED, 1, $status === 'waiting' ? 15 : 86400)) {
            return;
        }

        $response = $this->post('/status', ['secret' => (string) Setting::get(self::SECRET)], timeout: 3);
        match (true) {
            // Its own words: any other 404 is a server that is being updated, and forgetting would leave our row there for good.
            $response?->status() === 404 && $response->json('message') === 'Not registered.' => $this->forget(),
            (bool) $response?->successful() => $this->remember($response),
            // A page waits up to three seconds for this, so not again soon; someone who waits for the link sooner.
            default => Cache::put(self::ASKED, 1, $status === 'waiting' ? 600 : 3600),
        };
    }

    private function remember(Response $response): bool
    {
        $state = $response->json();
        if (! is_array($state) || ! in_array($state['status'] ?? null, ['waiting', 'registered'], true)) {
            return false;
        }
        $known = array_filter(array_intersect_key($state, ['status' => 1, 'domain' => 1, 'email' => 1, 'since' => 1]), is_string(...));
        Setting::put(self::STATE, json_encode($known));

        return true;
    }

    private function forget(): void
    {
        Setting::put(self::STATE, null);
        Setting::put(self::SECRET, null);
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body, int $timeout): ?Response
    {
        try {
            return Http::timeout($timeout)->acceptJson()->asJson()
                ->withUserAgent('Pharos/'.config('pharos.version'))
                ->post(rtrim((string) config('pharos.register_url'), '/').$path, $body);
        } catch (ConnectionException) {
            return null;
        }
    }
}
