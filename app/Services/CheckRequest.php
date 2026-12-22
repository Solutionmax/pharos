<?php

namespace App\Services;

use App\Models\Check;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Str;

/**
 * The request options of an HTTP check: what it sends and which answers count as up.
 *
 * Header values are secrets. They are typed once, stored encrypted and never shown again, so
 * nobody who may only edit the check should be able to have them sent somewhere they can read
 * them: a saved value belongs to the host it was saved for, on a redirect as well as on the form.
 */
final class CheckRequest
{
    /** DELETE and PATCH once a minute is asking for accidents. */
    public const METHODS = ['GET', 'HEAD', 'POST', 'PUT'];

    public const CONTENT_TYPES = ['application/json', 'application/x-www-form-urlencoded', 'text/plain'];

    public const MAX_HEADERS = 10;

    public const MAX_NAME_BYTES = 100;

    public const MAX_VALUE_BYTES = 4096;

    public const MAX_BODY_BYTES = 16384;

    /** What counts as up when nothing was chosen. */
    public const ANY_2XX = '2xx';

    /**
     * Headers that Pharos, curl or the connection sets. A second Host reaches another site on the
     * address SafeHttp approved, a second length or encoding smuggles a request, and a compressed
     * answer slips past the size limit and the expected text.
     */
    private const RESERVED = [
        'accept-encoding', 'connection', 'content-length', 'content-type', 'expect', 'host', 'http2-settings', 'keep-alive',
        'proxy-authenticate', 'proxy-authorization', 'proxy-connection', 'te', 'trailer', 'transfer-encoding', 'upgrade',
    ];

    public static function hasBody(string $method): bool
    {
        return in_array($method, ['POST', 'PUT'], true);
    }

