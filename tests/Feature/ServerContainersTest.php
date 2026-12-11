<?php

namespace Tests\Feature;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\ServerContainer;
use App\Models\StatusPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Docker containers: the agent reports them all, a person ticks which become components. */
class ServerContainersTest extends TestCase
{
    use RefreshDatabase, ServerAgentHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  list<array<string, mixed>>  $containers */
    private function reportContainers(string $key, array $containers): void
    {
        $this->report($key, ['containers' => $containers])->assertNoContent();
    }

    /** @param  list<string>  $names */
    private function tick(Component $server, array $names, array $extra = []): void
    {
        $this->actingAs($this->admin())->put('/admin/components/'.$server->id.'/containers', ['containers' => $names] + $extra + [
            'container_group' => 'new', 'restart_limit' => 3, 'stopped_status' => 4,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function named(string $name): Component
    {
        return Component::where('name', $name)->firstOrFail();
    }

    public function test_a_reported_container_never_becomes_a_component_by_itself(): void
    {
        [$server, $key] = $this->server();
        $before = Component::count();

        $this->reportContainers($key, [$this->container('nginx'), $this->container('certbot', ['state' => 'exited', 'health' => 'none'])]);

        $this->assertSame($before, Component::count());
        $this->assertSame(['certbot', 'nginx'], ServerContainer::orderBy('name')->pluck('name')->all());
        $this->actingAs($this->admin())->get('/admin/components/'.$server->id.'/edit')->assertOk()
            ->assertSee('Containers on this server')
            ->assertSee('certbot:1.0', false)
            ->assertSee('Not shown');
    }

    public function test_a_ticked_container_becomes_a_component_in_the_containers_group(): void
    {
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx'), $this->container('redis')]);

        $this->tick($server, ['nginx']);

        $nginx = $this->named('nginx');
        $this->assertSame('Containers', $nginx->group->name);
        $this->assertSame('docker', $nginx->source);
        $this->assertSame(CheckType::Container, $nginx->check->type);
        $this->assertSame($nginx->id, ServerContainer::where('name', 'nginx')->value('component_id'));
        $this->assertNull(ServerContainer::where('name', 'redis')->value('component_id'));
        // A second tick reuses the group instead of making another one.
        $this->tick($server, ['nginx', 'redis']);
        $this->assertSame(1, ComponentGroup::where('name', 'Containers')->count());

        $this->reportContainers($key, [$this->container('nginx'), $this->container('redis')]);
        $this->assertSame(ComponentStatus::Operational, $nginx->fresh()->status);
        $this->actingAs($this->admin())->get('/admin/components')->assertOk()
            ->assertSee('Checked by Pharos · Docker', false)
            ->assertSee('On db-01');
    }

    public function test_restarting_and_unhealthy_are_degraded(): void
    {
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx'), $this->container('worker')]);
        $this->tick($server, ['nginx', 'worker']);

        $this->reportContainers($key, [$this->container('nginx', ['health' => 'unhealthy']), $this->container('worker', ['state' => 'restarting'])]);

        $this->assertSame(ComponentStatus::PerformanceIssues, $this->named('nginx')->status);
        $this->assertSame(ComponentStatus::PerformanceIssues, $this->named('worker')->status);
    }

    public function test_more_restarts_in_an_hour_than_the_limit_is_degraded(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('worker')]);
        $this->tick($server, ['worker']);

        foreach ([1, 2, 3] as $restarts) {
            Carbon::setTestNow(now()->addMinute());
            $this->reportContainers($key, [$this->container('worker', ['restarts' => $restarts])]);
        }
        $this->assertSame(ComponentStatus::Operational, $this->named('worker')->status);

        Carbon::setTestNow(now()->addMinute());
        $this->reportContainers($key, [$this->container('worker', ['restarts' => 4])]);
        $this->assertSame(ComponentStatus::PerformanceIssues, $this->named('worker')->status);

        // An hour later the restarts no longer count.
        Carbon::setTestNow(now()->addMinutes(61));
        $this->reportContainers($key, [$this->container('worker', ['restarts' => 4])]);
        $this->assertSame(ComponentStatus::Operational, $this->named('worker')->status);
    }

    public function test_a_stopped_or_gone_container_is_down_through_the_check_path(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx'), $this->container('redis')]);
        $this->tick($server, ['nginx', 'redis'], ['stopped_status' => 3]);

        foreach ([1, 2] as $minute) {
            Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00')->addMinutes($minute));
            $this->reportContainers($key, [$this->container('nginx', ['state' => 'exited', 'health' => 'none'])]);
        }

        $this->assertSame(ComponentStatus::PartialOutage, $this->named('nginx')->status);
        $this->assertSame(ComponentStatus::PartialOutage, $this->named('redis')->status);
        $this->assertSame(2, Incident::where('auto_resolve', true)->whereNull('resolved_at')->count());

        foreach ([3, 4, 5] as $minute) {
            Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00')->addMinutes($minute));
            $this->reportContainers($key, [$this->container('nginx'), $this->container('redis')]);
        }
        $this->assertSame(ComponentStatus::Operational, $this->named('nginx')->status);
        $this->assertSame(0, Incident::whereNull('resolved_at')->count());
    }

    public function test_a_report_without_the_container_list_keeps_the_last_state_until_docker_is_silent_too_long(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx')]);
        $this->tick($server, ['nginx']);

        // Docker too slow to answer: the agent sends its numbers without the list (as on 11 Dec).
        foreach ([1, 2, 3] as $minute) {
            Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00')->addMinutes($minute));
            $this->report($key)->assertNoContent();
        }
        $this->assertSame(ComponentStatus::Operational, $this->named('nginx')->status);
        $this->assertSame(0, Incident::whereNull('resolved_at')->count());

        // Past "No report for" (3 minutes) Docker counts as silent.
        foreach ([4, 5, 6] as $minute) {
            Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00')->addMinutes($minute));
            $this->report($key)->assertNoContent();
        }
        $this->assertSame(ComponentStatus::MajorOutage, $this->named('nginx')->status);
        $this->assertSame(['nginx stopped reporting'], Incident::whereNull('resolved_at')->pluck('name')->all());
        $this->assertSame(ComponentStatus::Operational, $server->fresh()->status);

        foreach ([7, 8, 9] as $minute) {
            Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00')->addMinutes($minute));
            $this->reportContainers($key, [$this->container('nginx')]);
        }
        $this->assertSame(ComponentStatus::Operational, $this->named('nginx')->status);
        $this->assertSame(0, Incident::whereNull('resolved_at')->count());
    }

    public function test_no_report_for_applies_to_the_containers_too(): void
    {
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx')]);
        $this->tick($server, ['nginx']);

        $this->put('/admin/components/'.$server->id, ['name' => 'db-01', 'status' => 1, 'source' => 'agent', 'enabled' => 1, 'silent_minutes' => 10])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(600, $this->named('nginx')->check->interval_seconds);
        $this->assertSame(600, $server->fresh()->check->interval_seconds);
    }

    public function test_containers_go_down_with_a_silent_server(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx')]);
        $this->tick($server, ['nginx']);

        foreach ([4, 5, 6] as $minute) {
            Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00')->addMinutes($minute));
            $this->artisan('pharos:check')->assertSuccessful();
        }

        $this->assertSame(ComponentStatus::MajorOutage, $this->named('nginx')->status);
        $this->assertSame(ComponentStatus::MajorOutage, $server->fresh()->status);
    }

    public function test_unticking_removes_the_component_and_closes_its_incident(): void
    {
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx')]);
        $this->tick($server, ['nginx']);
        $nginx = $this->named('nginx');
        foreach ([1, 2] as $_) {
            $this->reportContainers($key, [$this->container('nginx', ['state' => 'exited', 'health' => 'none'])]);
        }
        $incident = Incident::where('grouping_key', 'check:'.$nginx->id)->sole();

        $this->tick($server, []);

        $this->assertNull(Component::find($nginx->id));
        $this->assertNull(ServerContainer::where('name', 'nginx')->value('component_id'));
        $this->assertSame(IncidentStatus::Resolved, $incident->fresh()->status);
    }

    public function test_deleting_the_server_takes_its_containers_with_it(): void
    {
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx')]);
        $this->tick($server, ['nginx']);

        $this->actingAs($this->admin())->delete('/admin/components/'.$server->id)->assertRedirect();

        $this->assertSame(0, Component::count());
        $this->assertSame(0, ServerContainer::count());
        $this->report($key)->assertUnauthorized();
    }

    public function test_a_container_that_left_unticked_is_forgotten(): void
    {
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx'), $this->container('once')]);
        $this->tick($server, ['nginx']);

        $this->reportContainers($key, []);

        // The ticked one stays (it is down now); the other one leaves the list.
        $this->assertSame(['nginx'], ServerContainer::pluck('name')->all());
    }

    public function test_only_page_editors_may_tick(): void
    {
        [$server, $key] = $this->server();
        $this->reportContainers($key, [$this->container('nginx')]);
        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach(StatusPage::defaultId(), ['role' => 'viewer']);

        $this->actingAs($viewer)->put('/admin/components/'.$server->id.'/containers', ['containers' => ['nginx']])->assertForbidden();
        $this->assertNull(ServerContainer::where('name', 'nginx')->value('component_id'));
    }
}
