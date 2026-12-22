<?php

namespace App\Services;

use App\Models\Check;
use Illuminate\Support\Carbon;

/**
 * What "Try it now" tells about one run: whether it is up, the status code, the time and why.
 * Never a piece of the answer, an address or where a redirect went, or the button would be a way
 * to read what is behind this server.
 */
final class CheckTrial
{
    /** The probe's reason, up to the first detail, and how the form says it. */
    private const REASONS = [
        'Expected text is missing' => 'Expected text is missing',
        'Timed out' => 'Timed out',
        'Connection timed out' => 'Timed out',
        'Name does not resolve' => 'Name does not resolve',
        'TLS certificate problem' => 'TLS certificate problem',
        'TLS certificate details unavailable' => 'TLS certificate problem',
        'Connection refused' => 'Connection refused',
        'Too many redirects' => 'Too many redirects',
        'Redirect loop' => 'Too many redirects',
        'Redirect refused: the body does not go to another host' => 'The redirect goes to another host, and the body does not go there',
        'Redirect refused' => 'The redirect goes somewhere Pharos may not follow',
        'Target is never allowed' => 'No check may use this address',
        'Target is on a private network' => 'Only an installation administrator can use private addresses',
        'Target ' => 'Name does not resolve',
        'Response exceeds 1 MiB' => 'The answer is larger than 1 MB',
        'Expected DNS record is missing' => 'Expected DNS value is missing',
        'DNS lookup failed' => 'Name does not resolve',
    ];

    /** @return array{state: 'up'|'down'|'unknown', label: string, facts: list<string>, note: string} */
    public static function describe(Check $check, ProbeResult $result): array
    {
        if ($result->message === Ping::UNAVAILABLE) {
            return ['state' => 'unknown', 'label' => __('Unknown'), 'facts' => [__('Ping is not available')], 'note' => ''];
        }
        $state = $result->inconclusive ? 'unknown' : ($result->ok ? 'up' : 'down');
        $answered = $result->ok || $result->httpStatus !== null;

        return [
            'state' => $state,
            'label' => __(['up' => 'Up', 'down' => 'Down', 'unknown' => 'Unknown'][$state]),
            'facts' => array_values(array_filter([
                $result->httpStatus === null ? null : 'HTTP '.$result->httpStatus,
                $answered && $result->latencyMs !== null ? $result->latencyMs.' ms' : null,
            ])),
            'note' => self::note($result),
        ];
    }

    private static function note(ProbeResult $result): string
    {
        if ($result->ok && preg_match('/^(\d+) of (\d+) answers$/', (string) $result->message, $pings) === 1) {
            return __(':received of :sent answers', ['received' => $pings[1], 'sent' => $pings[2]]);
        }
        if ($result->ok) {
            return $result->tlsExpiresAt === null ? '' : __('certificate until :date', ['date' => Carbon::instance($result->tlsExpiresAt)->translatedFormat('j M Y')]);
        }
        foreach (self::REASONS as $reason => $words) {
            if (str_starts_with((string) $result->message, $reason)) {
                return __($words);
            }
        }

        // A code that does not count as up speaks for itself.
        return $result->httpStatus === null ? __('No response') : '';
    }
}
