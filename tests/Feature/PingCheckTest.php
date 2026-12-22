<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Models\Check;
use App\Models\CheckResult;
use App\Models\Component;
use App\Models\Incident;
use App\Models\ProbeLocation;
use App\Models\ProbeSample;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\CheckRunner;
use App\Services\Ping;
use App\Services\ProbeResult;
use App\Services\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A ping check from the form to the status page, and what a server that cannot ping does. */
class PingCheckTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->app->instance(SafeHttp::class, new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [$host === 'nas.lan.test' ? '192.168.1.20' : '203.0.113.12'];
            }
        });
    }

    /** @param array<string, mixed> $with */
    private function form(array $with = []): array
    {
        return $with + ['name' => 'db-01', 'status' => 1, 'source' => 'check', 'check_type' => 'ping', 'check_target' => 'db-01.example.net', 'check_interval' => 60, 'enabled' => 1];
    }

    private function pings(ProbeResult $result): void
    {
        $this->app->instance(Ping::class, new class($result) extends Ping
        {
            public function __construct(private ProbeResult $result) {}

            public function run(string $ip, int $timeout, int $count = self::COUNT): ProbeResult
            {
                return $this->result;
            }
        });
    }

    private function cannotPing(): void
    {
        $this->pings(new ProbeResult(false, null, Ping::UNAVAILABLE, inconclusive: true));
    }

    private function pingCheck(): Check
    {
        return Check::create(['component_id' => Component::create(['name' => 'db-01', 'source' => 'check'])->id, 'type' => 'ping', 'target' => 'db-01.example.net'])->fresh('component');
    }

    public function test_the_form_saves_a_name_or_an_address_and_nothing_else(): void
    {
        $this->actingAs($this->admin);
        foreach (['db-01.example.net', '203.0.113.12', '2606:4700::1111'] as $target) {
            $this->post('/admin/components', $this->form(['check_target' => $target, 'slow_ms' => 200]))->assertSessionHasNoErrors();
            $check = Check::latest('id')->firstOrFail();
            $this->assertSame(['ping', $target, 200], [$check->type->value, $check->target, $check->slow_ms]);
        }
        foreach (['', '-f', '--flood', 'db-01.example.net:22', 'https://db-01.example.net/', '[2606:4700::1111]', 'a b', 'x;id', '127.0.0.1', '::1'] as $target) {
            $this->post('/admin/components', $this->form(['check_target' => $target]))->assertSessionHasErrors('check_target');
        }
        $this->assertSame(3, Check::count());
    }

    public function test_an_editor_needs_the_same_approval_for_a_private_address(): void
    {
        $editor = User::factory()->create(['role' => 'user']);
        $editor->statusPages()->attach(StatusPage::default()->id, ['role' => 'editor']);

        $this->actingAs($editor)->post('/admin/components', $this->form(['check_target' => 'nas.lan.test']))->assertSessionHasErrors('check_target');
        $this->post('/admin/components', $this->form(['check_target' => '192.168.1.20']))->assertSessionHasErrors('check_target');
        $this->post('/admin/components', $this->form())->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/components', $this->form(['check_target' => 'nas.lan.test']))->assertSessionHasNoErrors();
    }

    public function test_the_form_says_whether_this_server_can_ping(): void
    {
        $this->actingAs($this->admin);
        $this->pings(new ProbeResult(true, 1, '1 of 1 answers'));
        $this->get('/admin/components/create')->assertOk()->assertSee('This server can send pings.')->assertDontSee('This server cannot send pings.');

        $this->cannotPing();
        $this->get('/admin/components/create')->assertOk()->assertSee('This server cannot send pings.')->assertSee('net.ipv4.ping_group_range')->assertSee('Use TCP port');
    }

    /** On Docker the website and the scheduler are two containers: only one of them may be allowed to. */
    public function test_the_form_also_warns_when_only_the_scheduler_cannot(): void
    {
        $check = $this->pingCheck();
        $this->cannotPing();
        app(CheckRunner::class)->runOne($check);

        $this->pings(new ProbeResult(true, 1, '3 of 3 answers'));
        $this->actingAs($this->admin)->get('/admin/components/create')->assertSee('This server cannot send pings.');

        app(CheckRunner::class)->runOne($check->fresh('component'));
        $this->get('/admin/components/create')->assertSee('This server can send pings.');
    }

    public function test_a_server_that_cannot_ping_never_marks_a_component_down(): void
    {
        $check = $this->pingCheck();
        $this->cannotPing();
        for ($i = 0; $i < 3; $i++) {
            app(CheckRunner::class)->runOne($check->fresh('component'));
        }

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame([0, 0], [Incident::count(), CheckResult::count()]);
        $this->assertSame(0, $check->fresh()->consecutive_failures);
        $this->assertNotNull($check->fresh()->last_run_at, 'asked again at its own interval, not every minute');

        Artisan::call('pharos:check', ['--force' => true]);
        $this->assertStringNotContainsString('down', Artisan::output());
    }

    public function test_a_host_that_does_not_answer_goes_down_like_any_other_check(): void
    {
        $check = $this->pingCheck();
        $this->pings(new ProbeResult(false, null, 'No response'));
        app(CheckRunner::class)->runOne($check);
        app(CheckRunner::class)->runOne($check->fresh('component'));

        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);
        $this->assertSame('db-01 unreachable', Incident::firstOrFail()->name);
    }

    public function test_a_slow_ping_counts_as_slow(): void
    {
        $check = $this->pingCheck();
        $check->update(['slow_ms' => 50, 'slow_runs' => 1]);
        $this->pings(new ProbeResult(true, 80, '3 of 3 answers'));
        app(CheckRunner::class)->runOne($check->fresh('component'));

        $this->assertSame(ComponentStatus::PerformanceIssues, $check->component->fresh()->status);
    }

    public function test_try_it_now_does_not_call_the_target_down_when_this_server_cannot_ping(): void
    {
        $try = fn () => $this->actingAs($this->admin)->postJson('/admin/components/try', ['source' => 'check', 'check_type' => 'ping', 'check_target' => 'db-01.example.net'])->assertOk();

        $this->cannotPing();
        $try()->assertExactJson(['state' => 'unknown', 'label' => 'Unknown', 'facts' => ['Ping is not available'], 'note' => '']);
        $this->pings(new ProbeResult(true, 12, '3 of 3 answers'));
        $try()->assertExactJson(['state' => 'up', 'label' => 'Up', 'facts' => ['12 ms'], 'note' => '3 of 3 answers']);
        $this->pings(new ProbeResult(false, null, 'No response'));
        $try()->assertExactJson(['state' => 'down', 'label' => 'Down', 'facts' => [], 'note' => 'No response']);
    }

    private function location(Check $check, string $features): ProbeLocation
    {
        $location = ProbeLocation::create(['name' => 'Remote', 'owner_id' => $this->admin->id, 'token_hash' => hash('sha256', 'remote'), 'last_seen_at' => now(), 'features' => $features]);
        $location->checks()->attach($check);

        return $location;
    }

    public function test_a_location_only_gets_a_ping_when_it_can_ping(): void
    {
        $this->location($this->pingCheck(), '');

        foreach (['' => 'this location needs Pharos 1.6 or later', 'request' => 'the server there cannot send pings'] as $features => $why) {
            $this->withToken('remote')->getJson('/api/v1/probe/jobs', ['Pharos-Probe-Features' => $features])->assertOk()->assertExactJson(['jobs' => []]);
            $this->actingAs($this->admin)->get('/admin/locations')->assertSee($why);
        }
        $this->withToken('remote')->getJson('/api/v1/probe/jobs', ['Pharos-Probe-Features' => 'request,ping'])->assertOk()->assertJsonPath('jobs.0.type', 'ping')->assertJsonPath('jobs.0.target', 'db-01.example.net');
    }

    /** Without ping here, the locations that can decide among themselves. */
    public function test_the_locations_decide_when_this_server_cannot_ping(): void
    {
        $check = $this->pingCheck();
        $location = $this->location($check, 'request,ping');
        $this->cannotPing();

        ProbeSample::create(['check_id' => $check->id, 'probe_location_id' => $location->id, 'ok' => true, 'checked_at' => now()]);
        app(CheckRunner::class)->runOne($check);
        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertTrue(CheckResult::firstOrFail()->ok);

        ProbeSample::query()->update(['ok' => false]);
        app(CheckRunner::class)->runOne($check->fresh('component'));
        app(CheckRunner::class)->runOne($check->fresh('component'));
        $this->assertSame(ComponentStatus::MajorOutage, $check->component->fresh()->status);
    }

    public function test_the_worker_announces_ping_only_when_it_can_and_never_reports_what_it_did_not_measure(): void
    {
        config(['monitoring.probe_hub' => 'https://203.0.113.10', 'monitoring.probe_token' => str_repeat('x', 40)]);
        $job = ['id' => '550e8400-e29b-41d4-a716-446655440000', 'type' => 'ping', 'target' => 'db-01.example.net', 'timeout_seconds' => 5];
        Http::fake(['*/jobs' => Http::sequence()->push(['jobs' => []])->push(['jobs' => [$job]])->push(['jobs' => []])->push(['jobs' => [$job]])->push(['jobs' => []]), '*/results' => Http::response(['ok' => true])]);
        $announced = fn (string $features) => Http::assertSent(fn ($request) => str_ends_with($request->url(), '/jobs') && $request->hasHeader('Pharos-Probe-Features', $features));

        $this->cannotPing();
        $this->assertSame(0, Artisan::call('pharos:probe-remote'));
        $announced('request');
        $this->assertSame(0, Artisan::call('pharos:probe-remote'));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/results'));

        $this->pings(new ProbeResult(true, 9, '3 of 3 answers'));
        $this->assertSame(0, Artisan::call('pharos:probe-remote'));
        $announced('request,ping');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/results') && $request['ok'] === true && $request['latency_ms'] === 9);
    }
}
