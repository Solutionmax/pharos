<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\License;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Ordering a Pages pack: the same road as the Brand pack, from Branding and from Status pages. */
class PagesPackOrderTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'https://shop.test/account/order';

    private const BRAND = License::FEATURE_BRAND_PACK;

    private const MULTI = License::FEATURE_MULTI_PAGES;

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
        URL::forceRootUrl('https://status.example.com');
        URL::forceScheme('https');
        Cache::flush();

        $this->user = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('secret-secret')]);
    }

    /**
     * @param  list<string>  $features
     * @param  array<string, int>  $limits
     */
    protected function key(array $features, array $limits = [], array $more = []): string
    {
        $json = json_encode(['product' => 'pharos', 'issued_to' => 'klant@example.com', 'features' => $features, 'issued_at' => '2026-12-04']
            + ($limits === [] ? [] : ['limits' => $limits]) + $more, JSON_UNESCAPED_SLASHES);
        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return $b64($json).'.'.$b64(sodium_crypto_sign_detached($json, $this->secret));
    }

    protected function holds(string $key): string
    {
        $this->assertTrue(app(License::class)->store($key));

        return $key;
    }

    protected function quote(array $more = []): array
    {
        return $more + ['plan' => 'pages-pack', 'name' => 'Pages pack', 'mode' => 'payment', 'currency' => 'eur', 'price' => 5900,
            'deductions' => [], 'total' => 5900, 'renews' => null, 'issued_to' => 'klant@example.com'];
    }

    // ---------- where the pack is offered ----------

    public function test_branding_offers_the_pack_next_to_the_ladder_as_a_one_time_item(): void
    {
        $html = $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSeeInOrder(['Your plan', 'Free', 'Brand pack', 'Supported', 'Commercial', 'Pages pack', 'One time',
                'Three extra status pages, bought once. For when you need more pages and no yearly plan.', 'Order Pages pack'])
            ->assertSee('action="'.route('admin.order.quote', 'pages_pack').'"', false)
            ->getContent();

        // A one time item beside the ladder, not a fifth step on it.
        $this->assertDoesNotMatchRegularExpression('/class="pl-c[^"]*"[^>]*data-plan="pages_pack"/', $html);
    }

    public function test_branding_says_what_the_packs_add(): void
    {
        $this->holds($this->key([self::BRAND], ['extra_pages' => 3]));
        StatusPage::create(['name' => 'Harbor', 'slug' => 'harbor']);

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSee('Status pages: 1 + 3 from the Pages pack, 2 in use')
            ->assertSee('Order Pages pack');
    }

    public function test_a_supported_key_with_a_pack_counts_five_plus_three_and_says_what_stays(): void
    {
        $this->holds($this->key([self::BRAND, self::MULTI], ['status_pages' => 5, 'extra_pages' => 3], ['expires_at' => now()->addYear()->toDateString()]));

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSee('1 of 8 pages in use')
            ->assertSee('Status pages: 5 + 3 from the Pages pack, 1 in use')
            ->assertSee('the page limit becomes 1 + 3 from the Pages pack')
            ->assertDontSee('new pages cannot be created');
    }

    public function test_after_the_year_the_pack_still_counts(): void
    {
        $this->holds($this->key([self::BRAND, self::MULTI], ['status_pages' => 5, 'extra_pages' => 3], ['expires_at' => '2026-08-01']));
        StatusPage::create(['name' => 'Harbor', 'slug' => 'harbor']);

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSee('Status pages: 1 + 3 from the Pages pack, 2 in use')
            ->assertSee('The page limit is now 1 + 3 from the Pages pack.')
            ->assertDontSee('new pages cannot be created and archived pages cannot be reactivated');

        $this->actingAs($this->user)->get('/admin/pages')->assertOk()
            ->assertSee('2 of 4 pages in use (1 + 3 from the Pages pack)')
            ->assertSee('Create page');
    }

    public function test_an_unlimited_plan_is_not_offered_the_pack(): void
    {
        $this->holds($this->key([self::BRAND, self::MULTI], ['extra_pages' => 3], ['expires_at' => now()->addYear()->toDateString()]));
        Http::fake();

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertDontSee('Order Pages pack')->assertSee('1 page in use, no limit');
        $this->actingAs($this->user)->post('/admin/order/pages_pack/quote')->assertNotFound();
        $this->actingAs($this->user)->post('/admin/order/pages_pack')->assertNotFound();
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), self::SHOP));
    }

    public function test_status_pages_offers_the_pack_where_the_limit_is_reached(): void
    {
        $this->actingAs($this->user)->get('/admin/pages')->assertOk()
            ->assertSee('1 of 1 pages in use')
            ->assertSeeInOrder(['Page limit reached, see plans', 'Order Pages pack'])
            ->assertSee('action="'.route('admin.order.quote', 'pages_pack').'"', false);

        $this->holds($this->key([], ['extra_pages' => 3]));
        $this->actingAs($this->user)->get('/admin/pages')->assertOk()
            ->assertSee('1 of 4 pages in use (1 + 3 from the Pages pack)')
            ->assertSee('Create page')
            ->assertDontSee('Order Pages pack');
    }

    public function test_without_a_public_address_both_screens_link_to_the_website(): void
    {
        config(['app.url' => 'http://localhost']);
        URL::forceRootUrl('http://localhost');
        URL::forceScheme('http');
        $shop = rtrim(config('pharos.portal_buy_url'), '/').'/pages-pack';

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertDontSee('admin/order/pages_pack/quote', false)->assertSee('href="'.$shop.'"', false);
        $this->actingAs($this->user)->get('/admin/pages')->assertOk()
            ->assertDontSee('admin/order/pages_pack/quote', false)->assertSee('href="'.$shop.'"', false);
    }

    // ---------- the order ----------

    public function test_a_quote_for_the_pack_opens_the_same_order_window(): void
    {
        $key = $this->holds($this->key([self::BRAND, self::MULTI], ['status_pages' => 5], ['expires_at' => now()->addYear()->toDateString()]));
        Http::fake([self::SHOP.'/quote' => Http::response($this->quote())]);

        $this->actingAs($this->user)->post('/admin/order/pages_pack/quote')->assertRedirect('/admin/branding#plan');

        Http::assertSent(fn (Request $request) => $request->url() === self::SHOP.'/quote'
            && $request['plan'] === 'pages-pack' && $request['domain'] === 'status.example.com' && $request['key'] === $key);

        $response = $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSeeInOrder(['id="order-dialog"', 'Order', 'One time', 'Supported', 'Pages pack',
                'Status pages', 'Up to 5', '5 + 3', 'Extra pages', 'None', '3, no end date',
                'status.example.com', 'klant@example.com', 'Your order', 'Pages pack', '€ 59.00', 'To pay today', '€ 59.00',
                'One payment, no renewal.', 'Continue to payment'], false)
            ->assertSee('action="'.route('admin.order.start', 'pages_pack').'"', false)
            ->assertDontSee('class="was"', false)
            ->assertDontSee('you already own');
        $this->assertMatchesRegularExpression("/form-action 'self'[^;]* https:\/\/checkout\.stripe\.com(;|$)/", $response->headers->get('Content-Security-Policy'));
    }

    public function test_a_second_pack_counts_on_from_the_first(): void
    {
        $this->holds($this->key([self::BRAND], ['extra_pages' => 3]));
        Http::fake([self::SHOP.'/quote' => Http::response($this->quote())]);
        $this->actingAs($this->user)->post('/admin/order/pages_pack/quote');

        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSeeInOrder(['id="order-dialog"', 'Status pages', '1 + 3', '1 + 6', 'Extra pages', '3', '6, no end date'], false);
    }

    public function test_without_a_key_the_pack_is_a_new_licence_for_this_address(): void
    {
        Http::fake([self::SHOP.'/quote' => Http::response($this->quote(['issued_to' => null]))]);

        $this->actingAs($this->user)->post('/admin/order/pages_pack/quote')->assertRedirect('/admin/branding#plan');

        Http::assertSent(fn (Request $request) => $request['plan'] === 'pages-pack' && ! isset($request['key']));
        $this->actingAs($this->user)->get('/admin/branding')->assertOk()
            ->assertSeeInOrder(['id="order-dialog"', 'Free', 'Pages pack', 'Status pages', '1', '1 + 3'], false)
            ->assertSee('The email address you give on the payment page')
            ->assertSee('To prepare this order, Pharos sent this address to shop.test');
    }

    public function test_start_sends_the_pack_to_stripe_and_remembers_it(): void
    {
        Http::fake([self::SHOP.'/start' => Http::response(['url' => 'https://checkout.stripe.com/c/pay/cs_test_pages'])]);

        $this->actingAs($this->user)->post('/admin/order/pages_pack')->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_pages');

        $pending = json_decode((string) Setting::get('license.order_secret'), true);
        $this->assertSame('pages_pack', $pending['plan']);
        Http::assertSent(fn (Request $request) => $request['plan'] === 'pages-pack' && $request['claim_hash'] === hash('sha256', $pending['claim']));
    }

    public function test_back_from_payment_the_new_key_adds_the_pages(): void
    {
        $this->holds($this->key([self::BRAND, self::MULTI], ['status_pages' => 5], ['expires_at' => '2027-12-04']));
        Setting::put('license.order_secret', json_encode(['claim' => 'the-secret', 'plan' => 'pages_pack', 'at' => now()->timestamp]));
        $new = $this->key([self::BRAND, self::MULTI], ['status_pages' => 5, 'extra_pages' => 3], ['expires_at' => '2027-12-04']);
        Http::fake([self::SHOP.'/claim' => Http::response(['key' => $new])]);

        $this->actingAs($this->user)->get('/admin/order/return?order=paid')->assertRedirect('/admin/branding#plan');
        $this->actingAs($this->user)->get('/admin/branding')->assertRedirect('/admin/branding')
            ->assertSessionHas('status', 'Payment received. Key activated for klant@example.com. Plan: Supported. Status pages: 5 + 3 from the Pages pack.');

        $this->assertSame($new, app(License::class)->key());
        $this->assertSame(8, app(License::class)->statusPageLimit());
    }

    public function test_an_unreachable_shop_falls_back_to_the_website(): void
    {
        Http::fake([self::SHOP.'/*' => Http::response('down', 503)]);

        $this->actingAs($this->user)->post('/admin/order/pages_pack/quote')
            ->assertRedirect(rtrim(config('pharos.portal_buy_url'), '/').'/pages-pack');
        $this->actingAs($this->user)->post('/admin/order/pages_pack')
            ->assertRedirect('/admin/branding#plan')->assertSessionHasErrors('order');
        $this->assertNull(Setting::get('license.order_secret'));
    }

    public function test_the_fallback_to_the_website_is_allowed_by_the_page_policy(): void
    {
        // Chrome applies form-action to the redirect after a form: without the website in it
        // the fallback does nothing at all. Stripe stays only on the page with the window.
        config(['pharos.portal_buy_url' => 'https://shop.example.org:8443/account/buy']);
        $formAction = fn (string $policy) => preg_match('/form-action ([^;]*)/', $policy, $m) ? $m[1] : '';

        $branding = $this->actingAs($this->user)->get('/admin/branding')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString(' https://shop.example.org:8443', $formAction($branding));
        $this->assertStringNotContainsString('stripe', $formAction($branding));

        $pages = $this->actingAs($this->user)->get('/admin/pages')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString(' https://shop.example.org:8443', $formAction($pages));

        // Room for more pages: no order button, so the plain policy.
        $this->holds($this->key([], ['extra_pages' => 3]));
        $roomy = $this->actingAs($this->user)->get('/admin/pages')->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('shop.example.org', $formAction($roomy));

        Http::fake([self::SHOP.'/quote' => Http::response($this->quote())]);
        $this->actingAs($this->user)->post('/admin/order/pages_pack/quote');
        $window = $this->actingAs($this->user)->get('/admin/branding')->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/form-action 'self'[^;]* https:\/\/shop\.example\.org:8443 https:\/\/checkout\.stripe\.com(;|$)/", $window);
    }

    public function test_without_a_public_address_the_policy_stays_plain(): void
    {
        config(['app.url' => 'http://localhost']);
        URL::forceRootUrl('http://localhost');
        URL::forceScheme('http');

        // The buttons are plain links then, and a link is not a form.
        $policy = $this->actingAs($this->user)->get('/admin/branding')->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('solutionmax', $policy);
    }

    public function test_an_older_shop_that_does_not_sell_the_pack_falls_back_to_the_website(): void
    {
        // What a shop from before the pack answers: its plan list does not hold it.
        Http::fake([self::SHOP.'/quote' => Http::response(['message' => 'The selected plan is invalid.', 'errors' => ['plan' => ['The selected plan is invalid.']]], 422)]);

        $this->actingAs($this->user)->post('/admin/order/pages_pack/quote')
            ->assertRedirect(rtrim(config('pharos.portal_buy_url'), '/').'/pages-pack');
    }

    public function test_only_an_installation_administrator_orders_the_pack(): void
    {
        Http::fake();
        $member = User::create(['name' => 'Member', 'email' => 'member@example.com', 'password' => Hash::make('secret-secret'), 'role' => 'user']);

        $this->actingAs($member)->post('/admin/order/pages_pack/quote')->assertForbidden();
        $this->actingAs($member)->post('/admin/order/pages_pack')->assertForbidden();
        Http::assertNothingSent();
    }
}
