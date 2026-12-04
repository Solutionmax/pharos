<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\User;
use App\Services\License;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Ordering a plan from Admin → Branding: price from the shop, payment at Stripe, key fetched on return. */
class AdminOrderTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'https://shop.test/account/order';

    protected string $secret;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        config([
            'pharos.license_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($pair)),
            'pharos.portal_order_url' => self::SHOP,
            'app.url' => 'https://status.example.com',
        ]);
        // Requests in a test must arrive on the same host the installation says it has.
        URL::forceRootUrl('https://status.example.com');
        URL::forceScheme('https');
        Cache::flush();

        $this->user = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('secret-secret')]);
    }

    protected function key(array $features, array $more = []): string
    {
        $json = json_encode(['product' => 'pharos', 'issued_to' => 'klant@example.com', 'features' => $features, 'issued_at' => '2026-12-04'] + $more, JSON_UNESCAPED_SLASHES);
        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return $b64($json).'.'.$b64(sodium_crypto_sign_detached($json, $this->secret));
    }

    protected function brandPack(): string
    {
        $key = $this->key([License::FEATURE_BRAND_PACK]);
        $this->assertTrue(app(License::class)->store($key));

        return $key;
    }

    protected function quote(array $more = []): array
    {
        return $more + ['plan' => 'supported', 'name' => 'Supported', 'mode' => 'subscription', 'currency' => 'eur', 'price' => 14900,
            'deductions' => [['name' => 'Brand pack', 'amount' => 7900]], 'total' => 7000, 'renews' => 14900, 'issued_to' => 'klant@example.com'];
    }

    public function test_the_plan_cards_order_from_the_admin(): void
    {
        $this->brandPack();

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSee('action="'.route('admin.order.quote', 'supported').'"', false)
            ->assertSee('Order Supported')
            ->assertSee('Your Brand pack counts towards the first year')
            ->assertDontSee('id="order-dialog"', false);
    }

    public function test_a_quote_sends_key_and_address_and_opens_the_order_window(): void
    {
        $key = $this->brandPack();
        Http::fake([self::SHOP.'/quote' => Http::response($this->quote())]);

        $this->actingAs($this->user)->post('/admin/order/supported/quote')->assertRedirect('/admin/branding#plan');

        Http::assertSent(fn (Request $request) => $request->url() === self::SHOP.'/quote'
            && $request['plan'] === 'supported' && $request['domain'] === 'status.example.com' && $request['key'] === $key);

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSee('id="order-dialog"', false)
            ->assertSee('Order Supported')
            ->assertSee('€ 149.00')
            ->assertSee('Brand pack you already own')
            ->assertSee('€ 79.00')
            ->assertSee('€ 70.00')
            ->assertSee('status.example.com')
            ->assertSee('klant@example.com')
            ->assertSee('action="'.route('admin.order.start', 'supported').'"', false)
            ->assertSee('Continue to payment');
    }

    public function test_the_order_window_shows_what_changes_and_the_old_price(): void
    {
        $this->brandPack();
        Http::fake([self::SHOP.'/quote' => Http::response($this->quote())]);
        $this->actingAs($this->user)->post('/admin/order/supported/quote');

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSeeInOrder(['id="order-dialog"', 'Brand pack', 'Supported', 'Status pages', '1', 'Up to 5', 'Support', 'None',
                'By email, within a working day', 'Branding', 'Yours', 'Stays yours, no end date', 'Your order', 'To pay today', '€ 70.00', 'class="was"', '€ 149.00'], false);
    }

    public function test_the_plans_are_one_ladder_with_the_next_step_marked(): void
    {
        $this->brandPack();

        $html = $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSeeInOrder(['Your plan', 'Free', 'Included', 'Brand pack', 'Active · no end date', 'Supported', 'Order Supported', 'Commercial', 'Request a quote'])
            ->assertDontSee('Multi page')->getContent();

        $this->assertMatchesRegularExpression('/class="pl-c has at" role="listitem" data-plan="brand_pack"/', $html);
        $this->assertMatchesRegularExpression('/<button class="btn " type="submit">Order Supported/', $html);
        $this->assertMatchesRegularExpression('/<button class="btn ghost" type="button" data-quote-open/', $html);
    }

    public function test_a_quote_for_a_commercial_licence_travels_like_feedback(): void
    {
        config(['pharos.feedback_url' => 'https://support.test/feedback']);
        Http::fake(['https://support.test/feedback' => Http::response(['ticket' => 41], 201)]);

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSee('id="quote-dialog"', false)->assertSee('action="'.route('admin.quote').'"', false)
            ->assertSeeInOrder(['Your own changes', 'Open licence', 'May stay private', 'Your request', 'Send request']);

        $this->actingAs($this->user)->post('/admin/quote', ['organisation' => 'Acme B.V.', 'email' => 'buyer@example.com', 'pages' => 12,
            'message' => 'We host pages for customers.', 'with_context' => '1'])
            ->assertSessionHas('status', 'Thanks, your request is with the Pharos team (ticket #41). We answer at buyer@example.com.');

        Http::assertSent(fn (Request $request) => $request['kind'] === 'question' && $request['email'] === 'buyer@example.com'
            && $request['message'] === "Commercial licence: request for a quote\nOrganisation: Acme B.V.\nStatus pages: 12\n\nWe host pages for customers."
            && is_array($request['context']));
    }

    public function test_a_quote_that_does_not_arrive_keeps_the_form_and_bad_input_is_refused(): void
    {
        config(['pharos.feedback_url' => 'https://support.test/feedback']);
        Http::fake(['https://support.test/feedback' => Http::response('down', 503)]);

        $this->actingAs($this->user)->post('/admin/quote', ['organisation' => 'Acme B.V.', 'email' => 'buyer@example.com', 'pages' => 3])
            ->assertSessionHasErrors('quote')->assertSessionHasInput('organisation', 'Acme B.V.');
        $this->actingAs($this->user)->post('/admin/quote', ['organisation' => '', 'email' => 'nope', 'pages' => 0])
            ->assertSessionHasErrors(['organisation', 'email', 'pages']);
    }

    public function test_the_order_window_may_send_the_browser_on_to_stripe(): void
    {
        // Chrome applies form-action to the redirect that follows a form too: without
        // Stripe in it, Continue to payment does nothing at all.
        Http::fake([self::SHOP.'/quote' => Http::response($this->quote())]);

        $plain = $this->actingAs($this->user)->get('/admin/branding')->headers->get('Content-Security-Policy');
        $this->assertDoesNotMatchRegularExpression('/form-action[^;]*stripe/', $plain);

        $this->actingAs($this->user)->post('/admin/order/supported/quote');
        $window = $this->actingAs($this->user)->get('/admin/branding')->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/form-action 'self'[^;]* https:\/\/checkout\.stripe\.com(;|$)/", $window);
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-/", $window);
    }

    public function test_without_a_key_only_the_address_is_sent(): void
    {
        Http::fake([self::SHOP.'/quote' => Http::response($this->quote(['plan' => 'brand-pack', 'name' => 'Brand pack', 'mode' => 'payment',
            'price' => 7900, 'deductions' => [], 'total' => 7900, 'renews' => null, 'issued_to' => null]))]);

        $this->actingAs($this->user)->post('/admin/order/brand_pack/quote')->assertRedirect('/admin/branding#plan');

        Http::assertSent(fn (Request $request) => $request['plan'] === 'brand-pack' && ! isset($request['key']));
        $this->actingAs($this->user)->get('/admin/branding')
            ->assertSee('One payment, no renewal.')
            ->assertSee('Pharos sent this address to shop.test')
            ->assertDontSee('you already own');
    }

    public function test_an_unreachable_shop_falls_back_to_the_website(): void
    {
        Http::fake([self::SHOP.'/*' => Http::response('down', 503)]);

        $this->actingAs($this->user)->post('/admin/order/supported/quote')
            ->assertRedirect(rtrim(config('pharos.portal_buy_url'), '/').'/supported');
        $this->actingAs($this->user)->post('/admin/order/supported')
            ->assertRedirect('/admin/branding#plan')->assertSessionHasErrors('order');
        $this->assertNull(Setting::get('license.order_secret'));
    }

    public function test_start_sends_the_buyer_to_stripe_and_keeps_the_claim_secret_here(): void
    {
        $this->brandPack();
        Http::fake([self::SHOP.'/start' => Http::response(['url' => 'https://checkout.stripe.com/c/pay/cs_test_1'])]);

        $this->actingAs($this->user)->post('/admin/order/supported')->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

        $pending = json_decode((string) Setting::get('license.order_secret'), true);
        $this->assertSame('supported', $pending['plan']);
        Http::assertSent(fn (Request $request) => $request['claim_hash'] === hash('sha256', $pending['claim'])
            && $request['return_url'] === 'https://status.example.com/admin/order/return'
            && ! str_contains($request->body(), $pending['claim']));
    }

    public function test_only_a_stripe_address_is_followed(): void
    {
        Http::fake([self::SHOP.'/start' => Http::response(['url' => 'https://evil.example.org/pay'])]);

        $this->actingAs($this->user)->post('/admin/order/supported')->assertRedirect('/admin/branding#plan')->assertSessionHasErrors('order');
        $this->assertNull(Setting::get('license.order_secret'));
    }

    protected function pending(int $ageHours = 0): string
    {
        Setting::put('license.order_secret', json_encode(['claim' => 'the-secret', 'plan' => 'supported', 'at' => now()->subHours($ageHours)->timestamp]));

        return 'the-secret';
    }

    public function test_back_from_payment_the_key_is_fetched_and_activated(): void
    {
        $this->brandPack();
        $this->pending();
        $new = $this->key([License::FEATURE_BRAND_PACK, 'supported', License::FEATURE_MULTI_PAGES], ['limits' => ['status_pages' => 5], 'expires_at' => '2027-12-04']);
        Http::fake([self::SHOP.'/claim' => Http::response(['key' => $new])]);

        $this->actingAs($this->user)->get('/admin/order/return?order=paid')->assertRedirect('/admin/branding#plan');
        $this->actingAs($this->user)->get('/admin/branding')
            ->assertRedirect('/admin/branding')
            ->assertSessionHas('status', 'Payment received. Key activated for klant@example.com. Plan: Supported.');

        Http::assertSent(fn (Request $request) => $request->url() === self::SHOP.'/claim' && $request['claim'] === 'the-secret');
        $this->assertSame($new, app(License::class)->key());
        $this->assertNull(Setting::get('license.order_secret'));
    }

    public function test_a_key_that_is_not_there_yet_shows_the_waiting_line_and_is_tried_again(): void
    {
        $old = $this->brandPack();
        $this->pending();
        Http::fake([self::SHOP.'/claim' => Http::sequence()->push(['message' => 'No key for this order yet.'], 404)->push(['key' => $this->key([License::FEATURE_BRAND_PACK, 'supported'])])]);

        $this->actingAs($this->user)->get('/admin/order/return?order=paid')->assertRedirect('/admin/branding#plan');
        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSee('Payment received.')->assertSee('Waiting for your new key')->assertSee('Check again');
        $this->assertSame($old, app(License::class)->key());

        $this->actingAs($this->user)->get('/admin/branding')->assertRedirect('/admin/branding');
        $this->assertNotSame($old, app(License::class)->key());
    }

    public function test_an_abandoned_order_is_checked_quietly_and_forgotten_after_a_day(): void
    {
        $this->pending();
        Http::fake([self::SHOP.'/claim' => Http::response(['message' => 'No key for this order yet.'], 404)]);

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()->assertDontSee('Payment received.');
        Http::assertSentCount(1);

        $this->pending(ageHours: 25);
        $this->actingAs($this->user)->get('/admin/branding')->assertOk();
        Http::assertSentCount(1);
        $this->assertNull(Setting::get('license.order_secret'));
    }

    public function test_a_cancelled_payment_changes_nothing(): void
    {
        $old = $this->brandPack();
        $this->pending();
        Http::fake();

        $this->actingAs($this->user)->get('/admin/order/return?order=cancelled')
            ->assertRedirect('/admin/branding#plan')
            ->assertSessionHas('status', 'Order cancelled. Nothing was charged and nothing changed.');

        Http::assertNothingSent();
        $this->assertSame($old, app(License::class)->key());
        // A link somebody else made the browser follow must not make a paid order's key go missing.
        $this->assertNotNull(Setting::get('license.order_secret'));
    }

    public function test_a_paid_order_that_waits_for_its_key_is_not_replaced_by_a_new_one(): void
    {
        $this->pending();
        Http::fake([self::SHOP.'/claim' => Http::response(['message' => 'No key for this order yet.'], 404)]);
        $this->actingAs($this->user)->get('/admin/order/return?order=paid')->assertRedirect('/admin/branding#plan');

        $this->actingAs($this->user)->post('/admin/order/supported/quote')->assertRedirect('/admin/branding#plan');
        $this->actingAs($this->user)->post('/admin/order/supported')->assertRedirect('/admin/branding#plan');

        Http::assertNothingSent();
        $this->assertSame('the-secret', json_decode((string) Setting::get('license.order_secret'), true)['claim']);

        // Half an hour on something went wrong: the line goes, ordering opens, the key is still looked for.
        $this->travel(31)->minutes();
        $this->actingAs($this->user)->get('/admin/branding')->assertOk()->assertDontSee('Waiting for your new key');
        Http::assertSentCount(1);
        Http::fake([self::SHOP.'/quote' => Http::response($this->quote())]);
        $this->actingAs($this->user)->post('/admin/order/supported/quote')->assertSessionHas('order');
    }

    public function test_the_claim_secret_stays_out_of_the_audit_log(): void
    {
        Http::fake([self::SHOP.'/start' => Http::response(['url' => 'https://checkout.stripe.com/c/pay/cs_test_1']),
            self::SHOP.'/claim' => Http::response(['message' => 'No key for this order yet.'], 404)]);

        $this->actingAs($this->user)->post('/admin/order/supported');
        $this->actingAs($this->user)->get('/admin/order/return?order=paid');
        $claim = json_decode((string) Setting::get('license.order_secret'), true)['claim'];
        $this->actingAs($this->user)->post('/admin/order/supported');

        $this->assertGreaterThan(0, AuditEntry::query()->count());
        $this->assertStringNotContainsString($claim, AuditEntry::query()->get()->toJson());
    }

    public function test_a_key_that_does_not_verify_is_refused_with_the_reason(): void
    {
        $old = $this->brandPack();
        $this->pending();
        Http::fake([self::SHOP.'/claim' => Http::response(['key' => $this->key([License::FEATURE_BRAND_PACK], ['issued_for' => 'other.example.org'])])]);

        $this->actingAs($this->user)->get('/admin/branding')->assertRedirect('/admin/branding')->assertSessionHasErrors('order');
        $this->assertSame($old, app(License::class)->key());
        $this->assertNull(Setting::get('license.order_secret'));
    }

    public function test_only_an_installation_administrator_orders(): void
    {
        Http::fake();
        $member = User::create(['name' => 'Member', 'email' => 'member@example.com', 'password' => Hash::make('secret-secret'), 'role' => 'user']);

        $this->actingAs($member)->post('/admin/order/supported/quote')->assertForbidden();
        $this->actingAs($member)->post('/admin/order/supported')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_only_plans_the_shop_sells_at_checkout_can_be_ordered(): void
    {
        Http::fake();

        $this->actingAs($this->user)->post('/admin/order/commercial/quote')->assertNotFound();
        $this->actingAs($this->user)->post('/admin/order/free')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_an_installation_without_a_public_address_keeps_the_link_to_the_website(): void
    {
        config(['app.url' => 'http://localhost']);
        URL::forceRootUrl('http://localhost');
        URL::forceScheme('http');

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertDontSee('admin/order/supported/quote', false)
            ->assertSee(rtrim(config('pharos.portal_buy_url'), '/').'/supported', false);
    }
}
