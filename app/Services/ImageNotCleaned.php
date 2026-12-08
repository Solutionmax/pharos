<?php

namespace App\Services;

use RuntimeException;

/** An upload ImageCleaner could not draw again; the message is meant for the person who sent it. */
class ImageNotCleaned extends RuntimeException
{
    public static function unreadable(): self
    {
        return new self(__('This picture could not be read. Save it again from an image editor and upload that.'));
    }
}
