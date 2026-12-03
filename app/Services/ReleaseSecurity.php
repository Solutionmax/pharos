<?php

namespace App\Services;

/**
 * The optional "security" block of a signed release manifest: which version
 * closes the issue, how urgent installing it is, and what to tell the operator.
 *
 * It is signed with the rest, and still read as input: a block that is not
 * exactly the shape described here is dropped as a whole, and the manifest then
 * reads as an ordinary release. Nothing in here throws.
 *
 * The same rules run when a manifest is signed (pharos:release:sign --security),
 * so a block that an installation would ignore is refused before it is published.
 */
class ReleaseSecurity
{
    public const REQUIRED = 'required';

    public const RECOMMENDED = 'recommended';

    public const LEVELS = [self::REQUIRED, self::RECOMMENDED];

    /** Worst first: the order decides which one a release is named after. */
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    public const MAX_ADVISORIES = 20;

    public const MAX_VERSION = 32;

    public const MAX_SUMMARY = 300;

    public const MAX_ID = 64;

    public const MAX_PACKAGE = 100;

    public const MAX_TITLE = 200;

    public const MAX_IMPACT = 400;

    /**
     * The block in its known shape, or null when anything about it is off.
     * Keys this version does not know are left out, so a later release can add one.
     *
     * @param  string|null  $releaseVersion  the version the manifest offers; a fix cannot lie beyond it
     * @return array{fixed_in:string,level:string,summary:string,advisories:list<array{id:string,package:?string,title:string,impact:string,severity:string}>}|null
     */
    public static function parse(mixed $block, ?string $releaseVersion = null): ?array
    {
        if (! is_array($block) || self::problems($block, $releaseVersion) !== []) {
            return null;
        }

        return [
            'fixed_in' => $block['fixed_in'],
            'level' => $block['level'],
            'summary' => trim($block['summary']),
            'advisories' => array_map(fn (array $advisory) => [
                'id' => $advisory['id'],
                'package' => isset($advisory['package']) ? trim($advisory['package']) : null,
                'title' => trim($advisory['title']),
                'impact' => trim($advisory['impact']),
                'severity' => $advisory['severity'],
            ], $block['advisories']),
        ];
    }

    /**
     * Everything that is wrong with a block, in words for whoever is signing it.
     * An empty list means an installation will accept it.
     *
     * @return list<string>
     */
    public static function problems(mixed $block, ?string $releaseVersion = null): array
    {
        if (! is_array($block) || ($block !== [] && array_is_list($block))) {
            return ['security must be an object.'];
        }

        $problems = [];

        if (! self::isVersion($block['fixed_in'] ?? null)) {
            $problems[] = 'fixed_in must be a version such as 1.4.3.';
        } elseif ($releaseVersion !== null && version_compare($block['fixed_in'], $releaseVersion, '>')) {
            $problems[] = "fixed_in ({$block['fixed_in']}) is higher than the release itself ({$releaseVersion}).";
        }

        if (! in_array($block['level'] ?? null, self::LEVELS, true)) {
            $problems[] = 'level must be one of: '.implode(', ', self::LEVELS).'.';
        }

        if (! self::isText($block['summary'] ?? null, self::MAX_SUMMARY)) {
            $problems[] = 'summary must be one line of text, at most '.self::MAX_SUMMARY.' characters.';
        }

        $advisories = $block['advisories'] ?? null;

        if (! is_array($advisories) || ! array_is_list($advisories) || $advisories === [] || count($advisories) > self::MAX_ADVISORIES) {
            $problems[] = 'advisories must be a list of 1 to '.self::MAX_ADVISORIES.' entries.';

            return $problems;
        }

        foreach ($advisories as $index => $advisory) {
            foreach (self::advisoryProblems($advisory) as $problem) {
                $problems[] = 'advisories['.$index.']: '.$problem;
            }
        }

        return $problems;
    }

    /**
     * The worst severity among the advisories of a parsed block.
     *
     * @param  array{advisories:list<array{severity:string}>}  $security
     */
    public static function highestSeverity(array $security): string
    {
        $found = array_column($security['advisories'], 'severity');

        foreach (self::SEVERITIES as $severity) {
            if (in_array($severity, $found, true)) {
                return $severity;
            }
        }

        return 'low';
    }

    /** @return list<string> */
    protected static function advisoryProblems(mixed $advisory): array
    {
        if (! is_array($advisory) || array_is_list($advisory)) {
            return ['must be an object.'];
        }

        $problems = [];
        $id = $advisory['id'] ?? null;

        if (! is_string($id) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,'.(self::MAX_ID - 1).'}$/D', $id) !== 1) {
            $problems[] = 'id must be an identifier such as CVE-2026-12345, at most '.self::MAX_ID.' characters.';
        }

        if (isset($advisory['package']) && ! self::isText($advisory['package'], self::MAX_PACKAGE)) {
            $problems[] = 'package must be text, at most '.self::MAX_PACKAGE.' characters.';
        }

        if (! self::isText($advisory['title'] ?? null, self::MAX_TITLE)) {
            $problems[] = 'title must be one line of text, at most '.self::MAX_TITLE.' characters.';
        }

        if (! self::isText($advisory['impact'] ?? null, self::MAX_IMPACT)) {
            $problems[] = 'impact must be one line of text, at most '.self::MAX_IMPACT.' characters.';
        }

        if (! in_array($advisory['severity'] ?? null, self::SEVERITIES, true)) {
            $problems[] = 'severity must be one of: '.implode(', ', self::SEVERITIES).'.';
        }

        return $problems;
    }

    protected static function isVersion(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) <= self::MAX_VERSION
            && preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.]+)?$/D', $value) === 1;
    }

    /** One line of readable text: no control characters, not blank, not longer than $max. */
    protected static function isText(mixed $value, int $max): bool
    {
        return is_string($value)
            && mb_check_encoding($value, 'UTF-8')
            && trim($value) !== ''
            && mb_strlen($value) <= $max
            // No control characters, and no invisible format characters (direction overrides, zero width):
            // they would let a line read differently from what it says.
            && preg_match('/[\p{Cc}\p{Cf}]/u', $value) !== 1;
    }
}
