<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\PhoneNumber;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Text messages of a page: whether they are on, for whom, and the page's own
 * Twilio account. Beside Subscriptions rather than in it: a text goes out at
 * two moments only, costs money, and has people an administrator adds.
 *
 * Part of the Supported plan, the way a private page is: switching it on takes
 * an active key, and what is on when a key ends stays on until switched off.
 */
class TextChannel
{
    public const KEY = 'subscribers.text';

    public const MODE = 'subscribers.text_mode';

    public const SID = 'subscribers.text_sid';

    /** Encrypted. "token" in the name keeps the value out of the audit log (StatusPageSetting). */
    public const TOKEN = 'subscribers.text_token';

    public const FROM = 'subscribers.text_from';

    public const LIMIT = 'subscribers.text_limit';

    public const COUNTRIES = 'subscribers.text_countries';

    public const DEFAULT_LIMIT = 500;

    public static function available(): bool
    {
        return app(License::class)->has(License::FEATURE_MULTI_PAGES);
    }

    public static function on(): bool
    {
        return Setting::get(self::KEY) === '1';
    }

    /** People who sign up get texts too, not only the ones an administrator added. */
    public static function everyone(): bool
    {
        return Setting::get(self::MODE) === 'all';
    }

    /** Whether a visitor may leave a number now. Every public address of texts asks this first. */
    public static function open(): bool
    {
        return self::on() && self::everyone() && app(Branding::class)->module('page.show_subscribe');
    }

    public static function sid(): string
    {
        return (string) Setting::get(self::SID, '');
    }

    /** Empty when there is none, or when APP_KEY changed since it was stored. */
    public static function token(): string
    {
        $stored = (string) Setting::get(self::TOKEN, '');
        try {
            return $stored === '' ? '' : Crypt::decryptString($stored);
        } catch (DecryptException) {
            return '';
        }
    }

    public static function from(): string
    {
        return (string) Setting::get(self::FROM, '');
    }

    /** Texts per calendar month, codes and welcome texts included. */
    public static function limit(): int
    {
        return (int) Setting::get(self::LIMIT, (string) self::DEFAULT_LIMIT);
    }

    /**
     * The calling codes a visitor's number may have; the sender's own when nothing was filled in.
     *
     * @return list<string>
     */
    public static function countries(): array
    {
        $codes = self::parseCountries((string) Setting::get(self::COUNTRIES, '')) ?? [];
        $own = PhoneNumber::callingCode(self::from());

        return $codes === [] && $own !== '' ? [$own] : $codes;
    }

    /** @return list<string>|null null when one of them is no calling code */
    public static function parseCountries(string $typed): ?array
    {
        $codes = [];
        foreach (preg_split('/[\s,;]+/', $typed, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            // "+3" is no calling code; taken as one it would open a dozen countries.
            if (preg_match('/^\+?(?:00)?([1-9]\d{0,3})$/', $part, $match) !== 1 || PhoneNumber::callingCode('+'.$match[1]) === '') {
                return null;
            }
            $codes[] = '+'.$match[1];
        }

        return array_values(array_unique($codes));
    }

    /**
     * Stores the settings and switches texts on. An empty token keeps the one there is.
     *
     * @param  array{mode: string, sid: string, token: string, from: string, limit: int, countries: string}  $settings
     */
    public static function save(array $settings): void
    {
        if (self::limit() !== $settings['limit']) {
            app(TextBudget::class)->reopen();
        }

        Setting::put(self::MODE, $settings['mode']);
        Setting::put(self::SID, $settings['sid']);
        Setting::put(self::FROM, $settings['from']);
        Setting::put(self::LIMIT, (string) $settings['limit']);
        Setting::put(self::COUNTRIES, implode(', ', self::parseCountries($settings['countries']) ?? []));
        if ($settings['token'] !== '') {
            Setting::put(self::TOKEN, Crypt::encryptString($settings['token']));
        }

        self::switch(true);
    }

    /** A pause: the account and the people stay, and what was waiting is not sent later. */
    public static function switchOff(): void
    {
        self::switch(false);
        app(TextNotifier::class)->dropWaiting();
    }

    private static function switch(bool $on): void
    {
        if (self::on() === $on) {
            return;
        }
        Setting::put(self::KEY, $on ? '1' : '0');
        Audit::record('subscribers.text_'.($on ? 'enabled' : 'disabled'));
    }
}
