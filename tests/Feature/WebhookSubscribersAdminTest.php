<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Subscriptions;
use App\Services\WebhookSubscriberDelivery;
use App\Services\WebhookSubscribers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Webhook subscribers on the Subscribers screen: what an admin sees of them, and what an admin can do. */
class WebhookSubscribersAdminTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->user = User::create(['name' => 'Admin', 'email' => 'admin@example.net', 'password' => Hash::make('correct-horse-battery')]);
        Setting::put(Subscriptions::WEBHOOK_KEY, '1');
    }

    protected function hook(string $url = 'https://203.0.113.30/in?token=s3cret', array $extra = []): Subscriber
    {
        $subscriber = Subscriber::create($extra + [
            'channel' => 'webhook',
            'webhook_url' => $url,
            'webhook_key' => WebhookSubscribers::key($url),
            'webhook_secret' => 'receiverSecret0123456789abcdefgh',
            'token' => Subscriber::freshToken(),
            'verified_at' => now(),
        ]);

        return $subscriber;
    }

    protected function mailbox(string $email = 'ann@example.net'): Subscriber
    {
        return Subscriber::create(['email' => $email, 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
    }

    protected function incident(IncidentStatus $status = IncidentStatus::Investigating): Incident
    {
        $incident = Incident::create(['name' => 'Mail queue backed up', 'status' => $status, 'impact' => 'major', 'occurred_at' => now()]);
        $public = Component::create(['name' => 'web-01', 'enabled' => true]);
        $hidden = Component::create(['name' => 'secret-db', 'enabled' => true, 'component_group_id' => ComponentGroup::create(['name' => 'Internal', 'visible' => false])->id]);
        $incident->components()->attach([$public->id => ['status' => 3], $hidden->id => ['status' => 3]]);

        return $incident;
    }

    /** @return array<string, mixed> */
    protected function sentPayload(): array
    {
        $sent = Http::recorded()->last();
        $this->assertNotNull($sent, 'Nothing was posted.');

        return json_decode($sent[0]->body(), true);
    }

    public function test_the_list_shows_channel_host_and_state_and_never_the_whole_address(): void
    {
        $this->hook();
        $this->hook('https://203.0.113.32/pending', ['verified_at' => null]);
        $this->hook('https://hooks.example.org/paused', ['paused_at' => now(), 'webhook_error' => 'HTTP 500', 'webhook_failures' => WebhookSubscriberDelivery::PAUSE_AFTER]);
        $this->mailbox();

        $this->actingAs($this->user)->get('/admin/subscribers')->assertOk()
            ->assertSee('203.0.113.30')
            ->assertDontSee('s3cret')
            ->assertDontSee('/in?token', false)
            ->assertSee('hooks.example.org')
            ->assertSee('Webhook')
            ->assertSee('Paused')
            ->assertSee('HTTP 500')
            ->assertSee('Resume')
            ->assertSee('Pending')
            ->assertSee('ann@example.net')
            ->assertSeeInOrder(['Active', '2']);
    }

    /** Two hooks on one host looked identical, and searching for the host found nothing. */
    public function test_the_search_finds_a_webhook_by_its_host_and_each_row_has_its_number(): void
    {
        $first = $this->hook('https://pubhook.example.net/a?token=one');
        $second = $this->hook('https://pubhook.example.net/b?token=two');
        $this->hook('https://other.example.org/in');
        $this->mailbox('ann@example.net');

        $this->actingAs($this->user)->get('/admin/subscribers?q=pubhook')->assertOk()
            ->assertSee('pubhook.example.net')->assertDontSee('other.example.org')->assertDontSee('ann@example.net')
            ->assertSee('#'.$first->id)->assertSee('#'.$second->id)
            ->assertDontSee('token=one');
        // The path and query stay out of the search: they can carry the receiver's token.
        $this->get('/admin/subscribers?q=token')->assertOk()->assertDontSee('pubhook.example.net');
    }

    public function test_an_admin_resumes_a_paused_address(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $hook = $this->hook(extra: ['paused_at' => now(), 'webhook_error' => 'HTTP 500', 'webhook_failures' => 10]);

        $this->actingAs($this->user)->post("/admin/subscribers/{$hook->id}/resume")
            ->assertRedirect('/admin/subscribers')->assertSessionHas('status');

        $hook = $hook->fresh();
        $this->assertTrue($hook->isActive());
        $this->assertSame(0, $hook->webhook_failures);
        $this->assertNull($hook->webhook_error);
        $this->assertSame(1, AuditEntry::where('action', 'subscriber.resumed')->count());

        IncidentUpdate::create(['incident_id' => $this->incident()->id, 'status' => IncidentStatus::Investigating, 'message' => 'Back.']);
        $this->artisan('pharos:notify');
        Http::assertSentCount(1);
    }

    public function test_resuming_an_address_that_is_not_paused_changes_nothing(): void
    {
        $hook = $this->hook();

        $this->actingAs($this->user)->post("/admin/subscribers/{$hook->id}/resume")->assertRedirect('/admin/subscribers')->assertSessionHasErrors('resume');
        $this->assertSame(0, AuditEntry::where('action', 'subscriber.resumed')->count());
    }

    public function test_an_admin_removes_a_webhook_and_the_audit_names_its_host(): void
    {
        $hook = $this->hook();

        $this->actingAs($this->user)->delete("/admin/subscribers/{$hook->id}")->assertRedirect('/admin/subscribers');

        $this->assertDatabaseMissing('subscribers', ['id' => $hook->id]);
        $this->assertSame('203.0.113.30', AuditEntry::where('action', 'subscriber.removed')->sole()->subject_label);
    }

    public function test_resending_to_a_pending_webhook_starts_a_new_test_call_and_sends_no_mail(): void
    {
        $hook = $this->hook(extra: ['verified_at' => null, 'webhook_failures' => 3, 'webhook_error' => 'HTTP 404']);
        $token = $hook->token;

        $this->actingAs($this->user)->post("/admin/subscribers/{$hook->id}/resend")->assertRedirect('/admin/subscribers')->assertSessionHas('status');

        $hook = $hook->fresh();
        $this->assertNotSame($token, $hook->token);
        $this->assertNotSame('receiverSecret0123456789abcdefgh', $hook->webhook_secret);
        $this->assertNotNull($hook->confirm_due_at);
        $this->assertSame(0, $hook->webhook_failures);
        Mail::assertNothingSent();
        $this->assertSame(1, AuditEntry::where('action', 'subscriber.confirmation_resent')->count());
    }

    public function test_the_preferences_page_of_a_webhook_names_its_host_not_an_email(): void
    {
        $hook = $this->hook();

        $this->get($hook->preferencesUrl())->assertOk()
            ->assertSee('203.0.113.30')
            ->assertDontSee('s3cret')
            ->assertSee('Preferences')
            ->assertDontSee('Email preferences');
    }

    public function test_no_new_test_call_while_the_webhook_channel_is_off(): void
    {
        $hook = $this->hook(extra: ['verified_at' => null]);
        Subscriptions::set(false, 'webhook');

        $this->actingAs($this->user)->post("/admin/subscribers/{$hook->id}/resend")->assertRedirect('/admin/subscribers')->assertSessionHasErrors('resend');

        $this->assertNull($hook->fresh()->confirm_due_at);
    }

    public function test_the_email_export_is_unchanged_and_webhooks_have_their_own(): void
    {
        $this->hook();
        $this->hook('https://203.0.113.33/gone', ['unsubscribed_at' => now()]);
        $this->hook('https://hooks.example.org/stopped?key=k3y', ['paused_at' => now(), 'webhook_failures' => 5]);
        $this->hook('https://flaky.example.org/in', ['webhook_failures' => 2]);
        $this->mailbox();

        $email = $this->actingAs($this->user)->get('/admin/subscribers/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("email,subscribed_at\n", $email);
        $this->assertStringContainsString('ann@example.net', $email);
        $this->assertStringNotContainsString('203.0.113', $email);

        $hooks = $this->actingAs($this->user)->get('/admin/subscribers/export?channel=webhook')->assertOk()->streamedContent();
        // Only the host: the rest of a webhook address can carry the receiver's token.
        $this->assertStringContainsString("host,status,paused_at,subscribed_at\n", $hooks);
        $this->assertMatchesRegularExpression('/^203\.0\.113\.30,active,,\d{4}-/m', $hooks);
        $this->assertMatchesRegularExpression('/^hooks\.example\.org,paused,\d{4}-[^,]+,\d{4}-/m', $hooks);
        $this->assertMatchesRegularExpression('/^flaky\.example\.org,failing,,/m', $hooks);
        $this->assertStringNotContainsString('s3cret', $hooks);
        $this->assertStringNotContainsString('k3y', $hooks);
        $this->assertStringNotContainsString('https://', $hooks);
        $this->assertStringNotContainsString('203.0.113.33', $hooks);
        $this->assertStringNotContainsString('ann@example.net', $hooks);
        $this->assertSame(2, AuditEntry::where('action', 'subscribers.exported')->count());
    }

    public function test_the_api_keeps_to_email_subscribers_as_documented(): void
    {
        $hook = $this->hook();
        $this->mailbox();
        [, $write] = ApiToken::issue('write', $this->user);

        $this->withToken($write)->getJson('/api/v1/subscribers')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonFragment(['email' => 'ann@example.net']);
        $this->withToken($write)->getJson('/api/v1/subscribers/'.$hook->id)->assertNotFound();
        $this->withToken($write)->putJson('/api/v1/subscribers/'.$hook->id, ['all_services' => true])->assertNotFound();
        $this->withToken($write)->deleteJson('/api/v1/subscribers/'.$hook->id)->assertNotFound();
        $this->assertNotNull($hook->fresh());
    }
}
