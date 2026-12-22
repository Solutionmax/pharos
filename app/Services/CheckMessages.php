<?php

namespace App\Services;

use App\Models\Check;

/**
 * What a check writes on the incident it opens and closes. Visitors read it on
 * the status page, so it names the service and says what went wrong in plain
 * words rather than in the probe's. Written in the page's language at that
 * moment, like the incident title; an incident keeps the text it was given.
 */
class CheckMessages
{
    /** The probe's reason (see Probe and ProbeQuorum) → what a visitor reads. */
    public static function opened(Check $check, ProbeResult $result): string
    {
        $reason = (string) $result->message;
        $replace = ['service' => $check->component->name, 'seconds' => $check->timeout_seconds];

        // A 2xx that is not on the list of the check: an answer, only not the one that was asked for.
        if (preg_match('/^HTTP 2\d\d(?:,|$)/', $reason) === 1) {
            return self::say(':service answered, but without the content we expect. We are looking into it.', $replace);
        }
        // "HTTP 404" or, after redirects, "HTTP 404, redirected to …".
        if (preg_match('/^HTTP (\d{3})(?:,|$)/', $reason, $match) === 1) {
            return self::say(':service answered with an error (HTTP :code). We are looking into it.', $replace + ['code' => $match[1]]);
        }

        $unreachable = fn (string $why) => self::say(':service could not be reached (:reason). We are looking into it.', $replace + ['reason' => self::say($why)]);

        return match (true) {
            stripos($reason, 'timed out') !== false => self::say(':service did not answer within :seconds seconds. We are looking into it.', $replace),
            in_array($reason, ['Name does not resolve', 'DNS lookup failed', 'Target cannot be resolved or is invalid'], true) => $unreachable('its address could not be found'),
            str_starts_with($reason, 'TLS certificate details') || $reason === 'TLS certificate problem' => $unreachable('a problem with its security certificate'),
            // Before "refused": a redirect the check would not follow is not a refused connection.
            str_starts_with($reason, 'Redirect ') || $reason === 'Too many redirects' => self::say(':service could not be checked. We are looking into it.', $replace),
            stripos($reason, 'refused') !== false => $unreachable('the connection was refused'),
            $reason === 'No response' => self::say(':service did not respond. We are looking into it.', $replace),
            str_starts_with($reason, 'Expected text is missing') => self::say(':service answered, but without the content we expect. We are looking into it.', $replace),
            $reason === 'Response exceeds 1 MiB' => self::say(':service answered with far more data than expected. We are looking into it.', $replace),
            $reason === 'Expected DNS record is missing' => self::say('The DNS record of :service is not what it should be. We are looking into it.', $replace),
            $reason === 'Never reported in' || str_starts_with($reason, 'No heartbeat since') => self::say(':service did not check in on time. We are looking into it.', $replace),
            $reason === 'No report from the agent' => self::say(':service has stopped reporting. We are looking into it.', $replace),
            $reason === 'No report from the server' => self::say(':service could not be checked: its server has stopped reporting. We are looking into it.', $replace),
            $reason === 'Docker did not answer' => self::say(':service could not be checked: Docker on its server does not answer. We are looking into it.', $replace),
            $reason === 'Container stopped' => self::say(':service is not running. We are looking into it.', $replace),
            $reason === 'Container is gone' => self::say(':service is no longer on its server. We are looking into it.', $replace),
            $reason === 'Location quorum failed' => self::say(':service could not be reached from most of our check locations. We are looking into it.', $replace),
            // An HTTP error while the certificate is close to expiry carries the expiry, not the code.
            str_starts_with($reason, 'TLS certificate expires') => self::say(':service answered with an error. We are looking into it.', $replace),
            str_starts_with($reason, 'Target ') => self::say(':service could not be checked. We are looking into it.', $replace),
            default => self::say(':service could not be reached. We are looking into it.', $replace),
        };
    }

    /** The title of the incident a check opens: the cause, as the first update tells it. */
    public static function title(Check $check, ProbeResult $result): string
    {
        $reason = (string) $result->message;
        $replace = ['component' => $check->component->name];

        return match (true) {
            preg_match('/^HTTP [^2]\d\d(?:,|$)/', $reason) === 1 => self::say(':component returns errors', $replace),
            str_starts_with($reason, 'Expected text is missing') || str_starts_with($reason, 'HTTP 2') => self::say(':component shows unexpected content', $replace),
            $reason === 'Expected DNS record is missing' => self::say(':component DNS record is wrong', $replace),
            $reason === 'Never reported in' || str_starts_with($reason, 'No heartbeat since') => self::say(':component missed its check in', $replace),
            in_array($reason, ['No report from the agent', 'No report from the server', 'Docker did not answer'], true) => self::say(':component stopped reporting', $replace),
            in_array($reason, ['Container stopped', 'Container is gone'], true) => self::say(':component is not running', $replace),
            default => self::say(':component unreachable', $replace),
        };
    }

    public static function resolved(Check $check, int $streak): string
    {
        $replace = ['service' => $check->component->name, 'n' => $streak];

        return $streak > 1
            ? self::say(':service is working again and has stayed up for :n checks in a row.', $replace)
            : self::say(':service is working again.', $replace);
    }

    /** The answers kept coming, only later than the limit allows. */
    public static function slow(Check $check, int $ms, int $checks): string
    {
        return self::say(':service answers slowly: :ms ms on the last :n checks, where :limit ms is the limit.', ['service' => $check->component->name, 'ms' => $ms, 'n' => $checks, 'limit' => $check->slow_ms]);
    }

    public static function fastAgain(Check $check, int $streak): string
    {
        return self::say(':service answers within :limit ms again and has stayed fast for :n checks in a row.', ['service' => $check->component->name, 'limit' => $check->slow_ms, 'n' => $streak]);
    }

    /** The title of the incident a server limit opens, as a visitor reads it. */
    public static function limitTitle(Check $check, string $measure, int $limit): string
    {
        $replace = ['component' => $check->component->name, 'limit' => $limit];

        return match ($measure) {
            'cpu' => self::say(':component: CPU above :limit%', $replace),
            'ram' => self::say(':component: RAM above :limit%', $replace),
            'disk' => self::say(':component: disk almost full', $replace),
            default => self::say(':component: temperature above :limit °C', $replace),
        };
    }

    public static function aboveLimit(Check $check, string $measure, int $limit, int $minutes, ?float $value): string
    {
        $unit = $measure === 'temp' ? ' °C' : '%';

        return self::say(':service has been above its :measure limit of :limit for :minutes minutes, now at :value. This closes by itself once it is back under the limit.', [
            'service' => $check->component->name,
            'measure' => self::say(['cpu' => 'CPU', 'ram' => 'RAM', 'disk' => 'disk', 'temp' => 'temperature'][$measure] ?? $measure),
            'limit' => $limit.$unit,
            'minutes' => $minutes,
            'value' => $value === null ? '?' : rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.').$unit,
        ]);
    }

    public static function underLimits(Check $check, int $reports): string
    {
        return self::say(':service is back under its limits and has stayed there for :n reports in a row.', ['service' => $check->component->name, 'n' => $reports]);
    }

    /** @param  array<string, mixed>  $replace */
    private static function say(string $key, array $replace = []): string
    {
        return __($key, $replace, Localization::page());
    }
}
