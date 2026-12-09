<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Models\AuditEntry;
use App\Models\Component;
use App\Models\Incident;
use App\Models\Subscriber;
use App\Models\SubscriberNotification;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * An incident logged after the fact was resolved "now", so the history said it lasted
 * the days since it began, and every subscriber got a mail about something long over.
 */
class IncidentLoggedAfterwardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', 'UTC'));
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        Subscriber::create(['email' => 'ann@example.net', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
        WebhookEndpoint::create(['label' => 'Team chat', 'url' => 'https://203.0.113.10/hook', 'format' => 'slack', 'enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function log(array $extra = []): TestResponse
    {
        return $this->post('/admin/incidents', $extra + [
            'name' => 'Card payments failed at checkout', 'message' => 'A certificate ran out. It was renewed at 13:20.',
            'status' => IncidentStatus::Resolved->value, 'impact' => 'major', 'visibility' => 'public',
            'occurred_at' => '2026-12-05T10:00', 'resolved_at' => '2026-12-05T13:20',
        ]);
    }

    public function test_a_resolved_incident_keeps_the_time_it_ended(): void
    {
        $this->log()->assertSessionHasNoErrors()->assertRedirect('/admin/incidents');

        $incident = Incident::firstOrFail();
        $this->assertSame('2026-12-05 13:20', $incident->resolved_at->utc()->format('Y-m-d H:i'));
        $this->assertSame(200, (int) $incident->occurred_at->diffInMinutes($incident->resolved_at));
        $this->assertSame('2026-12-05 13:20', $incident->updates()->firstOrFail()->created_at->utc()->format('Y-m-d H:i'), 'the update carries the end time too');
    }

    public function test_without_an_end_time_a_resolved_incident_ends_now(): void
    {
        $this->log(['resolved_at' => ''])->assertSessionHasNoErrors();

        $this->assertSame('2026-12-09 12:00', Incident::firstOrFail()->resolved_at->utc()->format('Y-m-d H:i'));
    }

    public function test_log_only_reaches_no_subscriber_and_no_destination(): void
    {
        $this->log(['quiet' => '1'])->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Incident "Card payments failed at checkout" logged. Nobody was notified.');

        $this->assertSame(1, Incident::count());
        $this->assertSame(0, SubscriberNotification::count());
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_without_log_only_a_resolved_incident_is_announced_as_before(): void
    {
        $this->log()->assertSessionHasNoErrors();

        $this->assertSame(1, SubscriberNotification::count());
        $this->assertSame(1, WebhookDelivery::count());
    }

    public function test_log_only_counts_only_for_a_resolved_incident(): void
    {
        $this->log(['status' => IncidentStatus::Investigating->value, 'resolved_at' => '', 'quiet' => '1'])->assertSessionHasNoErrors();

        $incident = Incident::firstOrFail();
        $this->assertNull($incident->resolved_at);
        $this->assertSame(1, SubscriberNotification::count());
    }

    public function test_log_only_still_writes_the_audit_log(): void
    {
        $this->log(['quiet' => '1'])->assertSessionHasNoErrors();

        $this->assertTrue(AuditEntry::where('action', 'incident_update.created')->exists());
    }

    public function test_an_end_time_left_in_the_hidden_field_does_not_block_an_open_incident(): void
    {
        $this->log(['status' => IncidentStatus::Investigating->value, 'resolved_at' => '2026-12-01T09:00', 'quiet' => '1'])->assertSessionHasNoErrors();

        $this->assertNull(Incident::firstOrFail()->resolved_at);
    }

    public function test_the_end_cannot_be_before_the_start_or_ahead_of_now(): void
    {
        $this->log(['resolved_at' => '2026-12-05T09:00'])->assertSessionHasErrors(['resolved_at' => 'An incident cannot end before it started.']);
        $this->log(['resolved_at' => '2026-12-10T09:00'])->assertSessionHasErrors(['resolved_at' => 'An incident cannot end in the future.']);
        $this->assertSame(0, Incident::count());
    }

    public function test_a_resolved_incident_leaves_the_components_as_they_are(): void
    {
        $checkout = Component::create(['name' => 'Checkout', 'status' => ComponentStatus::Operational]);

        $this->log(['components' => [$checkout->id => ComponentStatus::MajorOutage->value]])->assertSessionHasNoErrors();

        $this->assertSame(ComponentStatus::Operational, $checkout->fresh()->status, 'it is over: the page shows no outage now');
        $this->assertSame(ComponentStatus::MajorOutage->value, (int) Incident::firstOrFail()->components()->firstOrFail()->pivot->status, 'the history keeps what it hit');
    }

    public function test_the_form_offers_the_end_time_and_log_only(): void
    {
        $this->get('/admin/incidents/create')->assertOk()
            ->assertSee('id="resolved_at"', false)
            ->assertSee('name="quiet"', false)
            ->assertSee('Do not send it to subscribers');
    }
}
