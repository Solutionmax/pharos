<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Offline licence check. A key is a signed payload, so a customer on shared
 * hosting never has to reach our server and an outage here cannot break their
 * status page. The private key stays with us; that is the whole moat.
 */
class License
{
    public const FEATURE_BRAND_PACK = 'brand_pack';

    public const FEATURE_MULTI_PAGES = 'multi_pages';

    /**
     * Features a customer keeps after a yearly key runs out. Supported carries the
     * Brand pack; when the year is over they lose support, not the logo they paid for.
     */
    public const PERPETUAL = [self::FEATURE_BRAND_PACK];

    /** One Pages pack: three status pages on top of the plan, bought once, kept for good. */
    public const PAGES_PER_PACK = 3;

    /** A hundred packs. A signed number above this is a mistake, not a customer. */
    public const MAX_EXTRA_PAGES = 300;

    public function key(): ?string
    {
        return Setting::get('license.key');
    }

    /** @return array{product?:string,features?:array<int,string>,limits?:array{status_pages?:int,extra_pages?:int},issued_to?:string,issued_at?:string,expires_at?:string,issued_for?:string}|null */
    public function payload(): ?array
    {
        $key = $this->key();

        if (! $key) {
            return null;
        }

        // The signature decides whether the key is ours; the date only decides
        // which of its features still count (see has()).
        return Cache::remember('license.payload', 300, fn () => $this->verify($key, ignoreExpiry: true));
    }

    /** The key is genuine but its term is over. */
    public function expired(): bool
    {
        $payload = $this->payload();

        return $payload !== null && $this->hasExpired($payload);
    }

    public function has(string $feature): bool
    {
        $features = $this->payload()['features'] ?? [];

        if ($this->expired() && ! in_array($feature, self::PERPETUAL, true)) {
            return false;
        }

        return in_array($feature, $features, true);
    }

    public function issuedTo(): ?string
    {
        return $this->payload()['issued_to'] ?? null;
    }

    /**
     * A key is "<base64url payload>.<base64url signature>". Returns null on any
     * problem — a malformed key must read as "not licensed", never as an error
     * that takes the page down.
     */
    public function verify(string $key, bool $ignoreExpiry = false): ?array
    {
        $publicKey = config('pharos.license_public_key');

        if (! $publicKey || ! str_contains($key, '.')) {
            return null;
        }

        [$payloadPart, $signaturePart] = explode('.', trim($key), 2);

        $payload = $this->b64decode($payloadPart);
        $signature = $this->b64decode($signaturePart);

        if ($payload === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        try {
            $verified = sodium_crypto_sign_verify_detached($signature, $payload, sodium_hex2bin($publicKey));
        } catch (\SodiumException) {
            return null;
        }

        if (! $verified) {
            return null;
        }

        $data = json_decode($payload, true);

        if (! is_array($data) || ($data['product'] ?? null) !== 'pharos') {
            return null;
        }

        if (! $this->hasValidLimits($data)) {
            return null;
        }

        // A key sold for one status page must not unlock another. Keys without the
        // claim (everything issued before it existed) keep working anywhere.
        if (! $this->boundToThisHost($data)) {
            return null;
        }

        // A key signed before terms existed carries no expiry and keeps working;
        // one that names a date stops being a licence the day after it. Support
        // may still want to read such a key, which is what the flag is for.
        if (! $ignoreExpiry && $this->hasExpired($data)) {
            return null;
        }

        return $data;
    }

    /** The active-page ceiling: the plan plus the Pages packs, or null when the plan is unlimited. */
    public function statusPageLimit(): ?int
    {
        $base = $this->basePageLimit();

        return $base === null ? null : $base + $this->extraPages();
    }

    /** What the plan allows without the packs: one page, the signed ceiling, or null for unlimited. */
    public function basePageLimit(): ?int
    {
        if (! $this->has(self::FEATURE_MULTI_PAGES)) {
            return 1;
        }

        return $this->payload()['limits']['status_pages'] ?? null;
    }

    /** Pages bought as Pages packs. Like the Brand pack they still count once a yearly term is over. */
    public function extraPages(): int
    {
        return $this->payload()['limits']['extra_pages'] ?? 0;
    }

    /** The domain a key was sold for, or null for one that works anywhere. */
    public function boundTo(array $payload): ?string
    {
        $host = $payload['issued_for'] ?? null;

        return is_string($host) && $host !== '' ? self::normaliseHost($host) : null;
    }

    /** @param array<string, mixed> $payload */
    public function boundToThisHost(array $payload): bool
    {
        $bound = $this->boundTo($payload);

        return $bound === null || $bound === self::thisHost();
    }

    /** The host this installation answers on, from APP_URL. */
    public static function thisHost(): ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $host ? self::normaliseHost($host) : null;
    }

