<?php

namespace App\Services;

use RuntimeException;

/** The website cannot open or make its installation key file; the message says what to do about it. */
class SetupKeyUnavailable extends RuntimeException
{
    public static function at(string $path): self
    {
        return new self(__('Pharos cannot open its installation key file :path. A command run as another user, such as root in Docker, usually made it. Delete that file or give it to the user the website runs as, then reload this page. In Docker, restarting the containers fixes this.', ['path' => $path]));
    }
}
