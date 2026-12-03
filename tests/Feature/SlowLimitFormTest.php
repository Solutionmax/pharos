<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Models\CheckResult;
use App\Models\Component;
use App\Models\Incident;
use App\Models\StatusPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The slow limit on the component form: what is saved, what is refused, and what the chart draws. */
class SlowLimitFormTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
    }

    protected function url(string $path = ''): string
    {
        return '/admin/pages/'.StatusPage::default()->id.'/components'.$path;
    }

    /** @param array<string, mixed> $with */
    protected function form(array $with = []): array
    {
        return $with + ['name' => 'web-03', 'status' => 1, 'source' => 'check', 'check_type' => 'http', 'check_target' => 'https://web-03.example.net/', 'check_interval' => 60, 'enabled' => 1];
    }

    /** @param array<string, mixed> $with */
    protected function saved(array $with = []): Component
    {
        $this->actingAs($this->admin)->post($this->url(), $this->form($with))->assertSessionHasNoErrors();

        return Component::where('name', 'web-03')->sole();
    }

    protected function openSlowIncident(Component $component): Incident
    {
        return Incident::create([
            'name' => 'web-03 is responding slowly', 'status' => IncidentStatus::Investigating, 'impact' => 'minor', 'source' => 'check',
            'auto_resolve' => true, 'grouping_key' => 'slow:'.$component->id, 'occurred_at' => now()->subMinutes(10),
        ]);
    }

    public function test_the_limit_the_count_and_the_status_are_saved_on_the_check(): void
    {
        $check = $this->saved(['slow_ms' => 1500, 'slow_runs' => 4, 'slow_status' => 3])->check;

        $this->assertSame(1500, $check->slow_ms);
        $this->assertSame(4, $check->slow_runs);
        $this->assertSame(ComponentStatus::PartialOutage, $check->slow_status);
    }

    public function test_an_empty_limit_means_no_limit(): void
    {
        $check = $this->saved(['slow_ms' => '', 'slow_runs' => '', 'slow_status' => ''])->check;

        $this->assertNull($check->slow_ms);
        $this->assertSame(3, $check->slow_runs);
        $this->assertSame(ComponentStatus::PerformanceIssues, $check->slow_status);
    }

    public function test_a_limit_at_or_past_the_timeout_is_refused_because_it_could_never_be_reached(): void
    {
        $this->actingAs($this->admin)->post($this->url(), $this->form(['slow_ms' => 10000]))->assertSessionHasErrors('slow_ms');
        $this->assertSame(0, Component::count());
    }

    public function test_slow_can_only_show_degraded_or_partial_outage(): void
    {
        $this->actingAs($this->admin)->post($this->url(), $this->form(['slow_ms' => 1500, 'slow_status' => 4]))->assertSessionHasErrors('slow_status');
    }

    public function test_a_dns_check_keeps_no_limit(): void
    {
        $check = $this->saved(['check_type' => 'dns', 'check_target' => 'example.net', 'dns_type' => 'A', 'dns_expected' => '192.0.2.1', 'slow_ms' => 1500])->check;

        $this->assertNull($check->slow_ms);
    }

    public function test_taking_the_limit_away_closes_the_slow_incident_it_opened(): void
    {
        $component = $this->saved(['slow_ms' => 1500]);
        $incident = $this->openSlowIncident($component);

        $this->actingAs($this->admin)->put($this->url('/'.$component->id), $this->form(['slow_ms' => '']))->assertSessionHasNoErrors();

        $this->assertSame(IncidentStatus::Resolved, $incident->fresh()->status);
        $this->assertSame('Closed because the slow limit was removed. This incident could not resolve itself any more.', $incident->updates()->sole()->message);
    }

    public function test_keeping_the_limit_keeps_the_slow_incident_open(): void
    {
        $component = $this->saved(['slow_ms' => 1500]);
        $incident = $this->openSlowIncident($component);

        $this->actingAs($this->admin)->put($this->url('/'.$component->id), $this->form(['slow_ms' => 2000]))->assertSessionHasNoErrors();

        $this->assertNull($incident->fresh()->resolved_at);
    }

    public function test_deleting_the_component_closes_its_slow_incident(): void
    {
        $component = $this->saved(['slow_ms' => 1500]);
        $incident = $this->openSlowIncident($component);

        $this->actingAs($this->admin)->delete($this->url('/'.$component->id));

        $this->assertSame(IncidentStatus::Resolved, $incident->fresh()->status);
    }

    public function test_the_form_offers_the_three_fields_and_shows_what_was_saved(): void
    {
        $component = $this->saved(['slow_ms' => 1500, 'slow_runs' => 4, 'slow_status' => 3]);

        $this->actingAs($this->admin)->get($this->url('/'.$component->id.'/edit'))->assertOk()
            ->assertSee('Slow above (ms)')->assertSee('Slow checks in a row')->assertSee('Then show')
            ->assertSee('name="slow_ms" type="number" min="1" max="9999" value="1500"', false)
            ->assertSee('name="slow_runs" type="number" min="1" max="20" value="4"', false)
            ->assertSee('<option value="3" selected>Partial outage</option>', false);
    }

    public function test_the_chart_draws_the_limit_as_a_dashed_line_and_names_it(): void
    {
        $component = $this->saved(['slow_ms' => 1500]);
        foreach ([300, 1800, 1900] as $i => $ms) {
            CheckResult::create(['component_id' => $component->id, 'ok' => true, 'latency_ms' => $ms, 'checked_at' => now()->subMinutes(30 - 10 * $i)]);
        }

        $this->actingAs($this->admin)->get($this->url('/'.$component->id.'/edit'))->assertOk()
            ->assertSee('stroke-dasharray="4 4"', false)
            ->assertSee('SLOW ABOVE 1500 MS')
            ->assertSee('Slow limit: 1500 ms');
    }

    public function test_the_chart_has_no_limit_line_without_a_limit(): void
    {
        $component = $this->saved();
        CheckResult::create(['component_id' => $component->id, 'ok' => true, 'latency_ms' => 300, 'checked_at' => now()->subMinutes(10)]);

        $this->actingAs($this->admin)->get($this->url('/'.$component->id.'/edit'))->assertOk()
            ->assertDontSee('stroke-dasharray', false);
    }
}