    /** Case and a leading "www." are not what a customer means by "my domain". */
    public static function normaliseHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('~^[a-z]+://~', '', $host);   // pasted with a scheme
        $host = explode('/', $host)[0];                    // pasted with a path
        $host = explode(':', $host)[0];                    // pasted with a port

        return preg_replace('/^www\./', '', $host);
    }

    /**
     * Why a pasted key is refused, in the customer's words — or null when it is
     * fine. Verification itself stays a plain yes/no; this is for the form.
     */
    public function whyNot(string $key): ?string
    {
        $data = $this->verify($key, ignoreExpiry: true);

        if ($data === null) {
            // Either forged/mangled, or bound elsewhere: tell the two apart.
            $raw = $this->decodeWithoutHostCheck($key);

            if ($raw !== null && ! $this->boundToThisHost($raw)) {
                return 'This key was issued for '.$this->boundTo($raw).', and this status page runs on '
                    .(self::thisHost() ?? 'an unknown host').'. Keys are tied to the domain given at checkout.';
            }

            return 'That key is not valid for this product.';
        }

        if ($this->hasExpired($data) && ! $this->keepsAfterTerm($data)) {
            return 'That key ran out on '.$data['expires_at'].'. Renew to get a new one.';
        }

        return null;
    }

    /** The signed payload with the host check skipped, for a precise error message. */
    protected function decodeWithoutHostCheck(string $key): ?array
    {
        $publicKey = config('pharos.license_public_key');

        if (! $publicKey || ! str_contains($key, '.')) {
            return null;
        }

        [$payloadPart, $signaturePart] = explode('.', trim($key), 2);
        $payload = $this->b64decode($payloadPart);
        $signature = $this->b64decode($signaturePart);

        if ($payload === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        try {
            if (! sodium_crypto_sign_verify_detached($signature, $payload, sodium_hex2bin($publicKey))) {
                return null;
            }
        } catch (\SodiumException) {
            return null;
        }

        $data = json_decode($payload, true);

        return is_array($data) && ($data['product'] ?? null) === 'pharos' ? $data : null;
    }

    /** @param array<string, mixed> $payload */
    public function hasExpired(array $payload): bool
    {
        return isset($payload['expires_at']) && $this->hasPassed((string) $payload['expires_at']);
    }

    /** The day the licence runs out, or null when it never does. */
    public function expiresAt(): ?Carbon
    {
        $date = $this->payload()['expires_at'] ?? null;

        return $date ? Carbon::parse((string) $date)->endOfDay() : null;
    }

    /** Whole days left, or null when there is no term to count down. */
    public function daysLeft(): ?int
    {
        $expires = $this->expiresAt();

        return $expires ? (int) now()->startOfDay()->diffInDays($expires->startOfDay()) : null;
    }

    /** Close enough that somebody should be told before it stops working. */
    public function expiringSoon(int $withinDays = 30): bool
    {
        $days = $this->daysLeft();

        return $days !== null && $days >= 0 && $days <= $withinDays;
    }

    protected function hasPassed(string $date): bool
    {
        try {
            return Carbon::parse($date)->endOfDay()->isPast();
        } catch (\Throwable) {
            // An unreadable date is not a licence we can vouch for.
            return true;
        }
    }

    /** @param array<string, mixed> $payload */
    protected function hasValidLimits(array $payload): bool
    {
        if (! array_key_exists('limits', $payload)) {
            return true;
        }

        if (! is_array($payload['limits'])) {
            return false;
        }

        $limits = $payload['limits'];
        if (array_key_exists('status_pages', $limits) && ! (is_int($limits['status_pages']) && $limits['status_pages'] >= 1)) {
            return false;
        }

        // Pages packs come in threes; anything else was not sold, so the key is not ours to honour.
        return ! array_key_exists('extra_pages', $limits) || (is_int($limits['extra_pages'])
            && $limits['extra_pages'] >= self::PAGES_PER_PACK && $limits['extra_pages'] <= self::MAX_EXTRA_PAGES
            && $limits['extra_pages'] % self::PAGES_PER_PACK === 0);
    }

    /**
     * Something in the key outlives its term: the Brand pack or Pages packs.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function keepsAfterTerm(array $payload): bool
    {
        return array_intersect($payload['features'] ?? [], self::PERPETUAL) !== []
            || ($payload['limits']['extra_pages'] ?? 0) > 0;
    }

    public function store(string $key): bool
    {
        $payload = $this->verify($key, ignoreExpiry: true);

        // A lapsed key is still worth pasting when it carries something perpetual.
        if ($payload === null || ($this->hasExpired($payload) && ! $this->keepsAfterTerm($payload))) {
            return false;
        }

        Setting::put('license.key', trim($key));
        Cache::forget('license.payload');

        return true;
    }

    public function forget(): void
    {
        Setting::put('license.key', null);
        Cache::forget('license.payload');
    }

    protected function b64decode(string $value): string|false
    {
        return base64_decode(strtr($value, '-_', '+/'), true);
    }
}