    /** @return list<string> "2XX, 401 401" as ["2xx", "401"] */
    public static function codes(?string $typed): array
    {
        return array_values(array_unique(preg_split('/[\s,]+/', strtolower((string) $typed), -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /** The body is stored as text, so it has to be text. */
    public static function validBody(string $body): bool
    {
        return strlen($body) <= self::MAX_BODY_BYTES && mb_check_encoding($body, 'UTF-8');
    }

    /** Only single codes and whole ranges: 401, 2xx. */
    public static function validCodes(string $typed): bool
    {
        return array_filter(self::codes($typed), fn (string $code) => preg_match('/^[1-5](?:\d\d|xx)$/D', $code) !== 1) === [];
    }

    public static function accepts(?string $codes, int $status): bool
    {
        $list = self::codes($codes) ?: [self::ANY_2XX];

        return in_array((string) $status, $list, true) || in_array(intdiv($status, 100).'xx', $list, true);
    }

    public static function validName(string $name): bool
    {
        // With at least one letter: PHP turns a name of digits into a list position.
        return strlen($name) <= self::MAX_NAME_BYTES && preg_match('/^(?=.*[A-Za-z])[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D', $name) === 1;
    }

    public static function isReserved(string $name): bool
    {
        return in_array(strtolower($name), self::RESERVED, true);
    }

    /** One line of plain characters: a line break in it would be a header of its own. */
    public static function validValue(#[\SensitiveParameter] string $value): bool
    {
        return strlen($value) <= self::MAX_VALUE_BYTES && preg_match('/^[\x20-\x7E\t]+$/D', $value) === 1;
    }

    /**
     * May what was meant for the first address go to the second? Only to the same host and port, and
     * never from https to plain text. From http to https on the same host is the one step allowed.
     */
    public static function sameHost(string $from, string $to): bool
    {
        try {
            [$a, $b] = [new Uri($from), new Uri($to)];
        } catch (\InvalidArgumentException) {
            return false;
        }
        if ($a->getHost() === '' || $a->getHost() !== $b->getHost()) {
            return false;
        }

        return ($a->getScheme() === $b->getScheme() && $a->getPort() === $b->getPort())
            || ($a->getScheme() === 'http' && $a->getPort() === null && $b->getScheme() === 'https' && $b->getPort() === null);
    }

    /**
     * What is wrong with the headers on the form, by field.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public static function headerProblems(#[\SensitiveParameter] array $input, ?Check $saved, string $target): array
    {
        $problems = $seen = [];
        $known = self::savedValues($saved);
        $kept = self::savedValues($saved, $target);

        foreach (self::rows($input) as $i => [$name, $value]) {
            $key = strtolower($name);
            $problem = match (true) {
                ! self::validName($name) => ["header_names.$i", __('A header name has only letters, numbers and signs such as a hyphen, and at most :max characters.', ['max' => self::MAX_NAME_BYTES])],
                self::isReserved($name) => ["header_names.$i", __('Pharos sets the header :name itself, so it cannot be changed here.', ['name' => $name])],
                isset($seen[$key]) => ["header_names.$i", __('The header :name is there twice.', ['name' => $name])],
                $value === null && ! isset($kept[$key]) => ["header_values.$i", isset($known[$key])
                    ? __('The target is on another host now, so type the value of :name again.', ['name' => $name])
                    : __('Type a value for the header :name.', ['name' => $name])],
                $value !== null && ! self::validValue($value) => ["header_values.$i", __('The value of :name has to be one line of plain characters, at most :max.', ['name' => $name, 'max' => self::MAX_VALUE_BYTES])],
                default => null,
            };
            $seen[$key] = true;
            if ($problem !== null) {
                $problems[$problem[0]] = $problem[1];
            }
        }
        if (count($seen) > self::MAX_HEADERS) {
            $problems['header_names'] = __('A check can send at most :max headers.', ['max' => self::MAX_HEADERS]);
        }

        return $problems;
    }

    /**
     * The columns of the check for what was filled in. The defaults are stored as nothing at all, so
     * a check that uses no options stays the row it was.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function columns(#[\SensitiveParameter] array $input, ?Check $saved, string $target, ?int $userId): array
    {
        $method = (string) ($input['request_method'] ?? 'GET');
        $body = self::hasBody($method) && is_string($input['request_body'] ?? null) && $input['request_body'] !== '' ? $input['request_body'] : null;
        $codes = self::codes($input['accepted_codes'] ?? null);
        $kept = self::savedValues($saved, $target);
        $headers = [];
        foreach (self::rows($input) as [$name, $value]) {
            // Who typed it travels along: it decides which probe locations may have it.
            $headers[] = $value !== null
                ? ['name' => $name, 'value' => $value, 'by' => $userId]
                : ['name' => $name] + ($kept[strtolower($name)] ?? ['value' => '', 'by' => $userId]);
        }

        return [
            'request_method' => $method === 'GET' ? null : $method,
            'request_headers' => $headers ?: null,
            'request_body' => $body,
            'request_content_type' => $body === null ? null : ($input['request_content_type'] ?? self::CONTENT_TYPES[0]),
            'accepted_codes' => in_array($codes, [[], [self::ANY_2XX]], true) ? null : implode(',', $codes),
        ];
    }

    /** @return array<string, null> the columns of a check without options */
    public static function none(): array
    {
        return array_fill_keys(['request_method', 'request_headers', 'request_body', 'request_content_type', 'accepted_codes'], null);
    }

    /** Would both checks put the same request on the wire? Which answers count is not part of that. */
    public static function sendsTheSame(Check $a, Check $b): bool
    {
        if (! $a->requestIsReadable() || ! $b->requestIsReadable()) {
            return false;
        }
        $sent = fn (Check $check) => [$check->httpMethod(), array_column($check->request_headers ?? [], 'value', 'name'), $check->request_body, $check->request_content_type];

        return $sent($a) === $sent($b);
    }

    /**
     * The options as a probe location gets them, or null for a check that has none.
     *
     * @return array<string, mixed>|null
     */
    public static function forLocation(Check $check): ?array
    {
        return $check->hasRequestOptions() ? [
            'method' => $check->httpMethod(),
            'headers' => array_map(fn (array $header) => ['name' => $header['name'], 'value' => $header['value']], $check->request_headers ?? []),
            'body' => $check->request_body,
            'content_type' => $check->request_content_type,
            'accepted_codes' => $check->accepted_codes,
        ] : null;
    }

    /**
     * The columns for the options a hub sent, under the rules the form has. Never trust a hub to
     * have checked them.
     *
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     *
     * @throws \RuntimeException when this Pharos cannot send exactly that
     */
    public static function fromHub(#[\SensitiveParameter] array $request): array
    {
        $headers = $request['headers'] ?? [];
        $input = [
            'request_method' => $request['method'] ?? 'GET', 'request_body' => $request['body'] ?? null, 'request_content_type' => $request['content_type'] ?? null,
            'accepted_codes' => $request['accepted_codes'] ?? null,
            'header_names' => is_array($headers) ? array_column($headers, 'name') : null, 'header_values' => is_array($headers) ? array_column($headers, 'value') : null,
        ];
        $valid = in_array($input['request_method'], self::METHODS, true)
            && ($input['request_body'] === null || (is_string($input['request_body']) && self::validBody($input['request_body'])))
            && in_array($input['request_content_type'], [null, ...self::CONTENT_TYPES], true)
            && ($input['accepted_codes'] === null || (is_string($input['accepted_codes']) && self::validCodes($input['accepted_codes'])))
            && is_array($headers) && count($input['header_names']) === count($headers) && count($input['header_values']) === count($headers)
            && self::headerProblems($input, null, '') === []
            && array_diff(array_keys($request), ['method', 'headers', 'body', 'content_type', 'accepted_codes']) === [];
        if (! $valid) {
            throw new \RuntimeException('The hub asks for a request this release cannot send.');
        }

        return self::columns($input, null, '', null);
    }

    /**
     * The filled in rows of the form: [name, value or null when it was left empty].
     *
     * @param  array<string, mixed>  $input
     * @return array<int, array{string, string|null}>
     */
    private static function rows(#[\SensitiveParameter] array $input): array
    {
        $text = fn (mixed $value) => is_scalar($value) ? (string) $value : ($value === null ? '' : "\0");
        $names = is_array($input['header_names'] ?? null) ? array_values($input['header_names']) : [];
        $values = is_array($input['header_values'] ?? null) ? array_values($input['header_values']) : [];
        $rows = [];
        // One over the limit is enough to say so: nobody makes Pharos go through ten thousand.
        for ($i = 0; $i < count($names) && count($rows) <= self::MAX_HEADERS; $i++) {
            [$name, $value] = [$text($names[$i]), $text($values[$i] ?? null)];
            if ($name !== '' || $value !== '') {
                $rows[$i] = [$name, $value === '' ? null : $value];
            }
        }

        return $rows;
    }

    /**
     * The stored headers by lower case name; with a target only when it is on the host they were saved for.
     *
     * @return array<string, array{value: string, by: int|null}>
     */
    private static function savedValues(?Check $saved, ?string $target = null): array
    {
        if ($saved === null || ($target !== null && ! self::sameHost((string) $saved->target, $target))) {
            return [];
        }

        return collect($saved->request_headers ?? [])
            ->mapWithKeys(fn (array $header) => [Str::lower($header['name']) => ['value' => $header['value'], 'by' => $header['by'] ?? null]])->all();
    }
}
