<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Models\ApiToken;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\IncidentTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;

    protected Component $component;

    protected function setUp(): void
    {
        parent::setUp();

        [, $this->token] = ApiToken::issue('tests');

        $group = ComponentGroup::create(['name' => 'Shared hosting']);
        $this->component = Component::create([
            'component_group_id' => $group->id,
            'name' => 'web-06',
            'status' => ComponentStatus::Operational,
        ]);
    }

    public function test_components_are_public_and_use_the_cachet_envelope(): void
    {
        $this->getJson('/api/v1/components')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.name', 'web-06')
            ->assertJsonPath('data.0.status', 1)
            ->assertJsonPath('data.0.status_name', 'Operational');
    }

    public function test_the_public_feed_hides_what_the_page_hides(): void
    {
        $hiddenGroup = ComponentGroup::create(['name' => 'Internal', 'visible' => false]);
        Component::create(['component_group_id' => $hiddenGroup->id, 'name' => 'backup-host', 'status' => ComponentStatus::Operational]);
        $disabled = Component::create(['name' => 'retired-box', 'status' => ComponentStatus::Operational, 'enabled' => false]);

        $this->getJson('/api/v1/components')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonMissing(['name' => 'backup-host'])
            ->assertJsonMissing(['name' => 'retired-box']);

        $this->getJson('/api/v1/components/'.$disabled->id)->assertNotFound();

        // Writes by id still reach a hidden component: a Cachet script may keep
        // updating something the page no longer shows.
        $this->withToken($this->token)
            ->postJson('/api/v1/components/'.$disabled->id, ['status' => 4])
            ->assertOk();
    }

    public function test_a_token_holder_sees_internal_incidents_in_the_feed(): void
    {
        // Integrations that open internal incidents (a monitor for a hidden
        // service) must be able to find them again to resolve them.
        Incident::create(['name' => 'Hidden box down', 'status' => IncidentStatus::Investigating, 'visibility' => 'internal', 'occurred_at' => now()]);

        $this->getJson('/api/v1/incidents')->assertOk()->assertJsonMissing(['name' => 'Hidden box down']);

        $this->withToken($this->token)->getJson('/api/v1/incidents')
            ->assertOk()->assertJsonFragment(['name' => 'Hidden box down']);

        $this->withToken('not-a-real-token')->getJson('/api/v1/incidents')
            ->assertOk()->assertJsonMissing(['name' => 'Hidden box down']);
    }

    public function test_writing_requires_a_token(): void
    {
        $this->putJson("/api/v1/components/{$this->component->id}", ['status' => 4])
            ->assertStatus(401);
    }

    public function test_an_invalid_token_is_rejected(): void
    {
        $this->withHeader('Authorization', 'Bearer not-a-real-token')
            ->putJson("/api/v1/components/{$this->component->id}", ['status' => 4])
            ->assertStatus(401);
    }

    public function test_a_bearer_token_can_set_component_status(): void
    {
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->putJson("/api/v1/components/{$this->component->id}", ['status' => 4])
            ->assertOk()
            ->assertJsonPath('data.status_name', 'Major outage');

        $this->assertSame(ComponentStatus::MajorOutage, $this->component->fresh()->status);
    }

    public function test_the_cachet_token_header_still_works(): void
    {
        // Existing n8n workflows and scripts must not need changing.
        $this->withHeader('X-Cachet-Token', $this->token)
            ->postJson("/api/v1/components/{$this->component->id}", ['status' => 3])
            ->assertOk()
            ->assertJsonPath('data.status_name', 'Partial outage');
    }

    public function test_an_incident_can_touch_several_components_at_once(): void
    {
        $second = Component::create(['name' => 'web-08', 'status' => ComponentStatus::Operational]);

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson('/api/v1/incidents', [
                'name' => 'Hypervisor downtime',
                'status' => 'investigating',
                'impact' => 'critical',
                'message' => 'One of our hypervisors stopped responding.',
                'components' => [
                    $this->component->id => 'major_outage',
                    $second->id => 'degraded',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.impact', 'critical')
            ->assertJsonCount(2, 'data.components');

        $this->assertSame(ComponentStatus::MajorOutage, $this->component->fresh()->status);
        $this->assertSame(ComponentStatus::PerformanceIssues, $second->fresh()->status);
    }

    public function test_a_template_fills_in_title_and_message(): void
    {
        IncidentTemplate::create([
            'name' => 'Server unreachable',
            'slug' => 'server-unreachable',
            'title_template' => '{{server}} unreachable',
            'body_template' => 'We identified an outage on {{server}}, starting at {{started_at}}.',
        ]);

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson('/api/v1/incidents', [
                'template' => 'server-unreachable',
                'vars' => ['server' => 'web-06.example.net', 'started_at' => '16:50'],
                'status' => 'investigating',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'web-06.example.net unreachable')
            ->assertJsonPath('data.updates.0.message', 'We identified an outage on web-06.example.net, starting at 16:50.');
    }

    public function test_an_incident_cannot_start_in_the_future(): void
    {
        $post = fn (string $startedAt) => $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/v1/incidents', [
            'name' => 'Planned work', 'status' => 'investigating', 'message' => 'Later on.', 'occurred_at' => $startedAt,
        ]);

        $post(now()->addDays(12)->toIso8601String())
            ->assertStatus(422)
            ->assertJsonPath('errors.occurred_at.0', 'An incident cannot start in the future: it goes live and reaches subscribers at once. For planned work, schedule maintenance instead.');
        $post(now()->addMinutes(30)->toIso8601String())->assertStatus(422);
        $this->assertSame(0, Incident::count());

        $post(now()->addMinutes(2)->toIso8601String())->assertCreated();
        // Now, written in a zone ahead of UTC: the offset counts, not the wall clock.
        $post(now()->setTimezone('Asia/Tokyo')->toIso8601String())->assertCreated();
        $post(now()->subDay()->toIso8601String())->assertCreated();
    }

    /** A variable left out published "SMTP is down for {{ who }}" and mailed it to every subscriber. */
    public function test_a_template_with_a_variable_left_out_is_refused_and_names_it(): void
    {
        IncidentTemplate::create([
            'name' => 'Mail down', 'slug' => 'mail-down',
            'title_template' => '{{ component }} is down for {{ who }}',
            'body_template' => 'Mail on {{component}} waits for {{ who }} until {{ until }}.',
        ]);
        $post = fn (array $body) => $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson('/api/v1/incidents', $body + ['template' => 'mail-down', 'status' => 'investigating']);

        $post(['vars' => ['component' => 'SMTP']])
            ->assertStatus(422)
            ->assertJsonPath('errors.vars.0', 'The template still needs values in vars for: who, until.');
        // A title of its own leaves only the message to the template.
        $post(['name' => 'SMTP is down', 'vars' => ['component' => 'SMTP', 'who' => 'everyone']])
            ->assertStatus(422)
            ->assertJsonPath('errors.vars.0', 'The template still needs values in vars for: until.');
        $this->assertSame(0, Incident::count());

        $post(['vars' => ['component' => 'SMTP', 'who' => 'everyone', 'until' => '18:00']])
            ->assertCreated()
            ->assertJsonPath('data.name', 'SMTP is down for everyone')
            ->assertJsonPath('data.updates.0.message', 'Mail on SMTP waits for everyone until 18:00.');
    }

    public function test_an_unknown_status_is_refused_with_a_helpful_message(): void
    {
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson('/api/v1/incidents', [
                'name' => 'Something',
                'status' => 'exploded',
                'message' => 'x',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'Unknown status. Use investigating, identified, watching or resolved, or 1-4.');
    }

    public function test_adding_an_update_moves_the_incident_forward(): void
    {
        $incident = Incident::create([
            'name' => 'Outbound email delayed',
            'status' => IncidentStatus::Investigating,
            'occurred_at' => now(),
        ]);

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson("/api/v1/incidents/{$incident->id}/updates", [
                'status' => 'resolved',
                'message' => 'Queue is empty again.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status_name', 'Resolved');

        $this->assertNotNull($incident->fresh()->resolved_at);
    }

    public function test_a_resolved_update_keeps_a_component_that_another_open_incident_still_affects(): void
    {
        $this->component->update(['status' => ComponentStatus::MajorOutage]);
        $second = Component::create(['name' => 'web-08', 'status' => ComponentStatus::MajorOutage]);
        $closing = Incident::create(['name' => 'Rack power', 'status' => IncidentStatus::Investigating, 'occurred_at' => now()]);
        $closing->components()->attach([$this->component->id => ['status' => 4], $second->id => ['status' => 4]]);
        Incident::create(['name' => 'web-06 disk', 'status' => IncidentStatus::Identified, 'occurred_at' => now()])
            ->components()->attach($this->component->id, ['status' => ComponentStatus::PartialOutage->value]);

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson("/api/v1/incidents/{$closing->id}/updates", ['status' => 'resolved', 'message' => 'Power is back.'])
            ->assertOk();

        $this->assertSame(ComponentStatus::PartialOutage, $this->component->fresh()->status);
        $this->assertSame(ComponentStatus::Operational, $second->fresh()->status);
    }

    public function test_a_status_sent_with_the_resolved_update_still_wins(): void
    {
        $closing = Incident::create(['name' => 'Rack power', 'status' => IncidentStatus::Investigating, 'occurred_at' => now()]);
        $closing->components()->attach($this->component->id, ['status' => 4]);
        Incident::create(['name' => 'web-06 disk', 'status' => IncidentStatus::Identified, 'occurred_at' => now()])
            ->components()->attach($this->component->id, ['status' => ComponentStatus::PartialOutage->value]);

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson("/api/v1/incidents/{$closing->id}/updates", ['status' => 'resolved', 'message' => 'Back.', 'components' => [$this->component->id => 'degraded']])
            ->assertOk();

        $this->assertSame(ComponentStatus::PerformanceIssues, $this->component->fresh()->status);
    }

    public function test_internal_incidents_stay_out_of_the_public_feed(): void
    {
        Incident::create([
            'name' => 'Internal note',
            'status' => IncidentStatus::Investigating,
            'visibility' => 'internal',
            'occurred_at' => now(),
        ]);

        $this->getJson('/api/v1/incidents')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_api_still_accepts_the_retired_authenticated_visibility(): void
    {
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson('/api/v1/incidents', [
                'name' => 'Legacy client',
                'status' => 'investigating',
                'message' => 'x',
                'visibility' => 'authenticated',
            ])
            ->assertCreated()
            ->assertJsonPath('data.visibility', 'authenticated');

        User::factory()->create();
        $this->flushHeaders();
        $this->getJson('/api/v1/incidents')->assertOk()->assertJsonCount(0, 'data');
        $this->get('/')->assertOk()->assertDontSee('Legacy client');
    }

    public function test_api_messages_are_bounded_at_twenty_thousand_characters(): void
    {
        $this->withHeader('Authorization', "Bearer {$this->token}");
        $incident = fn (int $length) => $this->postJson('/api/v1/incidents', [
            'name' => 'Long', 'status' => 'investigating', 'message' => str_repeat('a', $length),
        ]);

        $incident(20001)->assertStatus(422)->assertJsonValidationErrors('message');
        $incident(20000)->assertCreated();

        $id = Incident::firstOrFail()->id;
        $update = fn (int $length) => $this->postJson("/api/v1/incidents/{$id}/updates", [
            'status' => 'identified', 'message' => str_repeat('a', $length),
        ]);

        $update(20001)->assertStatus(422)->assertJsonValidationErrors('message');
        $update(20000)->assertOk();
    }

    public function test_using_a_token_records_when_it_was_last_used(): void
    {
        $token = ApiToken::findByPlaintext($this->token);
        $this->assertNull($token->last_used_at);

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->putJson("/api/v1/components/{$this->component->id}", ['status' => 1]);

        $this->assertNotNull($token->fresh()->last_used_at);
    }

    public function test_a_cachet_script_may_send_the_numeric_status(): void
    {
        // Cachet 2.x posts status as 1-4. Our enum uses those very values, so
        // refusing them breaks the compatibility the routes promise.
        $this->withToken($this->token)->postJson('/api/v1/incidents', [
            'name' => 'Packet loss',
            'message' => 'Looking into it',
            'status' => 1,
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 1);
    }

    public function test_a_cachet_script_may_send_the_numeric_status_on_an_update(): void
    {
        $incident = Incident::create([
            'name' => 'Packet loss',
            'status' => IncidentStatus::Investigating,
            'occurred_at' => now(),
        ]);

        $this->withToken($this->token)
            ->postJson("/api/v1/incidents/{$incident->id}/updates", [
                'status' => 2,
                'message' => 'Found it',
            ])
            ->assertOk();

        $this->assertSame(IncidentStatus::Identified, $incident->fresh()->status);
    }

    public function test_a_cachet_script_may_attach_a_component_by_the_flat_fields(): void
    {
        // Cachet 2.x has no components map; it takes component_id + component_status.
        $this->withToken($this->token)->postJson('/api/v1/incidents', [
            'name' => 'Disk pressure',
            'message' => 'Cleaning up',
            'status' => 'investigating',
            'component_id' => $this->component->id,
            'component_status' => 3,
        ])->assertCreated();

        $this->assertSame(ComponentStatus::PartialOutage, $this->component->fresh()->status);
    }

    public function test_incidents_use_the_same_envelope_as_components(): void
    {
        Incident::create([
            'name' => 'Packet loss',
            'status' => IncidentStatus::Investigating,
            'occurred_at' => now(),
        ]);

        $this->getJson('/api/v1/incidents')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 1);
    }

    // ---------- limits and ordering ----------

    public function test_writes_are_rate_limited_per_minute(): void
    {
        // 60 a minute is far above any sane integration and far below a brute force.
        for ($i = 0; $i < 60; $i++) {
            $this->withHeader('Authorization', "Bearer {$this->token}")
                ->putJson("/api/v1/components/{$this->component->id}", ['status' => 1])
                ->assertOk();
        }

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->putJson("/api/v1/components/{$this->component->id}", ['status' => 1])
            ->assertStatus(429);
    }

    public function test_heartbeats_have_their_own_looser_limit(): void
    {
        // A job pings once a minute at most; many jobs behind one NAT add up, so
        // the bucket is separate from the writes and twice the size.
        for ($i = 0; $i < 120; $i++) {
            $this->postJson('/api/v1/heartbeat/no-such-token')->assertNotFound();
        }

        $this->postJson('/api/v1/heartbeat/no-such-token')->assertStatus(429);

        // The writes still have their own full budget.
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->putJson("/api/v1/components/{$this->component->id}", ['status' => 1])
            ->assertOk();
    }

    public function test_a_missing_token_is_refused_before_the_incident_is_looked_up(): void
    {
        // Binding ran before the token check, so a 404 told a stranger which ids exist.
        $this->postJson('/api/v1/incidents/999999/updates', ['status' => 2, 'message' => 'x'])
            ->assertStatus(401);
    }
}
