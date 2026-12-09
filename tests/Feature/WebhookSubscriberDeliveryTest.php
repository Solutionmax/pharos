<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Mail\IncidentNoticeMail;
use App\Mail\PostmortemMail;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\MaintenanceNotification;
use App\Models\PostmortemNotification;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\Subscriber;
use App\Models\SubscriberNotification;
use App\Models\User;
use App\Services\MaintenanceNotifier;
use App\Services\OutgoingWebhook;
use App\Services\PageContext;
use App\Services\PostmortemNotifier;
use App\Services\Subscriptions;
use App\Services\WebhookSecret;
use App\Services\WebhookSubscriberDelivery;
use App\Services\WebhookSubscribers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** What a confirmed webhook receives, when it stops receiving, and how an admin sees and handles it. */
class WebhookSubscriberDeliveryTest extends TestCase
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

    // ---------- what is sent ----------

    public function test_an_update_is_posted_signed_in_the_generic_format_with_the_update_and_the_way_out(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        $this->travelTo(now()->setTimestamp(1_800_000_000));
        $hook = $this->hook();
        $incident = $this->incident();
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Investigating, 'message' => 'Looking into it.']);

        $this->artisan('pharos:notify')->assertSuccessful()->expectsOutputToContain('Sent 1, failed 0');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://203.0.113.30/in?token=s3cret'
            && $request->header('Content-Type')[0] === 'application/json'
            && $request->header('X-Pharos-Signature')[0] === hash_hmac('sha256', $request->body(), 'receiverSecret0123456789abcdefgh')
            && $request->header('X-Pharos-Signature-V2')[0] === WebhookSecret::headers($request->body(), 'receiverSecret0123456789abcdefgh', 1_800_000_000)['X-Pharos-Signature-V2']);

        $payload = $this->sentPayload();
        $this->assertSame('incident.created', $payload['event']);
        $this->assertSame(['id', 'name', 'status', 'impact', 'occurred_at', 'resolved_at', 'components'], array_keys($payload['incident']));
        $this->assertSame('Mail queue backed up', $payload['incident']['name']);
        $this->assertSame(['web-01'], $payload['incident']['components'], 'A service the page hides stays hidden.');
        $this->assertSame('Looking into it.', $payload['update']['message']);
        $this->assertSame('Investigating', $payload['update']['status']);
        $this->assertStringContainsString('/unsubscribe/'.$hook->id, $payload['subscription']['unsubscribe_url']);
        $this->assertStringContainsString('/subscribe/preferences/'.$hook->id, $payload['subscription']['preferences_url']);
        $this->assertNotNull(SubscriberNotification::sole()->sent_at);
        Mail::assertNothingSent();
    }

    /** The words of the page, mails and docs: Monitoring, never the internal name Watching. */
    public function test_a_monitoring_update_says_monitoring_in_the_payload(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        $this->hook();
        $incident = $this->incident();
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Watching, 'message' => 'Fix is out.']);
        $incident->update(['status' => IncidentStatus::Watching]);

        $this->artisan('pharos:notify')->assertSuccessful();

        $payload = $this->sentPayload();
        $this->assertSame('Monitoring', $payload['incident']['status']);
        $this->assertSame('Monitoring', $payload['update']['status']);
        $this->assertSame('Monitoring', app(OutgoingWebhook::class)->generic($incident->fresh(), 'incident.updated')['incident']['status']);
    }

    public function test_a_later_update_and_the_resolution_arrive_as_incident_updated(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $this->hook();
        $incident = $this->incident();
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Investigating, 'message' => 'Looking.']);
        $this->artisan('pharos:notify');

        $incident->update(['status' => IncidentStatus::Resolved, 'resolved_at' => now()]);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Resolved, 'message' => 'Fixed.']);
        $this->artisan('pharos:notify');

        $payload = $this->sentPayload();
        $this->assertSame('incident.updated', $payload['event']);
        $this->assertSame('Resolved', $payload['update']['status']);
        $this->assertNotNull($payload['incident']['resolved_at']);
    }

    public function test_email_and_webhook_subscribers_each_get_their_own_kind(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $this->hook();
        $this->mailbox();
        IncidentUpdate::create(['incident_id' => $this->incident()->id, 'status' => IncidentStatus::Investigating, 'message' => 'Looking.']);

        $this->artisan('pharos:notify')->assertSuccessful()->expectsOutputToContain('Sent 2, failed 0');

        Http::assertSentCount(1);
        Mail::assertSent(IncidentNoticeMail::class, fn ($mail) => $mail->hasTo('ann@example.net'));
    }

    public function test_a_switched_off_channel_queues_nothing_and_switched_on_again_it_resumes(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $hook = $this->hook();
        $this->mailbox();
        $incident = $this->incident();

        Subscriptions::set(false, 'webhook');
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Investigating, 'message' => 'One.']);
        $this->assertSame(0, SubscriberNotification::where('subscriber_id', $hook->id)->count());
        $this->assertSame(1, SubscriberNotification::count(), 'Email is not touched.');

        Subscriptions::set(true, 'webhook');
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Identified, 'message' => 'Two.']);
        $this->assertSame(1, SubscriberNotification::where('subscriber_id', $hook->id)->count());
        $this->assertTrue($hook->fresh()->isActive(), 'The subscriber was kept.');
    }

    public function test_a_published_postmortem_is_posted_as_incident_postmortem(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $hook = $this->hook();
        $mailbox = $this->mailbox();
        $incident = $this->incident(IncidentStatus::Resolved);
        $incident->forceFill([
            'resolved_at' => now(),
            'postmortem_happened' => 'A disk filled up.',
            'postmortem_cause' => 'Logs were never rotated.',
            'postmortem_changes' => "Rotate logs daily\nAlert at 80% disk",
            'postmortem_published_at' => now()->subMinute(),
        ])->save();

        $this->assertSame(2, app(PostmortemNotifier::class)->queue($incident->fresh()));
        $this->artisan('pharos:notify')->assertSuccessful();

        $payload = $this->sentPayload();
        $this->assertSame('incident.postmortem', $payload['event']);
        $this->assertSame(['web-01'], $payload['incident']['components'], 'A service the page hides stays hidden.');
        $this->assertSame('A disk filled up.', $payload['postmortem']['what_happened']);
        $this->assertSame('Logs were never rotated.', $payload['postmortem']['root_cause']);
        $this->assertSame(['Rotate logs daily', 'Alert at 80% disk'], $payload['postmortem']['what_we_change']);
        $this->assertStringEndsWith('/incidents/'.$incident->id.'#postmortem', $payload['postmortem']['url']);
        $this->assertStringContainsString('/unsubscribe/'.$hook->id, $payload['subscription']['unsubscribe_url']);
        $this->assertSame(2, PostmortemNotification::whereNotNull('sent_at')->count());
        Http::assertSentCount(1);
        Mail::assertSent(PostmortemMail::class, fn ($mail) => $mail->hasTo($mailbox->email));

        // A webhook channel switched off hears no postmortem either.
        PostmortemNotification::query()->delete();
        Subscriptions::set(false, 'webhook');
        $this->assertSame(1, app(PostmortemNotifier::class)->queue($incident->fresh()));
        $this->assertSame([$mailbox->id], PostmortemNotification::pluck('subscriber_id')->all());
    }

    public function test_maintenance_is_announced_to_a_webhook(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $this->hook();
        $this->mailbox();
        $maintenance = Maintenance::create(['title' => 'Database upgrade', 'message' => 'Planned work.', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2), 'announce_minutes' => 1440]);

        app(MaintenanceNotifier::class)->queue($maintenance);
        $this->artisan('pharos:notify')->assertSuccessful();

        $payload = $this->sentPayload();
        $this->assertSame('maintenance.scheduled', $payload['event']);
        $this->assertSame('Database upgrade', $payload['maintenance']['title']);
        $this->assertArrayHasKey('unsubscribe_url', $payload['subscription']);
        $this->assertSame(2, MaintenanceNotification::whereNotNull('sent_at')->count());
    }

    public function test_a_webhook_on_one_page_hears_only_that_page(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $other = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);
        app(PageContext::class)->run($other->id, function () {
            Setting::put(Subscriptions::WEBHOOK_KEY, '1');
            $this->hook('https://203.0.113.31/beta');
        });
        $this->hook();

        IncidentUpdate::create(['incident_id' => $this->incident()->id, 'status' => IncidentStatus::Investigating, 'message' => 'Default page only.']);
        $this->artisan('pharos:notify');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://203.0.113.30/in?token=s3cret');
    }

    // ---------- failing and pausing ----------

    public function test_a_failure_is_kept_on_the_row_and_retried(): void
    {
        Http::fakeSequence()->push('', 500)->push('', 200);
        $hook = $this->hook();
        IncidentUpdate::create(['incident_id' => $this->incident()->id, 'status' => IncidentStatus::Investigating, 'message' => 'Looking.']);

        $this->artisan('pharos:notify')->expectsOutputToContain('Sent 0, failed 1');
        $row = SubscriberNotification::sole();
        $this->assertSame('HTTP 500', $row->error);
        $this->assertSame(1, $hook->fresh()->webhook_failures);

        $this->artisan('pharos:notify')->expectsOutputToContain('Sent 1, failed 0');
        $this->assertNotNull($row->fresh()->sent_at);
        $this->assertSame(0, $hook->fresh()->webhook_failures, 'A success starts the count again.');
    }

    public function test_after_enough_failures_in_a_row_the_address_is_paused(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        $hook = $this->hook();
        $incident = $this->incident();

        // Enough updates that every attempt of every row is a failure in a row.
        for ($i = 0; $i < WebhookSubscriberDelivery::PAUSE_AFTER; $i++) {
            IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Investigating, 'message' => "Update {$i}"]);
        }
        $this->artisan('pharos:notify');

        $hook = $hook->fresh();
        $this->assertNotNull($hook->paused_at);
        $this->assertFalse($hook->isActive());
        $this->assertSame('HTTP 503', $hook->webhook_error);
        Http::assertSentCount(WebhookSubscriberDelivery::PAUSE_AFTER);

        // Paused: nothing new is queued and nothing more is called.
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Identified, 'message' => 'Later.']);
        $this->artisan('pharos:notify');
        $this->artisan('pharos:notify');
        Http::assertSentCount(WebhookSubscriberDelivery::PAUSE_AFTER);
    }

    public function test_a_connection_that_fails_is_a_failure_without_details_of_the_receiver(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 5000 ms for https://203.0.113.30/in?token=s3cret'));
        $hook = $this->hook();
        IncidentUpdate::create(['incident_id' => $this->incident()->id, 'status' => IncidentStatus::Investigating, 'message' => 'Looking.']);

        $this->artisan('pharos:notify');

        $this->assertStringNotContainsString('s3cret', (string) SubscriberNotification::sole()->error);
        $this->assertStringNotContainsString('s3cret', (string) $hook->fresh()->webhook_error);
        $this->assertSame(1, $hook->fresh()->webhook_failures);
    }

    // ---------- leaving ----------

    public function test_the_receiver_unsubscribes_with_a_post_to_its_link(): void
    {
        $hook = $this->hook();

        // A machine: no session, no CSRF token, no cookies.
        $this->post($hook->unsubscribeUrl())->assertOk();

        $this->assertNotNull($hook->fresh()->unsubscribed_at);
    }

    public function test_the_unsubscribe_page_names_the_host_of_a_webhook(): void
    {
        $hook = $this->hook();

        $this->get($hook->unsubscribeUrl())->assertOk()
            ->assertSee('203.0.113.30')
            ->assertDontSee('s3cret')
            ->assertSee('every incident update')
            ->assertDontSee('gets an email');
    }
}
