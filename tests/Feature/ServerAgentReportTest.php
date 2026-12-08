<?php

namespace Tests\Feature;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Models\AuditEntry;
use App\Models\CheckResult;
use App\Models\ServerAgent;
use App\Models\ServerSample;
use App\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The receiving end of the agent: one key per server, strict bounds, nothing echoed back. */
class ServerAgentReportTest extends TestCase
{
    use RefreshDatabase, ServerAgentHelpers;

    public function test_a_new_server_gets_its_own_key_stored_only_as_a_hash(): void
    {
        [$server, $key] = $this->server();

        $this->assertMatchesRegularExpression('/^pa_[A-Za-z0-9]{32}$/', $key);
        $row = DB::table('server_agents')->where('component_id', $server->id)->first();
        $this->assertSame(hash('sha256', $key), $row->key_hash);
        $this->assertStringNotContainsString($key, (string) json_encode($row));
        $this->assertStringNotContainsString(substr($key, 3), (string) json_encode(AuditEntry::all()->toArray()));
        $this->assertSame(CheckType::Agent, $server->check->type);
        $this->assertSame('agent', $server->source);

        $this->get('/admin/components/'.$server->id.'/edit')->assertOk()
            ->assertSee('curl -fsSL http://localhost/agent | sudo sh -s -- '.$key, false);
        // The key is in no audit line, in no form of it.
        foreach (AuditEntry::all() as $entry) {
            $this->assertStringNotContainsString($key, json_encode($entry->toArray()));
            $this->assertStringNotContainsString(hash('sha256', $key), json_encode($entry->toArray()));
        }
    }

