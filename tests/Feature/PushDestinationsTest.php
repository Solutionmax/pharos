<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Check;
use App\Models\Component;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\OutgoingWebhook;
use App\Services\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Pushover and ntfy: push messages to the phones of the team, loud only for a new outage. */
class PushDestinationsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'azGDORePK8gMaC0QOYAMyEEuzJnyUi';

    private const USER = 'uQiRzpo4DXghDmr9QzzfQu27cmVRsG';

    private const NTFY_TOKEN = 'tk_AgQdq7mVBoFD37zQVN29RhuMzNIz2';

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        // Names resolve to a public address, so nothing in these tests asks real DNS.
        $this->app->instance(SafeHttp::class, new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return ['203.0.113.10'];
            }

            public function resolveOwn(string $host): string
            {
                return '203.0.113.10';
            }
        });
    }

    /** @param array<string, mixed> $with */
    protected function save(array $with)
    {
        return $this->actingAs($this->admin)->post('/admin/integrations/notifications', $with + ['label' => 'On call phones']);
    }

    /** @param array<string, mixed> $with */
    protected function pushover(array $with = []): WebhookEndpoint
    {
        $this->save($with + ['format' => 'pushover', 'pushover_token' => self::TOKEN, 'pushover_user' => self::USER, 'pushover_priority' => 'emergency', 'pushover_repeat' => '5m'])->assertSessionHasNoErrors();

        return WebhookEndpoint::latest('id')->first();
    }

    /** @param array<string, mixed> $with */
    protected function ntfy(array $with = []): WebhookEndpoint
    {
        $this->save($with + ['format' => 'ntfy', 'url' => 'https://ntfy.example.net', 'ntfy_topic' => 'ops-status-q7f2k9', 'ntfy_token' => self::NTFY_TOKEN, 'ntfy_priority' => 'urgent'])->assertSessionHasNoErrors();

        return WebhookEndpoint::latest('id')->first();
    }

    protected function incident(int $componentStatus = 4, ?string $resolvedAt = null): Incident
    {
        $incident = Incident::create(['name' => 'web-06 unreachable', 'status' => $resolvedAt ? 4 : 1, 'impact' => 'major', 'occurred_at' => now(), 'resolved_at' => $resolvedAt]);
        $incident->components()->attach(Component::firstOrCreate(['name' => 'web-06'])->id, ['status' => $componentStatus]);

        return $incident->fresh('components');
    }

    /**
     * Queues the event and sends it, returning the one request that left.
     *
     * @return array{url: string, body: array<string, mixed>, headers: array<string, list<string>>}
     */
    protected function sent(Incident $incident, string $event): array
    {
        Http::fake(['*' => Http::response(['status' => 1, 'request' => 'x'])]);
        $service = app(OutgoingWebhook::class);
        $service->incidentChanged($incident, $event);
        $this->assertSame(1, $service->sendPending());
        $request = Http::recorded()->last()[0];

        return ['url' => $request->url(), 'body' => $request->data(), 'headers' => $request->headers()];
    }

    // ---------- Pushover ----------

    public function test_pushover_keeps_its_keys_encrypted_and_off_the_screen(): void
    {
        $endpoint = $this->pushover();

        $this->assertSame('https://api.pushover.net/1/messages.json', $endpoint->url);
        $raw = (string) json_encode((array) DB::table('webhook_endpoints')->first());
        $this->assertStringNotContainsString(self::TOKEN, $raw);
        $this->assertStringNotContainsString(self::USER, $raw);
        $this->actingAs($this->admin)->get('/admin/integrations/send-out')->assertOk()
            ->assertSee('Pushover')->assertDontSee(self::TOKEN)->assertDontSee(self::USER);
    }

    public function test_a_new_outage_goes_out_as_an_emergency_that_repeats(): void
    {
        $this->pushover();
        $request = $this->sent($this->incident(), 'incident.created');

        $this->assertSame('https://api.pushover.net/1/messages.json', $request['url']);
        $this->assertSame(self::TOKEN, $request['body']['token']);
        $this->assertSame(self::USER, $request['body']['user']);
        $this->assertSame('Investigating: web-06 unreachable', $request['body']['title']);
        $this->assertStringContainsString('Affects web-06', $request['body']['message']);
        $this->assertStringContainsString('/incidents/', $request['body']['url']);
        $this->assertSame(2, $request['body']['priority']);
        $this->assertSame(300, $request['body']['retry']);
        $this->assertSame(10800, $request['body']['expire']);
        $this->assertArrayNotHasKey('urgent', $request['body']);
    }

    public function test_every_minute_stops_at_the_fifty_repeats_pushover_allows(): void
    {
        $this->pushover(['pushover_repeat' => '1m']);
        $request = $this->sent($this->incident(), 'incident.created');

        $this->assertSame(60, $request['body']['retry']);
        $this->assertSame(3000, $request['body']['expire']);
    }

    public function test_the_priority_can_be_high_or_normal_instead(): void
    {
        $this->pushover(['pushover_priority' => 'high']);
        $request = $this->sent($this->incident(), 'incident.created');

        $this->assertSame(1, $request['body']['priority']);
        $this->assertArrayNotHasKey('retry', $request['body']);
    }

    public function test_updates_resolutions_and_degraded_incidents_arrive_as_a_normal_message(): void
    {
        $this->pushover();

        $resolved = $this->sent($this->incident(4, now()->toDateTimeString()), 'incident.updated');
        $this->assertSame(0, $resolved['body']['priority']);
        $this->assertSame('Resolved: web-06 unreachable', $resolved['body']['title']);

        WebhookDelivery::query()->delete();
        $slow = $this->sent($this->incident(2), 'incident.created');
        $this->assertSame(0, $slow['body']['priority']);
    }

    public function test_a_slow_incident_is_never_loud_even_when_it_shows_a_partial_outage(): void
    {
        $this->pushover();
        $incident = $this->incident(3);
        $incident->update(['impact' => 'minor', 'grouping_key' => 'slow:'.$incident->components->first()->id]);

        $request = $this->sent($incident->fresh('components'), 'incident.created');

        $this->assertSame(0, $request['body']['priority']);
    }

    public function test_a_line_break_behind_a_token_never_reaches_the_header(): void
    {
        $this->actingAs($this->admin)->call('POST', '/admin/integrations/notifications', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'label' => 'On call phones', 'format' => 'ntfy', 'url' => 'https://ntfy.example.net', 'ntfy_topic' => 'ops', 'ntfy_token' => "tk_abc\n", 'ntfy_priority' => 'high',
        ]));

        // Trimmed on the way in, or refused: either way no line break is stored.
        $this->assertSame(['tk_abc'], WebhookEndpoint::all()->map(fn (WebhookEndpoint $e) => $e->options['token'])->all());
    }

    public function test_the_test_message_is_never_an_emergency(): void
    {
        Http::fake(['*' => Http::response(['status' => 1, 'request' => 'x'])]);
        $this->assertTrue(app(OutgoingWebhook::class)->test($this->pushover()));

        Http::assertSent(fn ($r) => $r['priority'] === 0 && str_contains($r['title'], 'Test notification from Pharos'));
    }

    public function test_pushover_saying_no_counts_as_failed_and_a_full_month_is_not_tried_again(): void
    {
        $endpoint = $this->pushover();
        Http::fake(['*' => Http::sequence()->push(['status' => 0, 'errors' => ['user identifier is invalid']], 400)->push(['status' => 0], 429)]);
        $service = app(OutgoingWebhook::class);

        $this->assertFalse($service->test($endpoint));
        $this->assertSame('HTTP 400', $endpoint->fresh()->last_error);

        $service->incidentChanged($this->incident(), 'incident.created');
        $this->assertSame(0, $service->sendPending());
        // The monthly limit does not lift by asking again, and too many refusals get an address blocked.
        $this->assertSame(1, WebhookDelivery::sole()->attempts);
        $this->assertTrue(WebhookDelivery::sole()->gaveUp());
    }

    public function test_pushover_keys_are_checked_and_never_flashed_back(): void
    {
        $this->save(['format' => 'pushover', 'pushover_token' => 'too-short', 'pushover_user' => 'has spaces and is not a key!!!', 'pushover_priority' => 'loud', 'pushover_repeat' => '9m'])
            ->assertSessionHasErrors(['pushover_token', 'pushover_user', 'pushover_priority', 'pushover_repeat']);

        $this->assertNull(session()->getOldInput('pushover_token'));
        $this->assertNull(session()->getOldInput('pushover_user'));
        $this->assertDatabaseCount('webhook_endpoints', 0);
    }

    // ---------- ntfy ----------

    public function test_ntfy_posts_to_the_server_root_with_the_topic_and_the_token(): void
    {
        $endpoint = $this->ntfy();
        $request = $this->sent($this->incident(), 'incident.created');

        $this->assertSame('https://ntfy.example.net/', $endpoint->url);
        $this->assertSame('https://ntfy.example.net/', $request['url']);
        $this->assertSame('ops-status-q7f2k9', $request['body']['topic']);
        $this->assertSame('Investigating: web-06 unreachable', $request['body']['title']);
        $this->assertStringContainsString('Affects web-06', $request['body']['message']);
        $this->assertStringContainsString('/incidents/', $request['body']['click']);
        $this->assertSame(5, $request['body']['priority']);
        $this->assertSame(['Bearer '.self::NTFY_TOKEN], $request['headers']['Authorization']);
        $this->assertArrayNotHasKey('urgent', $request['body']);
    }

    public function test_ntfy_sends_everything_but_a_new_outage_with_the_default_priority(): void
    {
        $this->ntfy();
        $request = $this->sent($this->incident(4, now()->toDateTimeString()), 'incident.updated');

        $this->assertSame(3, $request['body']['priority']);
        $this->assertSame('Resolved: web-06 unreachable', $request['body']['title']);
    }

    public function test_ntfy_works_without_a_token(): void
    {
        $this->ntfy(['ntfy_token' => '']);
        $request = $this->sent($this->incident(), 'incident.created');

        $this->assertArrayNotHasKey('Authorization', $request['headers']);
    }

    public function test_the_topic_is_a_password_and_stays_off_the_screen(): void
    {
        $endpoint = $this->ntfy();

        $this->assertStringNotContainsString('ops-status-q7f2k9', (string) json_encode((array) DB::table('webhook_endpoints')->first()));
        $this->assertSame('https://ntfy.example.net/ops…', $endpoint->maskedUrl());
        $this->actingAs($this->admin)->get('/admin/integrations/send-out')->assertOk()->assertDontSee('ops-status-q7f2k9')->assertDontSee(self::NTFY_TOKEN);
    }

    public function test_ntfy_wants_the_server_itself_and_a_topic_name_ntfy_accepts(): void
    {
        $this->save(['format' => 'ntfy', 'url' => 'https://ntfy.example.net/ops-status', 'ntfy_topic' => 'ops-status', 'ntfy_priority' => 'high'])->assertSessionHasErrors('url');
        $this->save(['format' => 'ntfy', 'url' => 'https://ntfy.example.net', 'ntfy_topic' => 'ops status/!', 'ntfy_priority' => 'high'])->assertSessionHasErrors('ntfy_topic');
        $this->save(['format' => 'ntfy', 'url' => 'https://ntfy.example.net', 'ntfy_topic' => 'ops', 'ntfy_token' => "tk_bad\r\nX-Evil: 1", 'ntfy_priority' => 'high'])->assertSessionHasErrors('ntfy_token');
        $this->save(['format' => 'ntfy', 'url' => 'https://ntfy.example.net', 'ntfy_topic' => 'ops', 'ntfy_priority' => 'loudest'])->assertSessionHasErrors('ntfy_priority');

        $this->assertDatabaseCount('webhook_endpoints', 0);
    }

    // ---------- both ----------

    public function test_maintenance_and_certificate_messages_have_a_title_and_a_text_too(): void
    {
        $service = new class(app(SafeHttp::class)) extends OutgoingWebhook
        {
            /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
            public function shapes(string $format): array
            {
                $maintenance = new Maintenance(['title' => 'Database upgrade', 'starts_at' => now(), 'ends_at' => now()->addHour()]);
                $maintenance->setRelation('components', collect());
                $check = new Check(['target' => 'https://web-06.example.net/', 'tls_expires_at' => now()->addDays(7)]);
                $check->setRelation('component', new Component(['name' => 'web-06']));

                return [$this->maintenancePayload($format, $maintenance, 'maintenance.scheduled'), $this->certificatePayload($format, $check, 7, 7)];
            }
        };

        foreach (['pushover' => 'url', 'ntfy' => 'click'] as $format => $link) {
            [$maintenance, $certificate] = $service->shapes($format);
            $this->assertSame('Maintenance scheduled: Database upgrade', $maintenance['title']);
            $this->assertNotSame('', $maintenance['message']);
            $this->assertArrayHasKey($link, $maintenance);
            $this->assertSame('Certificate expiring: web-06', $certificate['title']);
            $this->assertStringContainsString('web-06.example.net', $certificate['message']);
        }
    }
}
