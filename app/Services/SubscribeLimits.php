<?php

namespace App\Services;

use Illuminate\Support\Facades\RateLimiter;

/**
 * How many confirmation mails the public sign up form may send. The route is
 * limited per IP already; that does not stop someone with many addresses from
 * flooding one victim with mails from this page's sender, so there is a limit
 * per email address and one for the page as a whole.
 *
 * A webhook sign up makes this server call an address a visitor typed, so it
 * has the same limits under keys of its own, and one per IP on top.
 *
 * The address is never a cache key as typed: the key holds a keyed hash of the
 * lower case address, so the limiter table is no list of who signed up.
 */
class SubscribeLimits
{
    /** At most one confirmation per address in ten minutes ... */
    public const PER_ADDRESS_SHORT = [1, 10 * 60];

    /** ... and three a day. */
    public const PER_ADDRESS_DAY = [3, 24 * 60 * 60];

    /** All addresses together, per page, per hour. */
    public const PER_PAGE_HOUR = [100, 60 * 60];

    /** Webhook sign ups from one IP, per page, per hour. */
    public const WEBHOOK_PER_IP = [3, 60 * 60];

    /**
     * Codes by text cost money, and numbers that pay whoever owns them are a trade
     * of their own: per number, per visitor and per page, on top of the monthly
     * limit and the countries that may sign up (TextSignUp).
     */
    public const TEXT_PER_NUMBER_SHORT = [1, 60];

    public const TEXT_PER_NUMBER_HOUR = [3, 60 * 60];

    public const TEXT_PER_NUMBER_DAY = [5, 24 * 60 * 60];

    public const TEXT_PER_IP = [5, 60 * 60];

    public const TEXT_PER_PAGE_HOUR = [30, 60 * 60];

    public const TEXT_PER_PAGE_DAY = [100, 24 * 60 * 60];

    /**
     * Counts one confirmation (a mail, or a webhook's test call) for the current
     * page. False, with nothing counted, when the address, the page or for a
     * webhook the IP has had its share.
     */
    public static function reserve(string $email, string $channel = 'email', ?string $ip = null): bool
    {
        return self::count(self::limits($email, $channel, $ip));
    }

    /** Gives a reservation back, for a mail that could not be sent after all. */
    public static function release(string $email): void
    {
        self::undo(array_map(fn (array $limit) => $limit[1], self::limits($email)));
    }

    /**
     * Limiter keys with their [max, decay seconds].
     *
     * @return array<string, array{int, int}>
     */
    public static function limits(string $email, string $channel = 'email', ?string $ip = null): array
    {
        $page = app(PageContext::class)->id();
        $address = hash_hmac('sha256', mb_strtolower(trim($email)), (string) config('app.key'));
        $prefix = $channel === 'email' ? 'subscribe-mail' : 'subscribe-'.$channel;
        $limits = [
            "{$prefix}:{$page}:{$address}:short" => self::PER_ADDRESS_SHORT,
            "{$prefix}:{$page}:{$address}:day" => self::PER_ADDRESS_DAY,
            "{$prefix}:{$page}" => self::PER_PAGE_HOUR,
        ];

        if ($channel === 'webhook' && $ip !== null) {
            $limits["{$prefix}:{$page}:ip:".hash_hmac('sha256', $ip, (string) config('app.key'))] = self::WEBHOOK_PER_IP;
        }

        return $limits;
    }

    /**
     * Counts one code for a number, given by its key (PhoneNumber::key), and the visitor who asked.
     * Same as reserve(): false, with nothing counted, when one of them has had its share.
     */
    public static function reserveText(string $phoneKey, string $ip): bool
    {
        $page = app(PageContext::class)->id();
        $visitor = hash_hmac('sha256', self::network($ip), (string) config('app.key'));

        return self::count([
            "subscribe-text:{$page}:{$phoneKey}:short" => self::TEXT_PER_NUMBER_SHORT,
            "subscribe-text:{$page}:{$phoneKey}:hour" => self::TEXT_PER_NUMBER_HOUR,
            "subscribe-text:{$page}:{$phoneKey}:day" => self::TEXT_PER_NUMBER_DAY,
            "subscribe-text:{$page}:ip:{$visitor}" => self::TEXT_PER_IP,
            "subscribe-text:{$page}:hour" => self::TEXT_PER_PAGE_HOUR,
            "subscribe-text:{$page}:day" => self::TEXT_PER_PAGE_DAY,
        ]);
    }

    /** An IPv6 visitor owns a whole /64, so the addresses in it count as one. */
    private static function network(string $ip): string
    {
        $packed = str_contains($ip, ':') ? @inet_pton($ip) : false;

        return $packed === false ? $ip : bin2hex(substr($packed, 0, 8));
    }

    /** @param  array<string, array{int, int}>  $limits */
    private static function count(array $limits): bool
    {
        $counted = [];

        foreach ($limits as $key => [$max, $decay]) {
            $counted[$key] = $decay;

            if (RateLimiter::hit($key, $decay) > $max) {
                self::undo($counted);

                return false;
            }
        }

        return true;
    }

    /** @param  array<string, int>  $keys  key => decay seconds */
    protected static function undo(array $keys): void
    {
        foreach ($keys as $key => $decay) {
            if (RateLimiter::attempts($key) > 0) {
                RateLimiter::decrement($key, $decay);
            }
        }
    }
}
