<?php

namespace App\Services;

class InitialSetup
{
    public function path(): string
    {
        return storage_path('app/private/setup-key');
    }

    /**
     * Only the filesystem owner or the authenticated web installer knows this key.
     *
     * @throws SetupKeyUnavailable when the website cannot open or make the file, as after
     *                             a root `docker exec` made it; the installer shows the message
     */
    public function key(): string
    {
        if ($key = config('pharos.setup_key')) {
            return (string) $key;
        }
        $path = $this->path();
        // Quiet: a warning here would be a 500 page instead of the message.
        if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0700, true) && ! is_dir(dirname($path))) {
            throw SetupKeyUnavailable::at($path);
        }
        $file = @fopen($path, 'c+');
        if ($file === false) {
            throw SetupKeyUnavailable::at($path);
        }
        try {
            if (! flock($file, LOCK_EX)) {
                throw SetupKeyUnavailable::at($path);
            }
            // Not ours to change when another user owns it; the key still works.
            @chmod($path, 0600);
            $key = trim((string) stream_get_contents($file));
            if ($key === '') {
                $key = bin2hex(random_bytes(32));
                fwrite($file, $key);
                fflush($file);
            }

            return $key;
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
