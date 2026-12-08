<?php

namespace Tests\Feature;

use App\Http\Controllers\SubscribeController;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\SubscribeLimits;
use App\Services\Subscriptions;
use App\Services\WebhookSecret;
use App\Services\WebhookSubscribers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Timebox;
use Illuminate\Testing\TestResponse;
use Tests\Support\RecordingTimebox;
use Tests\TestCase;

/**
 * A webhook as a subscriber: the address comes from a visitor, so it is
 * proven with a signed test call it must answer with the code, and every
 * call goes through SafeHttp.
 */
class WebhookSubscribeTest extends TestCase
{
    use RefreshDatabase;

    protected const URL = 'https://203.0.113.20/pharos?key=abc';

    protected int $ip = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        User::create(['name' => 'Admin', 'email' => 'admin@example.net', 'password' => Hash::make('correct-horse-battery')]);
        Setting::put(Subscriptions::WEBHOOK_KEY, '1');
    }

    /** @param array<string, mixed> $extra */
    protected function signUp(string $url = self::URL, array $extra = [], ?string $ip = null): TestResponse
    {
        $this->ip++;

        return $this->withServerVariables(['REMOTE_ADDR' => $ip ?? '198.51.100.'.$this->ip])
            ->post('/subscribe', ['channel' => 'webhook', 'url' => $url] + $extra);
    }

    protected function subscriber(): Subscriber
    {
        return Subscriber::where('channel', 'webhook')->sole();
    }

    /** A receiver that does what the docs say: answer with the code. */
    protected function echoing(): void
    {
        Http::fake(fn (Request $request) => Http::response((string) ($request->data()['code'] ?? ''), 200));
    }

    // ---------- signing up ----------

    public function test_signing_up_stores_a_pending_webhook_and_calls_nothing_yet(): void
    {
        Http::fake();

        $this->signUp()->assertRedirect('/')->assertSessionHas('subscribed', SubscribeController::WEBHOOK_REPLY);

        $subscriber = $this->subscriber();
        $this->assertNull($subscriber->email);
        $this->assertSame(self::URL, $subscriber->webhook_url);
        $this->assertTrue($subscriber->isPending());
        $this->assertNotNull($subscriber->confirm_due_at);
        $this->assertSame(32, strlen((string) $subscriber->webhook_secret));

        // Stored encrypted: neither the address (it may carry a token) nor the secret is readable in the table.
        $raw = (array) DB::table('subscribers')->where('id', $subscriber->id)->first();
        $this->assertStringNotContainsString('203.0.113.20', (string) $raw['webhook_url']);
        $this->assertStringNotContainsString((string) $subscriber->webhook_secret, (string) $raw['webhook_secret']);
        $this->assertArrayNotHasKey('webhook_secret', $subscriber->toArray());
        $this->assertArrayNotHasKey('webhook_url', $subscriber->toArray());

        // The visitor's request makes no call: its timing must not depend on the receiver.
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_only_an_https_address_of_sane_length_is_taken(): void
    {
        foreach (['http://203.0.113.20/hook', 'ftp://203.0.113.20/hook', 'not a url', 'https://', 'https://'.str_repeat('a', WebhookSubscribers::MAX_URL).'.example'] as $url) {
            $this->from('/')->signUp($url)->assertRedirect('/')->assertSessionHasErrors('url');
        }

        $this->assertSame(0, Subscriber::count());
    }

    public function test_the_webhook_form_is_closed_while_its_channel_is_off(): void
    {
        Setting::put(Subscriptions::WEBHOOK_KEY, '0');

        $this->signUp()->assertNotFound();
        $this->assertSame(0, Subscriber::count());

        // Email is a channel of its own: still open.
        $this->post('/subscribe', ['email' => 'ann@example.net'])->assertRedirect('/');
    }

    public function test_the_honeypot_swallows_a_bot_with_the_same_answer(): void
    {
        $this->signUp(extra: ['website' => 'http://spam'])->assertSessionHas('subscribed', SubscribeController::WEBHOOK_REPLY);

        $this->assertSame(0, Subscriber::count());
    }

    public function test_a_known_address_gets_the_same_answer_and_nothing_changes(): void
    {
        $this->echoing();
        $this->signUp();
        $this->artisan('pharos:notify')->assertSuccessful();
        $active = $this->subscriber();
        $this->assertTrue($active->isActive());

        $this->travel(1)->hours();
        $this->signUp()->assertSessionHas('subscribed', SubscribeController::WEBHOOK_REPLY);

        $after = $this->subscriber();
        $this->assertSame($active->token, $after->token);
        $this->assertSame($active->webhook_secret, $after->webhook_secret);
        $this->assertNull($after->confirm_due_at);
    }

    public function test_every_outcome_takes_the_same_time(): void
    {
        $this->app->instance(Timebox::class, $box = new RecordingTimebox);

        $this->signUp();
        $this->signUp();
        $this->signUp('https://203.0.113.21/other');

        $this->assertCount(3, $box->calls);
        $this->assertCount(1, array_unique($box->calls));
    }

    public function test_one_ip_may_sign_up_a_few_webhooks_an_hour(): void
    {
        [$max] = SubscribeLimits::WEBHOOK_PER_IP;

        for ($i = 0; $i <= $max; $i++) {
            $this->signUp("https://203.0.113.20/hook{$i}", ip: '198.51.100.77')
                ->assertSessionHas('subscribed', SubscribeController::WEBHOOK_REPLY);
        }

        $this->assertSame($max, Subscriber::count());
    }

    public function test_one_address_gets_one_test_call_per_ten_minutes(): void
    {
        $this->signUp();
        $token = $this->subscriber()->token;

        $this->signUp();

        $this->assertSame($token, $this->subscriber()->token);
    }

    // ---------- the test call ----------

    public function test_the_test_call_is_signed_carries_the_code_and_the_secret_and_the_echo_confirms(): void
    {
        $this->echoing();
        $this->travelTo(now()->setTimestamp(1_800_000_000));
        $this->signUp();
        $pending = $this->subscriber();

        $this->artisan('pharos:notify')->assertSuccessful();

        $subscriber = $this->subscriber();
        $this->assertTrue($subscriber->isActive());
        $this->assertNull($subscriber->confirm_due_at);
        $this->assertSame(0, $subscriber->webhook_failures);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($pending) {
            $body = $request->body();
            $data = $request->data();

            return $request->url() === self::URL
                && $request->method() === 'POST'
                && $data['event'] === 'subscription.confirm'
                && $data['code'] === WebhookSubscribers::code($pending)
                && $data['secret'] === $pending->webhook_secret
                && str_contains($data['subscription']['unsubscribe_url'], '/unsubscribe/'.$pending->id)
                && $request->header('X-Pharos-Timestamp')[0] === '1800000000'
                && $request->header('X-Pharos-Signature')[0] === hash_hmac('sha256', $body, $pending->webhook_secret)
                && $request->header('X-Pharos-Signature-V2')[0] === WebhookSecret::headers($body, $pending->webhook_secret, 1_800_000_000)['X-Pharos-Signature-V2'];
        });
    }

    public function test_the_code_may_also_come_back_as_json(): void
    {
        Http::fake(fn (Request $request) => Http::response(['code' => $request->data()['code']], 200));
        $this->signUp();

        $this->artisan('pharos:notify')->assertSuccessful();

        $this->assertTrue($this->subscriber()->isActive());
    }

    public function test_a_plain_200_without_the_code_proves_nothing_and_is_tried_three_times(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);
        $this->signUp();

        for ($run = 0; $run < WebhookSubscribers::CONFIRM_ATTEMPTS + 2; $run++) {
            $this->artisan('pharos:notify')->assertSuccessful();
            $this->travel(2)->minutes();
        }

        $subscriber = $this->subscriber();
        $this->assertTrue($subscriber->isPending());
        $this->assertNull($subscriber->confirm_due_at);
        $this->assertSame('The answer did not carry the code.', $subscriber->webhook_error);
        Http::assertSentCount(WebhookSubscribers::CONFIRM_ATTEMPTS);
    }

    public function test_an_answer_that_is_too_long_proves_nothing(): void
    {
        Http::fake(fn (Request $request) => Http::response($request->data()['code'].str_repeat(' ', 70_000), 200));
        $this->signUp();

        $this->artisan('pharos:notify')->assertSuccessful();

        $this->assertTrue($this->subscriber()->isPending());
    }

    public function test_a_redirect_is_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data'])]);
        $this->signUp();

        $this->artisan('pharos:notify')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertTrue($this->subscriber()->isPending());
        $this->assertSame('HTTP 302', $this->subscriber()->webhook_error);
    }

    public function test_an_internal_address_is_never_called(): void
    {
        Http::fake();

        foreach (['https://127.0.0.1/hook', 'https://10.0.0.5/hook', 'https://169.254.169.254/latest', 'https://[::1]/hook'] as $url) {
            $this->signUp($url);
        }
        $this->artisan('pharos:notify')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(4, Subscriber::pending()->count());
        $this->assertSame(4, Subscriber::where('webhook_error', 'The address is not a public one.')->count());
    }

    public function test_no_test_call_goes_out_while_the_channel_is_off(): void
    {
        $this->echoing();
        $this->signUp();
        Setting::put(Subscriptions::WEBHOOK_KEY, '0');

        $this->artisan('pharos:notify')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertTrue($this->subscriber()->isPending());
        $this->assertNull($this->subscriber()->confirm_due_at);
    }

    public function test_signing_up_again_after_unsubscribing_needs_a_new_echo_and_brings_a_new_secret(): void
    {
        $this->echoing();
        $this->signUp();
        $this->artisan('pharos:notify');
        $first = $this->subscriber();
        $this->post($first->unsubscribeUrl())->assertOk();
        $this->assertFalse($this->subscriber()->isActive());

        $this->travel(1)->hours();
        $this->signUp();
        $this->assertFalse($this->subscriber()->isActive(), 'Not back before the echo.');

        $this->artisan('pharos:notify');

        $again = $this->subscriber();
        $this->assertTrue($again->isActive());
        $this->assertNotSame($first->webhook_secret, $again->webhook_secret);
        $this->assertNotSame($first->token, $again->token);
    }

    public function test_a_paused_receiver_comes_back_by_subscribing_again_and_answering(): void
    {
        $this->echoing();
        $this->signUp();
        $this->artisan('pharos:notify');
        $this->subscriber()->forceFill(['paused_at' => now(), 'webhook_failures' => 10, 'webhook_error' => 'HTTP 503'])->save();

        $this->travel(1)->hours();
        $this->signUp();
        $this->assertTrue($this->subscriber()->isPaused(), 'Still paused until it answers.');
        $this->artisan('pharos:notify');

        $back = $this->subscriber();
        $this->assertTrue($back->isActive());
        $this->assertSame(0, $back->webhook_failures);
        $this->assertNull($back->webhook_error);
    }

    public function test_the_email_confirmation_link_does_not_confirm_a_webhook(): void
    {
        $this->signUp();
        $subscriber = $this->subscriber();

        $this->get($subscriber->confirmUrl())->assertNotFound();
        $this->assertTrue($this->subscriber()->isPending());
    }
}