    public function test_a_valid_report_is_stored_and_answered_with_no_content(): void
    {
        [$server, $key] = $this->server();

        $this->report($key, ['disks' => self::FULL_DISKS])->assertNoContent();

        $sample = ServerSample::where('component_id', $server->id)->sole();
        $this->assertSame(234, $sample->cpu);
        $this->assertSame(610, $sample->ram);
        // The fullest disk counts while no disk was chosen: / at 94%.
        $this->assertSame(940, $sample->disk);
        $this->assertSame(540, $sample->temp);
        $agent = $server->serverAgent->fresh();
        $this->assertSame('db-01', $agent->last['host']);
        $this->assertSame(8, $agent->last['cores']);
        $this->assertNotNull($agent->reported_at);
        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);
        $this->assertSame(1, CheckResult::where('component_id', $server->id)->where('ok', true)->count());
    }

    public function test_a_server_without_a_temperature_sensor_reports_none(): void
    {
        [$server, $key] = $this->server();

        $this->report($key, ['temp' => null])->assertNoContent();
        $payload = $this->payload();
        unset($payload['temp']);
        $this->withHeader('Authorization', 'Bearer '.$key)->postJson('/api/v1/agent/report', $payload)->assertNoContent();

        $this->assertSame([null, null], ServerSample::where('component_id', $server->id)->pluck('temp')->all());
    }

    public function test_an_unknown_missing_or_malformed_key_gets_401_and_nothing_else(): void
    {
        [$server] = $this->server();

        foreach (['pa_'.str_repeat('x', 32), 'nonsense', str_repeat('a', 5000)] as $wrong) {
            $response = $this->report($wrong)->assertUnauthorized();
            $this->assertSame('', $response->getContent());
        }
        $this->flushHeaders();
        $this->postJson('/api/v1/agent/report', $this->payload())->assertUnauthorized();

        $this->assertSame(0, ServerSample::count());
        $this->assertNull($server->serverAgent->fresh()->reported_at);
    }

    public function test_a_report_while_another_of_the_same_server_is_stored_waits_its_turn(): void
    {
        [$server, $key] = $this->server();
        $busy = Cache::lock('pharos-agent-report:'.$server->serverAgent->id, 30);
        $this->assertTrue($busy->get());

        $this->report($key)->assertStatus(429)->assertHeader('Retry-After');
        $this->assertSame(0, ServerSample::count());

        $busy->release();
        $this->report($key)->assertNoContent();
        $this->assertSame(1, ServerSample::count());
    }

    public function test_a_private_default_page_still_serves_the_agent_and_takes_its_reports(): void
    {
        [, $key] = $this->server();
        StatusPage::default()->forceFill(['is_private' => true, 'private_password' => 'correct horse battery'])->save();
        auth()->logout();

        $this->get('/agent')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $this->report($key)->assertNoContent();
        $this->assertSame(1, ServerSample::count());
    }

    public function test_a_renewed_key_stops_the_old_one(): void
    {
        [$server, $old] = $this->server();
        $this->report($old)->assertNoContent();

        $this->actingAs($this->admin())->post('/admin/components/'.$server->id.'/agent-key')->assertRedirect();
        $new = $this->shownKey();

        $this->assertNotSame($old, $new);
        $this->report($old)->assertUnauthorized();
        $this->report($new)->assertNoContent();
        $this->assertStringNotContainsString($new, (string) json_encode(AuditEntry::all()->toArray()));
        $this->assertTrue(AuditEntry::where('action', 'server_agent.key_renewed')->exists());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badReports(): array
    {
        $disk = ['mount' => '/', 'total' => 100, 'used' => 10];

        return [
            'unknown version' => [['v' => 2]],
            'cpu above 100' => [['cpu' => 100.1]],
            'cpu below 0' => [['cpu' => -1]],
            'cpu as text' => [['cpu' => 'high']],
            'no cores' => [['cores' => 0]],
            'too many cores' => [['cores' => 4097]],
            'host with a space' => [['host' => 'db 01']],
            'host too long' => [['host' => str_repeat('a', 254)]],
            'os with a control character' => [['os' => "Ubuntu\n24.04"]],
            'os too long' => [['os' => str_repeat('a', 121)]],
            'memory used above total' => [['mem' => ['total' => 100, 'used' => 101]]],
            'memory without total' => [['mem' => ['used' => 1]]],
            'memory beyond an exbibyte' => [['mem' => ['total' => 2 ** 60 + 1, 'used' => 1]]],
            'no disks key' => [['disks' => null]],
            'thirty three disks' => [['disks' => array_fill(0, 33, $disk)]],
            'relative mount' => [['disks' => [['mount' => 'var', 'total' => 100, 'used' => 1]]]],
            'disk used above total' => [['disks' => [['mount' => '/', 'total' => 100, 'used' => 101]]]],
            'mount too long' => [['disks' => [['mount' => '/'.str_repeat('a', 255), 'total' => 100, 'used' => 1]]]],
            'temperature too hot' => [['temp' => 151]],
            'temperature too cold' => [['temp' => -51]],
            'uptime negative' => [['uptime' => -5]],
        ];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('badReports')]
    public function test_each_bound_is_enforced_and_nothing_is_stored(array $override): void
    {
        [$server, $key] = $this->server();

        $this->report($key, $override)->assertStatus(422);

        $this->assertSame(0, ServerSample::count());
        $this->assertNull($server->serverAgent->fresh()->reported_at);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badContainers(): array
    {
        return [
            'name with a space' => [['name' => 'my app']],
            'name too long' => [['name' => str_repeat('a', 129)]],
            'unknown state' => [['state' => 'sleeping']],
            'unknown health' => [['health' => 'great']],
            'negative restarts' => [['restarts' => -1]],
            'image with a space' => [['image' => 'nginx latest']],
            'cpu beyond every core' => [['cpu' => 800.1]],
            'memory as text' => [['mem' => 'lots']],
        ];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('badContainers')]
    public function test_each_container_bound_is_enforced(array $override): void
    {
        [, $key] = $this->server();

        $this->report($key, ['containers' => [$this->container('nginx', $override)]])->assertStatus(422);
        $this->assertSame(0, DB::table('server_containers')->count());
    }

    public function test_at_most_two_hundred_containers(): void
    {
        [, $key] = $this->server();
        $many = array_map(fn (int $i) => $this->container('app-'.$i), range(1, 201));

        $this->report($key, ['containers' => $many])->assertStatus(422);
        $this->report($key, ['containers' => array_slice($many, 0, 200)])->assertNoContent();
        $this->assertSame(200, DB::table('server_containers')->count());
    }

    public function test_a_refused_report_echoes_nothing_back(): void
    {
        [, $key] = $this->server();

        $response = $this->report($key, ['host' => '<script>alert(1)</script>', 'cpu' => 'evil-value-123'])->assertStatus(422);

        $this->assertStringNotContainsString('script', $response->getContent());
        $this->assertStringNotContainsString('evil-value-123', $response->getContent());
        $this->assertStringNotContainsString('host', $response->getContent());
    }

    public function test_a_body_above_the_limit_is_refused_before_it_is_read(): void
    {
        [, $key] = $this->server();
        $huge = $this->payload(['os' => str_repeat('a', 140000)]);

        $this->withHeader('Authorization', 'Bearer '.$key)
            ->call('POST', '/api/v1/agent/report', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$key], json_encode($huge))
            ->assertStatus(413);
        $this->assertSame(0, ServerSample::count());
    }

    public function test_reports_are_rate_limited_per_key(): void
    {
        [, $first] = $this->server();
        [, $second] = $this->server('mx-01');

        for ($i = 0; $i < 6; $i++) {
            $this->report($first)->assertNoContent();
        }
        $this->report($first)->assertStatus(429);
        // Another server is not held up by the first one.
        $this->report($second)->assertNoContent();

        $this->travel(61)->seconds();
        $this->report($first)->assertNoContent();
    }

    public function test_a_server_on_an_archived_page_is_refused(): void
    {
        [$server, $key] = $this->server();
        StatusPage::whereKey($server->status_page_id)->update(['archived_at' => now()]);

        $this->report($key)->assertForbidden();
        $this->assertSame(0, ServerSample::count());
    }

    public function test_a_server_of_a_second_page_reports_into_that_page(): void
    {
        $page = StatusPage::create(['name' => 'Second', 'slug' => 'second']);
        $this->actingAs($this->admin())->post('/admin/pages/'.$page->id.'/components', [
            'name' => 'web-02', 'status' => 1, 'source' => 'agent', 'enabled' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $agent = ServerAgent::sole();

        $this->report($this->shownKey())->assertNoContent();

        $this->assertSame($page->id, DB::table('components')->where('id', $agent->component_id)->value('status_page_id'));
        $this->assertSame(1, ServerSample::where('component_id', $agent->component_id)->count());
    }
}
