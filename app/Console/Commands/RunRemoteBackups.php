<?php

namespace App\Console\Commands;

use App\Models\BackupDestination;
use App\Services\FallbackCopy;
use App\Services\RemoteBackup;
use Illuminate\Console\Command;

class RunRemoteBackups extends Command
{
    /** When the scheduler runs it, in UTC like every scheduled task. */
    public const DAILY_AT = '02:45';

    protected $signature = 'pharos:backup-remote';

    protected $description = 'Deliver and verify backups to configured remote destinations';

    public function handle(RemoteBackup $backup): int
    {
        $failed = false;
        foreach (BackupDestination::where('enabled', true)->get() as $destination) {
            // Where the public fallback copy lives may be readable by anyone: skipped, not failed.
            if (FallbackCopy::holds($destination)) {
                $this->line(__('Skipped :name: used for the fallback copy. Backups do not go here.', ['name' => $destination->name]));

                continue;
            }
            $attempted = $destination->last_attempt_at;
            if (! $backup->run($destination, nightly: true)) {
                $failed = true;
                // A run that did not start leaves the attempt time alone, and an old error with it.
                $this->error($destination->name.': '.($destination->last_attempt_at == $attempted
                    ? __('Skipped, another backup is still running.')
                    : $destination->last_error));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
