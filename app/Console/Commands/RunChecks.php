<?php

namespace App\Console\Commands;

use App\Models\Check;
use App\Models\Component;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Services\CheckRunner;
use App\Services\OutsideWatch;
use App\Services\OwnDowntime;
use App\Services\PageContext;
use App\Services\Probe;
use App\Services\ProbeResult;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Console\Output\OutputInterface;

class RunChecks extends Command
{
    protected $signature = 'pharos:check
        {component? : Measure only this component, by ID or exact name, without recording anything}
        {--force : Run every enabled check, ignoring its interval}
        {--json : Print the results as JSON}';

    protected $description = 'Run all due checks and update component status';

    /**
     * The same fact as checks.last_run_at, as a file. The web installer polls it
     * while it shows the cron line, and it cannot boot the app for every poll.
     * Relative to storage_path(); keep in step with pharos-install.php.
     */
    public const SCHEDULER_MARKER = 'framework/pharos-scheduler-last-run';

    /** @var list<array<string, int|string|null>> what was checked, for --json and for the exit code */
    private array $results = [];

    /** Why nothing was checked, or null. */
    private ?string $problem = null;

    /**
     * For the scheduler the exit code says whether the run went through. For a script that asks
     * for one component or for JSON it says what was found: 0 is up, 1 is not, 2 is a wrong request.
     */
    public function handle(CheckRunner $runner, OutsideWatch $watch, Probe $probe): int
    {
        // The same command object can be called again in one process.
        [$this->results, $this->problem] = [[], null];
        $asked = $this->argument('component');
        if ($asked === null && ! $this->option('json')) {
            return $this->runForScheduler($runner, $watch);
        }

        try {
            $exit = $asked === null ? $this->runForScheduler($runner, $watch) : $this->measure($asked, $probe);
        } catch (\Throwable $e) {
            if (! $this->option('json')) {
                throw $e;
            }
            // Standard output stays JSON, and what an exception says belongs in the log.
            report($e);
            $exit = $this->stop('Check run failed. See the server log.', self::FAILURE);
        }

        $isUp = $this->problem === null ? array_filter($this->results, fn (array $result) => $result['state'] !== 'up') === [] : null;
        if ($this->option('json')) {
            $answer = ['up' => $isUp, 'checked_at' => now()->toAtomString(), 'error' => $this->problem, 'results' => $this->results];
            $this->output->writeln((string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
        }

        return match ($isUp) {
            null => $exit,
            true => self::SUCCESS,
            false => self::FAILURE,
        };
    }

    /**
     * One component, asked once and only from here. It writes nothing: no history, no status, no
     * notification and no sign of life of the scheduler, so a script may ask as often as it likes.
     */
    protected function measure(string $asked, Probe $probe): int
    {
        $components = Component::withoutGlobalScope('status_page')->whereIn('status_page_id', StatusPage::query()->whereNull('archived_at')->pluck('id'))
            ->where(fn ($query) => $query->where('name', $asked)->when(ctype_digit($asked), fn ($query) => $query->orWhere('id', $asked)))
            ->orderBy('id')->get();
        // An ID wins from a component that has that number as its name. Compared here, because MySQL ignores case.
        $found = $components->filter(fn (Component $component) => (string) $component->id === $asked)
            ->whenEmpty(fn () => $components->filter(fn (Component $component) => $component->name === $asked));
        if ($found->count() > 1) {
            return $this->stop("More than one component is called \"{$asked}\". Use one of these IDs: ".$found->pluck('id')->join(', ').'.', self::INVALID);
        }
        $component = $found->first();
        if ($component === null) {
            return $this->stop("No component has the ID or the name \"{$asked}\".", self::INVALID);
        }

        return app(PageContext::class)->run((int) $component->getAttribute('status_page_id'), function () use ($component, $probe) {
            $check = $component->check;
            if ($check === null || ! $check->enabled) {
                return $this->stop("The component \"{$component->name}\" has no check that is switched on.", self::INVALID);
            }
            $this->found($check, $probe->run($check));

            return self::SUCCESS;
        });
    }

    /** Said on standard error, so it is never in the way of the JSON. */
    private function stop(string $problem, int $exit): int
    {
        $this->problem = $problem;
        $this->output->getErrorStyle()->writeln($problem, OutputInterface::OUTPUT_RAW);

        return $exit;
    }

    /** Never the target: it can hold a password or a token. */
    private function found(Check $check, ProbeResult $result): void
    {
        $state = $result->inconclusive ? 'unknown' : ($result->ok ? 'up' : 'down');
        $this->results[] = [
            'component_id' => $check->component_id,
            'component' => $check->component->name,
            'page' => app(PageContext::class)->page()->name,
            'type' => $check->type->value,
            'state' => $state,
            'latency_ms' => $result->latencyMs,
            'http_status' => $result->httpStatus,
            'message' => $result->message,
        ];
        if (! $this->option('json')) {
            $this->line(sprintf(
                '  %-28s %s  %s',
                $check->component->name,
                ['up' => '<fg=green>up  </>', 'down' => '<fg=red>down</>', 'unknown' => '<fg=yellow>n/a </>'][$state],
                $result->message ?? '',
            ));
        }
    }

    protected function runForScheduler(CheckRunner $runner, OutsideWatch $watch): int
    {
        // Two runners at once open two incidents for one outage, and fire two
        // Slack messages. The scheduler guards itself, but a hand-run
        // `pharos:check` races it — which is exactly how this was found.
        // ponytail: one lock for the whole run, not per check. Go per check only
        // if a single slow probe starts holding up the rest.
        $lock = Cache::lock('pharos:checks', 300);

        if (! $lock->get()) {
            $skipped = 'Another check run is still going; skipped.';
            if ($this->option('json')) {
                return $this->stop($skipped, self::FAILURE);
            }
            $this->warn($skipped);

            return self::SUCCESS;
        }

        try {
            app(OwnDowntime::class)->runStarts();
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
                $this->found($check, $runner->runOne($check));
            }

            $this->done($checks->count().' checks');

            return self::SUCCESS;
        }

        $ran = $runner->runDue(each: $this->option('json') ? $this->found(...) : null);
        $this->done($ran.' due checks');

        return self::SUCCESS;
    }

    private function done(string $what): void
    {
        if (! $this->option('json')) {
            $this->info("Ran {$what}.");
        }
    }
}
