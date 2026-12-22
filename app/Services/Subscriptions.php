<?php

namespace App\Services;

use App\Models\Setting;

/**
 * The switches for the ways a page sends news, one per channel. Off means: no
 * tab for it on the status page, no sign ups, nothing new queued. Unsubscribing
 * keeps working and the subscribers stay: switching off is a pause, not a purge.
 * Email is the switch that was there before channels existed, on by default;
 * webhook starts off.
 */
class Subscriptions
{
    public const KEY = 'subscribers.enabled';

    public const WEBHOOK_KEY = 'subscribers.webhook';

    /** Each channel, with the setting that switches it and its default. */
    public const CHANNELS = [
        'email' => [self::KEY, '1'],
        'webhook' => [self::WEBHOOK_KEY, '0'],
    ];

    /** The email switch, as it always was. */
    public static function enabled(): bool
    {
        return self::on('email');
    }

    public static function on(string $channel): bool
    {
        [$key, $default] = self::CHANNELS[$channel];

        return Setting::get($key, $default) === '1';
    }

    public static function anyOn(): bool
    {
        return self::channelsOn() !== [];
    }

    /** @return list<string> */
    public static function channelsOn(): array
    {
        return array_values(array_filter(array_keys(self::CHANNELS), fn (string $channel) => self::on($channel)));
    }

    /**
     * What the public form offers: the channels that are on and can deliver now.
     * Email also needs a mail transport, as a form that ends in a 500 helps nobody.
     * Texts have settings of their own (TextChannel) and are here only when visitors may sign up.
     *
     * @return list<string>
     */
    public static function offered(): array
    {
        $offered = array_filter(self::channelsOn(), fn (string $channel) => $channel !== 'email' || app(MailConfig::class)->configured());

        return array_values(array_intersect(['email', 'text', 'webhook'], [...$offered, ...(TextChannel::open() ? ['text'] : [])]));
    }

    public static function set(bool $enabled, string $channel = 'email'): void
    {
        Setting::put(self::CHANNELS[$channel][0], $enabled ? '1' : '0');
        $state = $enabled ? 'enabled' : 'disabled';
        Audit::record($channel === 'email' ? 'subscribers.'.$state : "subscribers.{$channel}_{$state}");
    }
}
