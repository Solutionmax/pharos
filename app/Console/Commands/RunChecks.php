<?php

namespace App\Console\Commands;

use App\Models\Check;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Services\CheckRunner;
use App\Services\OutsideWatch;
use App\Services\PageContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RunChecks extends Command
{
    protected $signature = 'pharos:check {--force : Run every enabled check, ignoring its interval}';

    protected $description = 'Run all due checks and update component status';

    /**
     * The same fact as checks.last_run_at, as a file. The web installer polls it
     * while it shows the cron line, and it cannot boot the app for every poll.
     * Relative to storage_path(); keep in step with pharos-install.php.
     */
    public const SCHEDULER_MARKER = 'framework/pharos-scheduler-last-run';

    public function handle(CheckRunner $runner, OutsideWatch $watch): int
    {
        // Two runners at once open two incidents for one outage, and fire two
        // Slack messages. The scheduler guards itself, but a hand-run
        // `pharos:check` races it — which is exactly how this was found.
        // ponytail: one lock for the whole run, not per check. Go per check only
        // if a single slow probe starts holding up the rest.
        $lock = Cache::lock('pharos:checks', 300);

        if (! $lock->get()) {
            $this->warn('Another check run is still going; skipped.');

            return self::SUCCESS;
        }

        try {
            Setting::put('checks.last_started_at', now()->toIso8601String());
            $result = self::SUCCESS;
            foreach (StatusPage::query()->whereNull('archived_at')->orderBy('id')->pluck('id') as $pageId) {
                $pageResult = app(PageContext::class)->run($pageId, fn () => $this->runAll($runner));
                if ($pageResult !== self::SUCCESS) {
                    $result = $pageResult;
                }
            }
            Setting::put('checks.last_run_at', now()->toIso8601String());
            self::stampSchedulerRun();
            Setting::put('checks.php_version', PHP_VERSION);
            Setting::put('checks.php_binary', PHP_BINARY);
            Setting::put('checks.last_error', null);
        } catch (\Throwable $e) {
            Setting::put('checks.last_error', 'Check run failed. See the server log.');
            throw $e;
        } finally {
            $lock->release();
        }

        // Once per run, for all pages together, and only for a run that finished: silence is
        // the alarm. After the lock and with a time limit, so a slow receiver holds up nothing for long.
        $watch->checkIn();

        return $result;
    }

    public static function stampSchedulerRun(): void
    {
        // Losing this stamp costs the installer its green light, never a check run.
        @file_put_contents(storage_path(self::SCHEDULER_MARKER), now()->toIso8601String(), LOCK_EX);
    }

    protected function runAll(CheckRunner $runner): int
    {
        // Stamped on every run, due checks or not: this is the only evidence that
        // the one cron line exists. Without it a forgotten scheduler looks exactly
        // like a healthy install — every component green, nothing ever checked.
        if ($this->option('force')) {
            $checks = Check::with('component')->whereHas('component')->where('enabled', true)->get();
            foreach ($checks as $check) {
                $result = $runner->runOne($check);
                $this->line(sprintf(
                    '  %-28s %s  %s',
                    $check->component->name,
                    $result->inconclusive ? '<fg=yellow>n/a </>' : ($result->ok ? '<fg=green>up  </>' : '<fg=red>down</>'),
                    $result->message ?? '',
                ));
            }

            $this->info("Ran {$checks->count()} checks.");

            return self::SUCCESS;
        }

        $ran = $runner->runDue();
        $this->info("Ran {$ran} due checks.");

        return self::SUCCESS;
    }
}
