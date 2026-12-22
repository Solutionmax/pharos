<?php

namespace Tests\Feature;

use App\Console\Commands\RunChecks;
use App\Enums\ComponentStatus;
use App\Models\Check;
use App\Models\CheckResult;
use App\Models\Component;
use App\Models\Incident;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Services\OutsideWatch;
use App\Services\PageContext;
use App\Services\Probe;
use App\Services\ProbeResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;

/** `pharos:check` for one component and as JSON, for somebody's own scripts. */
class CheckCommandTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['component_id', 'component', 'page', 'type', 'state', 'latency_ms', 'http_status', 'message'];

    /** @var array<string, ProbeResult> by component name */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(Probe::class, fn (MockInterface $mock) => $mock->shouldReceive('run')->andReturnUsing(fn (Check $check) => $this->answers[$check->component->name] ?? new ProbeResult(true, 12, 'HTTP 200', httpStatus: 200)));
    }

    /** @param array<string, mixed> $check */
    private function watched(string $name, array $check = []): Component
    {
        $component = Component::create(['name' => $name, 'source' => 'check']);
        Check::create($check + ['component_id' => $component->id, 'type' => 'http', 'target' => 'https://user:fixture-password@example.net/?token=fixture-token', 'request_headers' => [['name' => 'X-Key', 'value' => 'fixture-value']]]);

        return $component;
    }

    /**
     * Standard output and standard error apart, as a script sees them.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{int, string, string}
     */
    private function check(array $arguments = []): array
    {
        $output = new class extends BufferedOutput implements ConsoleOutputInterface
        {
            public BufferedOutput $error;

            public function __construct()
            {
                $this->error = new BufferedOutput;
                parent::__construct();
            }

            public function getErrorOutput(): OutputInterface
            {
                return $this->error;
            }

            public function setErrorOutput(OutputInterface $error): void {}

            public function section(): ConsoleSectionOutput
            {
                throw new \LogicException;
            }

            public function setFormatter(OutputFormatterInterface $formatter): void
            {
                parent::setFormatter($formatter);
            }
        };
        $exit = Artisan::call('pharos:check', $arguments, $output);

        return [$exit, $output->fetch(), $output->error->fetch()];
    }

    /** @return array<string, mixed> */
    private function parsed(string $output): array
    {
        $data = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['up', 'checked_at', 'error', 'results'], array_keys($data));

        return $data;
    }

    public function test_one_component_by_name_or_id_with_an_exit_code_for_scripts(): void
    {
        $web = $this->watched('web-01');
        $this->watched('db-01');
        $this->answers['db-01'] = new ProbeResult(false, null, 'Timed out');

        [$exit, $output] = $this->check(['component' => 'web-01']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('web-01', $output);
        $this->assertStringContainsString('up', $output);
        $this->assertStringNotContainsString('db-01', $output);

        $this->assertSame(0, $this->check(['component' => (string) $web->id])[0]);
        [$exit, $output] = $this->check(['component' => 'db-01']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Timed out', $output);
    }

    public function test_the_json_has_stable_keys_and_no_secrets(): void
    {
        $web = $this->watched('web-01');
        [$exit, $output, $error] = $this->check(['component' => 'web-01', '--json' => true]);

        $this->assertSame([0, ''], [$exit, $error]);
        $data = $this->parsed($output);
        $this->assertTrue($data['up']);
        $this->assertNull($data['error']);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(DATE_ATOM, $data['checked_at']));
        $this->assertSame([array_combine(self::KEYS, [$web->id, 'web-01', StatusPage::default()->name, 'http', 'up', 12, 200, 'HTTP 200'])], $data['results']);
        $this->assertStringNotContainsString('fixture', $output);
        $this->assertStringNotContainsString('example.net', $output);

        $this->answers['web-01'] = new ProbeResult(false, null, 'Ping is not available on this server', inconclusive: true);
        [$exit, $output] = $this->check(['component' => 'web-01', '--json' => true]);
        $this->assertSame(1, $exit, 'not measured is not up');
        $this->assertSame([false, 'unknown'], [$this->parsed($output)['up'], $this->parsed($output)['results'][0]['state']]);
    }

    /** It only measures: a script that asks every few seconds must not write history or send alerts. */
    public function test_one_component_leaves_the_installation_as_it_was(): void
    {
        $component = $this->watched('web-01');
        $this->answers['web-01'] = new ProbeResult(false, null, 'Timed out');
        Setting::put('checks.last_run_at', '2026-12-01T00:00:00+00:00');
        Http::fake();
        app(OutsideWatch::class)->save('https://203.0.113.10/ping');
        $marker = storage_path(RunChecks::SCHEDULER_MARKER);
        $stamped = is_file($marker) ? file_get_contents($marker) : null;
        $before = [DB::table('checks')->get(), DB::table('settings')->get(), DB::table('components')->get()];
        // A run that is still going has nothing to do with it either.
        $lock = Cache::lock('pharos:checks', 300);
        $lock->get();

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(1, $this->check(['component' => 'web-01', '--json' => true, '--force' => true])[0]);
        }
        $lock->release();

        $this->assertEquals($before, [DB::table('checks')->get(), DB::table('settings')->get(), DB::table('components')->get()]);
        $this->assertSame([0, 0], [CheckResult::count(), Incident::count()]);
        Http::assertNothingSent();
        $this->assertSame(ComponentStatus::Operational, $component->fresh()->status);
        $this->assertSame($stamped, is_file($marker) ? file_get_contents($marker) : null);
    }

    public function test_a_wrong_request_ends_with_2_and_says_why_on_standard_error(): void
    {
        $this->watched('twice');
        $this->watched('twice');
        $this->watched('switched off', ['enabled' => false]);
        Component::create(['name' => 'by hand']);

        foreach (['nothing' => 'No component', 'TWICE' => 'No component', '9999' => 'No component', '' => 'No component', 'twice' => 'More than one component', 'by hand' => 'no check that is switched on', 'switched off' => 'no check that is switched on'] as $asked => $why) {
            [$exit, $output, $error] = $this->check(['component' => (string) $asked]);
            $this->assertSame([2, ''], [$exit, $output], (string) $asked);
            $this->assertStringContainsString($why, $error);

            [$exit, $output, $error] = $this->check(['component' => (string) $asked, '--json' => true]);
            $this->assertSame(2, $exit);
            $this->assertStringContainsString($why, $error);
            $data = $this->parsed($output);
            $this->assertSame([null, []], [$data['up'], $data['results']]);
            $this->assertStringContainsString($why, $data['error']);
        }
    }

    public function test_it_finds_a_component_on_every_page_but_not_on_an_archived_one(): void
    {
        $page = StatusPage::create(['name' => 'Second page', 'slug' => 'second']);
        app(PageContext::class)->run($page->id, fn () => $this->watched('elsewhere'));

        [$exit, $output] = $this->check(['component' => 'elsewhere', '--json' => true]);
        $this->assertSame([0, 'Second page'], [$exit, $this->parsed($output)['results'][0]['page']]);

        $page->forceFill(['archived_at' => now()])->save();
        $this->assertSame(2, $this->check(['component' => 'elsewhere'])[0]);
    }

    public function test_json_without_a_component_is_the_normal_run_with_other_output(): void
    {
        $this->watched('web-01');
        $this->watched('db-01');
        $this->answers['db-01'] = new ProbeResult(false, null, 'Timed out');

        [$exit, $output, $error] = $this->check(['--json' => true]);
        $data = $this->parsed($output);
        $this->assertSame([1, '', false], [$exit, $error, $data['up']]);
        $this->assertSame(['web-01' => 'up', 'db-01' => 'down'], array_column($data['results'], 'state', 'component'));
        $this->assertSame(2, CheckResult::count());
        $this->assertNotNull(Setting::get('checks.last_run_at'));

        [$exit, $output] = $this->check(['--json' => true]);
        $this->assertSame([0, true, []], [$exit, $this->parsed($output)['up'], $this->parsed($output)['results']], 'nothing was due');

        [$exit, $output] = $this->check(['--json' => true, '--force' => true]);
        $this->assertSame([1, 2], [$exit, count($this->parsed($output)['results'])]);
    }

    public function test_json_stays_json_when_the_run_cannot_start_or_breaks(): void
    {
        $this->watched('web-01');
        $lock = Cache::lock('pharos:checks', 300);
        $lock->get();
        [$exit, $output] = $this->check(['--json' => true]);
        $this->assertSame([1, null], [$exit, $this->parsed($output)['up']]);
        $this->assertStringContainsString('still going', $this->parsed($output)['error']);
        $lock->release();

        $this->mock(Probe::class, fn (MockInterface $mock) => $mock->shouldReceive('run')->andThrow(new \RuntimeException('fixture-secret in an error')));
        foreach ([['--json' => true], ['--json' => true, 'component' => 'web-01']] as $arguments) {
            [$exit, $output, $error] = $this->check($arguments);
            $this->assertSame([1, null], [$exit, $this->parsed($output)['up']]);
            $this->assertStringNotContainsString('fixture-secret', $output.$error);
        }
        $this->assertStringContainsString('See the server log', Setting::get('checks.last_error'));
    }

    public function test_without_component_and_json_nothing_changed(): void
    {
        $this->watched('db-01');
        $this->answers['db-01'] = new ProbeResult(false, null, 'Timed out');

        [$exit, $output] = $this->check();
        $this->assertSame([0, "Ran 1 due checks.\n"], [$exit, $output]);
        [$exit, $output] = $this->check(['--force' => true]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('down', $output);
        $this->assertStringContainsString('Ran 1 checks.', $output);

        $lock = Cache::lock('pharos:checks', 300);
        $lock->get();
        $this->assertSame([0, "Another check run is still going; skipped.\n"], array_slice($this->check(), 0, 2));
        $lock->release();
    }
}
