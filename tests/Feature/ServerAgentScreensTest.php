<?php

namespace Tests\Feature;

use App\Models\Component;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** What the admin and the public page show of a server. */
class ServerAgentScreensTest extends TestCase
{
    use RefreshDatabase, ServerAgentHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_numbers_stay_off_the_public_page_unless_switched_on(): void
    {
        [$server, $key] = $this->server();
        $this->report($key, ['disks' => self::FULL_DISKS])->assertNoContent();
        auth()->logout();

        $this->get('/')->assertOk()->assertSee('db-01')->assertDontSee('desc mx', false);

        // Disk and temperature under the name, CPU and RAM in the key of the 24 hour chart beside it.
        $server->serverAgent->update(['show_numbers' => true]);
        $this->get('/')->assertOk()->assertSeeInOrder(['db-01', 'Disk', '94%', 'Temp', '54°C', 'Last 24 hours', 'sl-svg', 'CPU', '23%', 'RAM', '61%'], false);
    }

    public function test_the_edit_screen_shows_limits_and_the_server_chart(): void
    {
        Carbon::setTestNow('2026-12-08 12:00:00');
        [$server, $key] = $this->server();
        $this->report($key)->assertNoContent();

        $this->get('/admin/components/'.$server->id.'/edit')->assertOk()
            ->assertSee('Agent on this server')
            ->assertSee('Last report')
            ->assertSee('Ubuntu 24.04.1 LTS')
            ->assertSee('Degraded above')
            ->assertSee('Too high for (minutes)')
            ->assertSee('No report for (minutes)')
            ->assertSee('Show the numbers on the public page')
            ->assertSee('/var/lib/mysql')
            ->assertSee('id="server-chart"', false);

        $this->get('/admin/components/'.$server->id.'/edit?measure=disk&range=7d')->assertOk()
            ->assertSee('Disk use per hour')
            ->assertSee('DEGRADED ABOVE 90%');
    }

    public function test_a_new_server_lands_on_its_edit_screen_with_the_line(): void
    {
        $this->actingAs($this->admin())->post('/admin/components', [
            'name' => 'mx-01', 'status' => 1, 'source' => 'agent', 'enabled' => 1,
        ])->assertRedirect('/admin/components/'.Component::where('name', 'mx-01')->value('id').'/edit');
    }

    public function test_the_line_with_the_key_is_shown_once(): void
    {
        [$server, $key] = $this->server();
        $edit = '/admin/components/'.$server->id.'/edit';

        $this->get($edit)->assertOk()->assertSee($key)->assertSee('Copy the line now');
        $this->get($edit)->assertOk()->assertDontSee($key)->assertSee('Make a new key to get a new line');

        $this->post('/admin/components/'.$server->id.'/agent-key')->assertRedirect();
        $new = $this->shownKey();
        $this->get($edit)->assertOk()->assertSee($new)->assertDontSee($key);
        $this->get($edit)->assertOk()->assertDontSee($new);
    }

    public function test_switching_a_component_to_the_agent_lands_on_the_line(): void
    {
        $this->actingAs($this->admin())->post('/admin/components', [
            'name' => 'mx-02', 'status' => 1, 'source' => 'manual', 'enabled' => 1,
        ])->assertRedirect();
        $component = Component::where('name', 'mx-02')->firstOrFail();

        $this->put('/admin/components/'.$component->id, [
            'name' => 'mx-02', 'status' => 1, 'source' => 'agent', 'enabled' => 1,
        ])->assertRedirect('/admin/components/'.$component->id.'/edit');

        $this->get('/admin/components/'.$component->id.'/edit')->assertSee($this->shownKey());
    }

    public function test_the_limits_are_bounded(): void
    {
        [$server] = $this->server();

        $this->put('/admin/components/'.$server->id, [
            'name' => 'db-01', 'status' => 1, 'source' => 'agent', 'enabled' => 1,
            'cpu_degraded' => 101, 'temp_outage' => 500, 'too_high_minutes' => 0, 'silent_minutes' => 2000,
        ])->assertSessionHasErrors(['cpu_degraded', 'temp_outage', 'too_high_minutes', 'silent_minutes']);
    }

    public function test_leaving_the_agent_source_revokes_the_key(): void
    {
        [$server, $key] = $this->server();

        $this->put('/admin/components/'.$server->id, [
            'name' => 'db-01', 'status' => 1, 'source' => 'manual', 'enabled' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNull($server->fresh()->serverAgent);
        $this->report($key)->assertUnauthorized();
    }
}
