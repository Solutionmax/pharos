<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * What PHP on this server lets through, next to what a form promises. PHP drops a
 * file above upload_max_filesize before Pharos sees it, and a whole form above
 * post_max_size. The Docker image is set to take every limit the app states; a
 * host with lower limits gets the lower number on screen and a message that names it.
 */
final class UploadLimit
{
    /** Bytes PHP here takes in one file: the lower of upload_max_filesize and post_max_size. */
    public static function server(): int
    {
        return (int) min(UploadedFile::getMaxFilesize(), PHP_INT_MAX);
    }

    /** The limit a form can promise: its own, or the server's when that is lower. */
    public static function for(int $bytes): int
    {
        return min($bytes, self::server());
    }

    /** As people write a size: "4 MB", "512 KB", "1.5 MB". */
    public static function human(int $bytes): string
    {
        [$value, $unit] = $bytes >= 1024 * 1024 ? [$bytes / 1024 / 1024, 'MB'] : [$bytes / 1024, 'KB'];

        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.').' '.$unit;
    }

    /**
     * A file PHP dropped for its size gets a message with the limit, before the
     * validator's "failed to upload", which says nothing about why.
     *
     * @param  array<string, int>  $fields  field => the form's own limit in bytes
     *
     * @throws ValidationException
     */
    public static function refuseOversized(Request $request, array $fields): void
    {
        $errors = [];
        foreach ($fields as $field => $bytes) {
            $file = $request->file($field);
            if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                $errors[$field] = __('This file is too large. The limit is :size.', ['size' => self::human(self::for($bytes))]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
