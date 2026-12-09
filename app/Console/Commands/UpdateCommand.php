<?php

namespace App\Console\Commands;

use App\Services\HostUpdater;
use App\Services\SelfUpdater;
use App\Services\Updater;
use Illuminate\Console\Command;

class UpdateCommand extends Command
{
    protected $signature = 'pharos:update {--check : Only report what is available}';

    protected $description = 'Check for, and install, a signed update';

    public function handle(Updater $updater, SelfUpdater $selfUpdater, HostUpdater $hostUpdater): int
    {
        $this->line("Installed: <fg=cyan>{$updater->current()}</>");

        $latest = $updater->latest(fresh: true);

        if ($latest === null) {
            $this->warn('No verified release information available.');

            return self::SUCCESS;
        }

        $this->line("Available: <fg=cyan>{$latest['version']}</>");

        if (! $updater->updateAvailable()) {
            $this->info('Already up to date.');

            return self::SUCCESS;
        }

        if ($latest['notes'] !== '') {
            $this->line('');
            $this->line($latest['notes']);
            $this->line('');
        }

        if ($this->option('check')) {
            return self::SUCCESS;
        }

        if ($updater->managed()) {
            return $this->onDocker($updater, $hostUpdater, $latest);
        }

        if (! $this->confirm("Install {$latest['version']} now?", true)) {
            return self::SUCCESS;
        }

        $result = $selfUpdater->apply($latest);

        $result['ok'] ? $this->info($result['message']) : $this->error($result['message']);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The image belongs to the host. With the updater service of compose.yaml the
     * request goes to it, as from the Updates screen; this container is replaced
     * while it runs, so the command does not wait for the end.
     */
    protected function onDocker(Updater $updater, HostUpdater $hostUpdater, array $latest): int
    {
        if (! $updater->hostUpdaterReady()) {
            $this->warn('This install is managed from the outside, and no updater service is connected. Update it with:');
            $this->line('  docker compose pull && docker compose up -d');
            $this->line('With the updater service of the current compose.yaml, Install on the Updates screen does that for you.');

            return self::SUCCESS;
        }

        if (! $this->confirm("Ask the updater service to install {$latest['version']} now?", true)) {
            return self::SUCCESS;
        }

        $result = $hostUpdater->request($latest);

        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message']);
        $this->line('Follow it on the Docker host with: docker compose logs -f updater');

        return self::SUCCESS;
    }
}
