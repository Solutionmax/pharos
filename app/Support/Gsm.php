<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The GSM 7 bit alphabet (GSM 03.38). A text written in it fits 160 characters
 * in one segment; a single character outside it turns the whole text into
 * segments of 70, and every segment is paid for.
 */
final class Gsm
{
    public const SEGMENT = 160;

    private const BASIC = "@£\$¥èéùìòÇ\nØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** Sent as two characters. */
    private const EXTENDED = '^{}\\[~]|€';

    /** The text in this alphabet: the nearest plain letter for the rest, nothing for what has none. */
    public static function clean(string $text): string
    {
        $out = '';
        foreach (mb_str_split((string) preg_replace('/\s+/u', ' ', $text)) as $char) {
            $out .= self::has($char) ? $char : implode('', array_filter(str_split(strtr(Str::ascii($char), '`', "'")), self::has(...)));
        }

        return trim((string) preg_replace('/ {2,}/', ' ', $out));
    }

    public static function length(string $text): int
    {
        return array_sum(array_map(fn (string $char) => mb_strpos(self::EXTENDED, $char) === false ? 1 : 2, mb_str_split($text)));
    }

    /** At most $room characters of a clean text, with three dots where it was cut. */
    public static function cut(string $text, int $room): string
    {
        if (self::length($text) <= $room) {
            return $text;
        }
        while ($text !== '' && self::length($text) > $room - 3) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text, ' .,:;-').'...';
    }

    private static function has(string $char): bool
    {
        return $char !== '' && mb_strpos(self::BASIC.self::EXTENDED, $char) !== false;
    }
}
