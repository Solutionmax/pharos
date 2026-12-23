<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Models\Check;
use App\Models\CheckResult;
use App\Models\Component;
use App\Models\ProbeJob;
use App\Models\ProbeLocation;
use App\Models\ProbeSample;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\CheckRunner;
use App\Services\ProbeQuorum;
use App\Services\ProbeResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Request options at a probe location: who gets a header value, and what an older location does. */
class ProbeLocationOptionsTest extends TestCase
{
    use RefreshDatabase;

    private const HIDDEN = 'fixture-hidden-value';

    private const FEATURES = ['Pharos-Probe-Features' => 'request'];

    private User $admin;

    private User $pageAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->pageAdmin = User::factory()->create(['role' => 'user']);
        $this->pageAdmin->statusPages()->attach(StatusPage::default()->id, ['role' => 'admin']);
    }

    /** @param array<string, mixed> $attributes */
    private function check(array $attributes = [], string $name = 'API'): Check
    {
        return Check::create($attributes + ['component_id' => Component::create(['name' => $name, 'source' => 'check'])->id, 'type' => 'http', 'target' => 'https://api.example.net/']);
    }

    private function location(User $owner, Check ...$checks): ProbeLocation
    {
        $location = ProbeLocation::create(['name' => 'Remote', 'owner_id' => $owner->id, 'token_hash' => hash('sha256', 'remote')]);
        $location->checks()->attach(array_map(fn (Check $check) => $check->id, $checks));

        return $location;
    }

    /** @return array<string, mixed>|null */
    private function job(array $headers = self::FEATURES): ?array
    {
        return $this->withToken('remote')->getJson('/api/v1/probe/jobs', $headers)->assertOk()->json('jobs.0');
    }

    /** @return array{request_headers: list<array<string, mixed>>} */
    private function header(User $by): array
    {
        return ['request_headers' => [['name' => 'Authorization', 'value' => self::HIDDEN, 'by' => $by->id]]];
    }

    public function test_a_check_without_options_is_handed_out_as_before_to_old_and_new(): void
    {
        $this->location($this->admin, $this->check());

        $this->assertSame(['id', 'type', 'target', 'timeout_seconds', 'expected_keyword', 'dns_type', 'dns_expected', 'allow_private'], array_keys($this->job([])));
    }

    public function test_a_new_location_gets_the_options(): void
    {
        $check = $this->check(['request_method' => 'POST', 'request_body' => 'x=1', 'request_content_type' => 'text/plain', 'accepted_codes' => '2xx,401'] + $this->header($this->admin));
        $this->location($this->admin, $check);

        $response = $this->withToken('remote')->getJson('/api/v1/probe/jobs', self::FEATURES)->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(['method' => 'POST', 'headers' => [['name' => 'Authorization', 'value' => self::HIDDEN]], 'body' => 'x=1', 'content_type' => 'text/plain', 'accepted_codes' => '2xx,401'], $response->json('jobs.0.request'));
    }

    public function test_an_older_location_never_gets_a_check_it_would_judge_wrongly_and_the_screen_says_why(): void
    {
        $plain = $this->check([], 'Plain');
        $with = $this->check(['accepted_codes' => '401'], 'Behind login');
        $this->location($this->admin, $with, $plain);

        $this->assertNotNull($this->job([]));
        $this->assertNull($this->job([]), 'only the plain check was handed out');
        $this->assertSame([$plain->id], ProbeJob::pluck('check_id')->all());

        $this->actingAs($this->admin)->get('/admin/locations')->assertOk()->assertSee('Not checked from here: this location needs Pharos 1.6 or later.');

        // It has no vote on this check, so the others decide, and nothing goes amber over it.
        $result = app(ProbeQuorum::class)->combine($with, new ProbeResult(true, 10));
        $this->assertTrue($result->ok);
        $this->assertFalse($result->inconclusive);

        // Once updated it gets the check, and then its vote is waited for again.
        $this->travel(2)->minutes();
        $this->assertNotNull($this->job());
        $this->assertTrue(app(ProbeQuorum::class)->combine($with->fresh(), new ProbeResult(true, 10))->inconclusive);
        $this->get('/admin/locations')->assertDontSee('Not checked from here');
    }

    public function test_a_location_that_never_called_yet_is_still_waited_for(): void
    {
        $check = $this->check(['accepted_codes' => '401']);
        $this->location($this->admin, $check);

        $this->assertTrue(app(ProbeQuorum::class)->combine($check, new ProbeResult(true, 10))->inconclusive);
    }

    /** The credential of a location reads the jobs, so it reads the values: a page admin must not get at one that way. */
    public function test_a_value_only_goes_to_a_location_of_an_installation_administrator_or_of_who_saved_it(): void
    {
        $check = $this->check($this->header($this->admin));
        $location = $this->location($this->pageAdmin, $check);

        $response = $this->withToken('remote')->getJson('/api/v1/probe/jobs', self::FEATURES)->assertOk()->assertDontSee(self::HIDDEN);
        $this->assertSame([], $response->json('jobs'));
        $this->actingAs($this->admin)->get('/admin/locations')->assertOk()->assertSee('Not checked from here')->assertDontSee(self::HIDDEN);

        // One value of someone else among their own is enough to withhold them all.
        $check->update(['request_headers' => [['name' => 'X-Own', 'value' => 'mine', 'by' => $this->pageAdmin->id], ...$this->header($this->admin)['request_headers']]]);
        $this->assertNull($this->job());

        $check->update($this->header($this->pageAdmin));
        $this->assertSame(self::HIDDEN, $this->job()['request']['headers'][0]['value']);

        $check->update($this->header($this->admin));
        $location->update(['owner_id' => $this->admin->id]);
        $this->travel(5)->minutes();
        $this->assertNotNull($this->job());
    }

    public function test_the_two_screens_refuse_what_would_never_run(): void
    {
        $check = $this->check($this->header($this->admin));

        // A page admin picks a check with values of someone else for a new location.
        $this->actingAs($this->pageAdmin)->post('/admin/locations', ['name' => 'Mine', 'checks' => [$check->id]])->assertSessionHasErrors('checks');
        $this->assertSame(0, ProbeLocation::count());
        $this->actingAs($this->admin)->post('/admin/locations', ['name' => 'Ours', 'checks' => [$check->id]])->assertSessionHasNoErrors();

        // Someone else saves a value on a check that a location of the page admin runs.
        ProbeLocation::query()->delete();
        $check->update(['request_headers' => null]);
        $this->location($this->pageAdmin, $check);
        $form = ['name' => 'API', 'status' => 1, 'source' => 'check', 'check_type' => 'http', 'check_target' => 'http://203.0.113.9/', 'header_names' => ['X-Key'], 'header_values' => ['mine']];
        $this->actingAs($this->admin)->put('/admin/components/'.$check->component_id, $form)->assertSessionHasErrors('header_names');
        $this->actingAs($this->pageAdmin)->put('/admin/components/'.$check->component_id, $form)->assertSessionHasNoErrors();
        $this->assertSame('mine', $check->fresh()->request_headers[0]['value']);
    }

    public function test_the_worker_says_what_it_can_and_runs_the_check_with_its_options(): void
    {
        config(['monitoring.probe_hub' => 'https://203.0.113.10', 'monitoring.probe_token' => str_repeat('x', 40)]);
        $job = ['id' => '550e8400-e29b-41d4-a716-446655440000', 'type' => 'http', 'target' => 'https://203.0.113.20/login', 'timeout_seconds' => 5, 'expected_keyword' => null, 'dns_type' => null, 'dns_expected' => null, 'allow_private' => false,
            'request' => ['method' => 'POST', 'headers' => [['name' => 'Authorization', 'value' => self::HIDDEN]], 'body' => 'x=1', 'content_type' => 'text/plain', 'accepted_codes' => '401']];
        Http::fake(['*/jobs' => Http::sequence()->push(['jobs' => [$job]])->push(['jobs' => []]), '*/results' => Http::response(['ok' => true]), 'https://203.0.113.20/login' => Http::response('', 401)]);

        $this->assertSame(0, Artisan::call('pharos:probe-remote'));

        $this->assertStringNotContainsString(self::HIDDEN, Artisan::output());
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/jobs') && in_array('request', explode(',', $request->header('Pharos-Probe-Features')[0] ?? ''), true));
        Http::assertSent(fn ($request) => $request->url() === 'https://203.0.113.20/login' && $request->method() === 'POST' && $request->body() === 'x=1' && $request->hasHeader('Authorization', self::HIDDEN) && $request->hasHeader('Content-Type', 'text/plain'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/results') && $request['ok'] === true && ! str_contains($request->body(), self::HIDDEN));
    }

    /** One check it cannot send is no reason to leave the others unmeasured. */
    public function test_the_worker_skips_options_it_cannot_send_and_goes_on(): void
    {
        config(['monitoring.probe_hub' => 'https://203.0.113.10', 'monitoring.probe_token' => str_repeat('x', 40)]);
        $job = ['id' => '550e8400-e29b-41d4-a716-446655440000', 'type' => 'http', 'target' => 'https://203.0.113.20/', 'timeout_seconds' => 5];
        $good = ['id' => '550e8400-e29b-41d4-a716-446655440001', 'target' => 'https://203.0.113.21/'] + $job;
        foreach ([['method' => 'DELETE'], ['headers' => [['name' => 'Host', 'value' => 'x']]], ['headers' => [['name' => 'X', 'value' => "a\r\nb"]]], ['accepted_codes' => 'all']] as $request) {
            Http::swap(new HttpFactory);
            Http::fake(['*/jobs' => Http::sequence()->push(['jobs' => [$job + ['request' => $request]]])->push(['jobs' => [$good]])->push(['jobs' => []]), '*' => Http::response('', 200)]);
            $this->assertSame(0, Artisan::call('pharos:probe-remote'), (string) json_encode($request));
            $this->assertStringContainsString('cannot send', Artisan::output());
            Http::assertNotSent(fn ($sent) => $sent->url() === $job['target']);
            Http::assertSent(fn ($sent) => str_ends_with($sent->url(), '/results') && $sent['job'] === $good['id']);
            Http::assertSentCount(5);
        }
    }

    public function test_a_check_with_options_and_an_older_location_stays_operational(): void
    {
        $check = $this->check(['accepted_codes' => '401', 'target' => 'https://203.0.113.20/']);
        $this->location($this->admin, $check)->update(['last_seen_at' => now()]);
        Http::fake(['*' => Http::response('', 401)]);

        app(CheckRunner::class)->runOne($check);

        $this->assertSame(ComponentStatus::Operational, $check->component->fresh()->status);
        $this->assertSame(1, CheckResult::count());
        $this->assertSame(0, ProbeSample::count());
    }
}
