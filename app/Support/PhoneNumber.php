<?php

namespace App\Support;

/** Mobile numbers as people type them, and as they may be stored and shown. */
final class PhoneNumber
{
    /** The calling codes of the world: one, two or three digits. Also used by the settings form. */
    public const CALLING_CODE = '^\+(1|7|2[07]|3[0-469]|4[013-9]|5[1-8]|6[0-6]|8[1246]|9[0-58]|[0-9]{3})';

    /** +31612345678 for "+31 6 12345678" or "0031 (0)6-1234 5678"; null without a country code or for anything else. */
    public static function normalize(string $typed): ?string
    {
        if (preg_match('/^[\d\s().\/+-]{8,32}$/', trim($typed)) !== 1) {
            return null;
        }
        $number = (string) preg_replace('/[^\d+]/', '', str_replace('(0)', '', $typed));
        $number = (string) preg_replace('/^00/', '+', $number);
        // The 0 people dial at home is not part of the number, and would make one phone three numbers.
        // Only where that is certain: in Italy, Ivory Coast or Benin a number can begin with 0.
        $number = (string) preg_replace('/^(\+(?:27|31|32|33|40|41|43|44|46|49|61|64|90|353|358|380))0+/', '$1', $number);

        return preg_match('/^\+[1-9]\d{7,14}$/', $number) === 1 ? $number : null;
    }

    /** Finds a number again without decrypting every row, and without the table being a list of numbers. */
    public static function key(string $number): string
    {
        return hash_hmac('sha256', 'text|'.$number, (string) config('app.key'));
    }

    /** What a row keeps of a number. The cast on the model encrypts the first. @return array{phone: string, phone_key: string, last4: string} */
    public static function columns(string $number): array
    {
        return ['phone' => $number, 'phone_key' => self::key($number), 'last4' => substr($number, -4)];
    }

    public static function mask(string $number): string
    {
        return '•••• '.substr($number, -4);
    }

    public static function callingCode(string $number): string
    {
        return preg_match('/'.self::CALLING_CODE.'/', $number, $match) === 1 ? $match[0] : '';
    }
}
