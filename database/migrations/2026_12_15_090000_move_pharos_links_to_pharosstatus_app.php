<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Pharos moved to pharosstatus.app. The installers copied .env.example to
     * .env, so every zip and installer install has the update check, docs and
     * buy links pinned to pharos.solutionmax.net, and a new default in
     * config/pharos.php would never reach them. Only PHAROS_ settings that
     * still point at the old host move; an address someone chose stays.
     *
     * The old domain keeps serving everything, so a .env this cannot rewrite
     * goes on working: nothing here may stop an update.
     */
    public function up(): void
    {
        // Every test run migrates; it has no business rewriting a developer's .env.
        if (app()->runningUnitTests()) {
            return;
        }
        $this->rewrite(app()->environmentFilePath());
    }

    public function rewrite(string $path): void
    {
        try {
            // A linked .env (shared config): the file behind it moves, the link stays.
            if (is_link($path)) {
                $path = realpath($path) ?: $path;
            }
            if (! is_file($path)) {
                return;
            }

            $old = (string) file_get_contents($path);
            $new = preg_replace(
                '~^(PHAROS_[A-Z0-9_]+=["\']?)https://pharos\.solutionmax\.net(?=[/"\'\s]|$)~m',
                '$1https://pharosstatus.app',
                $old,
            );
            if ($new === null || $new === $old) {
                return;
            }

            $this->swap($path, $new);
        } catch (Throwable $e) {
            try {
                Log::warning('Pharos links in .env stay on pharos.solutionmax.net (still served): '.$e->getMessage());
            } catch (Throwable) {
                // A log that cannot be written must not stop the update either.
            }
        }
    }

    /**
     * A half-written .env loses APP_KEY, so the new one is written beside it
     * and swapped in. The swap must not change who may read it: a .env that
     * root wrote for www-data would lock the site out, so a copy that cannot
     * keep the owner, group and mode is thrown away instead.
     */
    private function swap(string $path, string $contents): void
    {
        $was = stat($path) ?: throw new RuntimeException("cannot read {$path}");
        $temp = $path.'.new';

        if (is_file($temp)) {
            unlink($temp);
        }

        try {
            // Created empty and closed to others before a secret goes in.
            $handle = fopen($temp, 'x') ?: throw new RuntimeException("could not create {$temp}");
            chmod($temp, 0600);
            $written = fwrite($handle, $contents);
            fflush($handle);
            fsync($handle);
            fclose($handle);
            if ($written !== strlen($contents)) {
                throw new RuntimeException("could not write {$temp}");
            }
            chmod($temp, $was['mode'] & 0777);
            @chown($temp, $was['uid']);
            @chgrp($temp, $was['gid']);
            clearstatcache(true, $temp);
            if (fileowner($temp) !== $was['uid'] || filegroup($temp) !== $was['gid']) {
                throw new RuntimeException("could not keep the owner of {$path}");
            }
            if (! rename($temp, $path)) {
                throw new RuntimeException("could not replace {$path}");
            }
        } catch (Throwable $e) {
            // The copy holds APP_KEY too: it never stays behind.
            if (is_file($temp)) {
                @unlink($temp);
            }
            throw $e;
        }
    }

    public function down(): void
    {
        // Nothing to undo: both domains serve the same files.
    }
};
