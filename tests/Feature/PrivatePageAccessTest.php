<?php

namespace Tests\Feature;

use App\Enums\CheckType;
use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\PrivatePageController;
use App\Mail\IncidentNoticeMail;
use App\Models\ApiToken;
use App\Models\Check;
use App\Models\Component;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\PageContext;
use App\Services\PrivatePages;
use App\Services\PrivatePass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PrivatePageAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'harbour lights 42';

    private StatusPage $page;

    private Component $component;

    private Incident $incident;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->create(['role' => UserRole::Admin]);
        $this->page = StatusPage::default();
        $this->page->forceFill(['is_published' => true, 'is_private' => true, 'private_password' => self::PASSWORD])->save();
        PrivatePages::renewKey($this->page);
        $this->component = Component::create(['name' => 'Ledger database']);
        $this->incident = Incident::create(['name' => 'Ledger writes slow', 'status' => IncidentStatus::Investigating, 'visibility' => 'public', 'occurred_at' => now()]);
        $this->incident->updates()->create(['status' => IncidentStatus::Investigating, 'message' => 'Looking into it.']);
        $this->incident->components()->attach($this->component->id, ['status' => 2]);
    }

    public function test_the_sign_in_page_carries_the_brand_only_while_the_default_page_is_public(): void
    {
        app(PageContext::class)->run($this->page->id, fn () => Setting::put('brand.name', 'Ledger Bank'));

        $this->get('/admin/login')->assertOk()->assertDontSee('Ledger Bank')->assertSee('<title>Sign in</title>', false);

        $this->page->forceFill(['is_private' => false])->save();
        $this->get('/admin/login')->assertOk()->assertSee('Ledger Bank');
    }

    public function test_the_right_password_opens_the_page_and_everything_on_it(): void
    {
        $this->get('/incidents/'.$this->incident->id)->assertRedirect('/access?to=%2Fincidents%2F'.$this->incident->id);
        $door = $this->get('/access?to=/incidents/'.$this->incident->id)->assertOk()
            ->assertSee('Enter the password')->assertDontSee('Ledger');
        $this->assertPrivate($door);

        $in = $this->post('/access', ['password' => self::PASSWORD, 'to' => '/incidents/'.$this->incident->id])
            ->assertRedirect('/incidents/'.$this->incident->id)->assertCookie(PrivatePass::COOKIE);
        $cookie = $in->getCookie(PrivatePass::COOKIE, false);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertGreaterThan(now()->addDays(29)->getTimestamp(), $cookie->getExpiresTime());

        $pass = [PrivatePass::COOKIE => $cookie->getValue()];
        $this->assertPrivate($this->visit($pass, '/')->assertOk()->assertSee('Ledger database'));
        $this->visit($pass, '/incidents/'.$this->incident->id)->assertOk()->assertSee('Ledger writes slow');
        $this->visit($pass, '/reports')->assertOk()->assertSee('Ledger database');
        $this->assertPrivate($this->visit($pass, '/reports.csv')->assertOk());
        $this->assertStringContainsString('Ledger database', $this->visit($pass, '/reports.csv')->getContent());
        $this->assertPrivate($this->visit($pass, '/feed.xml')->assertOk()->assertSee('Ledger writes slow'));
        $this->visitJson($pass, '/api/v1/components')->assertOk()->assertJsonFragment(['name' => 'Ledger database']);
        $this->visit($pass, '/access')->assertOk()->assertSee('Sign out');
    }

    public function test_a_wrong_password_is_refused_and_counts_toward_the_limit(): void
    {
        for ($i = 0; $i < PrivatePageController::MAX_PER_IP; $i++) {
            $this->post('/access', ['password' => 'guess '.$i])->assertRedirect('/access')
                ->assertSessionHasErrors(['password' => 'That password does not open this page.'])
                ->assertCookieMissing(PrivatePass::COOKIE);
        }

        // The right password from the same address no longer gets through for now.
        $this->post('/access', ['password' => self::PASSWORD])->assertRedirect('/access')
            ->assertSessionHasErrors('password')->assertCookieMissing(PrivatePass::COOKIE);
        $this->assertStringStartsWith('Too many attempts.', session('errors')->first('password'));

        // Another address still may, until the page as a whole had its share.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->post('/access', ['password' => self::PASSWORD])->assertRedirect('/')->assertCookie(PrivatePass::COOKIE);
        for ($i = 0; $i < PrivatePageController::MAX_PER_PAGE; $i++) {
            RateLimiter::hit('private-page:'.$this->page->id, PrivatePageController::DECAY_PAGE_SECONDS);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.10'])
            ->post('/access', ['password' => self::PASSWORD])->assertRedirect('/access')->assertCookieMissing(PrivatePass::COOKIE);
    }

    public function test_the_key_opens_the_feed_badges_and_widget_and_nothing_else(): void
    {
        $key = PrivatePages::key($this->page);

        $this->assertPrivate($this->get('/feed.xml?key='.$key)->assertOk()->assertSee('Ledger writes slow'));
        $this->get('/badges/components/'.$this->component->id.'.svg?key='.$key)->assertOk()->assertSee('Ledger database');
        $this->get('/widget.json?key='.$key)->assertOk()->assertJsonPath('status', 1);
        $this->assertPrivate($this->get('/status.json?key='.$key)->assertOk()->assertSee('Ledger database'));
        $script = $this->get('/embed.js?key='.$key)->assertOk()->getContent();
        $this->assertStringContainsString('widget.json?key='.$key, $script);

        foreach (['/feed.xml', '/badges/components/'.$this->component->id.'.svg', '/widget.json', '/status.json', '/embed.js'] as $path) {
            $this->get($path)->assertNotFound();
            $this->get($path.'?key=wrong'.$key)->assertNotFound();
            $this->get($path.'?key[]='.$key)->assertNotFound();
        }

        // The key is no password: the page, its reports, downloads and API stay shut.
        $this->get('/?key='.$key)->assertRedirect();
        $this->get('/incidents/'.$this->incident->id.'?key='.$key)->assertRedirect();
        $this->get('/reports?key='.$key)->assertRedirect();
        $this->get('/reports.csv?key='.$key)->assertNotFound();
        $this->getJson('/api/v1/components?key='.$key)->assertUnauthorized();
        $this->post('/subscribe?key='.$key, ['email' => 'a@example.net'])->assertNotFound();
    }

    public function test_signing_out_closes_the_page_again(): void
    {
        $pass = $this->unlock();
        // One click: Sign out in the footer is a form that ends the pass, not a link to the lock screen.
        $this->visit($pass, '/')->assertSee('<form class="leave" method="POST" action="http://localhost/access">', false)
            ->assertSee('<input type="hidden" name="_method" value="DELETE">', false)->assertSee('Sign out')
            ->assertDontSee('<a href="http://localhost/access">', false);

        $out = $this->call('DELETE', '/access', [], $pass)->assertRedirect('/access');
        $this->assertLessThan(time(), $out->getCookie(PrivatePass::COOKIE, false)->getExpiresTime());
        $this->get('/')->assertRedirect('/access');
    }

    public function test_a_new_password_signs_every_visitor_out(): void
    {
        $pass = $this->unlock();
        $this->visit($pass, '/')->assertOk();

        $this->page->forceFill(['private_password' => 'a brand new password'])->save();

        $this->visit($pass, '/')->assertRedirect('/access');
        $this->visit($pass, '/feed.xml')->assertNotFound();
    }

    public function test_how_long_a_visitor_stays_in_follows_the_page_setting(): void
    {
        $pass = $this->unlock();
        $this->travel(29)->days();
        $this->visit($pass, '/')->assertOk();

        // Shortened afterwards: it holds for passes already given out too.
        $this->page->forceFill(['private_remember' => '1d'])->save();
        $this->visit($pass, '/')->assertRedirect('/access');

        $this->travelBack();
        $this->page->forceFill(['private_remember' => 'session'])->save();
        $session = $this->post('/access', ['password' => self::PASSWORD])->getCookie(PrivatePass::COOKIE, false);
        $this->assertSame(0, $session->getExpiresTime());
        $this->travel(11)->hours();
        $this->visit([PrivatePass::COOKIE => $session->getValue()], '/')->assertOk();
        $this->travel(2)->hours();
        $this->visit([PrivatePass::COOKIE => $session->getValue()], '/')->assertRedirect('/access');
    }

    public function test_a_forged_or_borrowed_pass_opens_nothing(): void
    {
        $second = StatusPage::create(['name' => 'Second', 'slug' => 'second', 'is_published' => true]);
        $second->forceFill(['is_private' => true, 'private_password' => 'second password'])->save();
        $secondPass = $this->post('/status/second/access', ['password' => 'second password'])
            ->assertRedirect('/status/second')->getCookie(PrivatePass::COOKIE, false)->getValue();

        // A pass for the second page does not open the first ...
        $this->visit([PrivatePass::COOKIE => $secondPass], '/')->assertRedirect('/access');
        $this->visit([PrivatePass::COOKIE => $secondPass], '/status/second')->assertOk();
        // ... and rewriting its page id breaks the MAC.
        $forged = preg_replace('/^\d+\./', $this->page->id.'.', $secondPass);
        $this->visit([PrivatePass::COOKIE => $forged], '/')->assertRedirect('/access');
        $this->visit([PrivatePass::COOKIE => 'nonsense'], '/')->assertRedirect('/access');

        // Both passes live side by side in the one cookie.
        $both = $this->call('POST', '/access', ['password' => self::PASSWORD], [PrivatePass::COOKIE => $secondPass])->getCookie(PrivatePass::COOKIE, false)->getValue();
        $this->visit([PrivatePass::COOKIE => $both], '/')->assertOk();
        $this->visit([PrivatePass::COOKIE => $both], '/status/second')->assertOk();
    }

    public function test_admins_who_may_see_the_page_get_in_without_the_password(): void
    {
        $admin = User::query()->where('role', UserRole::Admin)->firstOrFail();
        // A signed in browser carries its session cookie, so the page is served with the session.
        $seen = $this->actingAs($admin)->withUnencryptedCookie(config('session.cookie'), 'returning')->get('/')->assertOk()->assertSee('Ledger database');
        $this->assertPrivate($seen);
        // So the downloads and the feed, which read no session, open in that browser too.
        $this->assertNotNull($seen->getCookie(PrivatePass::COOKIE, false));

        $stranger = User::factory()->create(['role' => UserRole::User]);
        $this->actingAs($stranger)->withUnencryptedCookie(config('session.cookie'), 'returning')->get('/')->assertRedirect('/access');
    }

    public function test_the_api_of_a_private_page_needs_a_token_for_it(): void
    {
        $this->getJson('/api/v1/components')->assertUnauthorized()->assertExactJson(['message' => 'This status page is private.']);
        $this->getJson('/api/v1/incidents')->assertUnauthorized();

        $admin = User::query()->where('role', UserRole::Admin)->firstOrFail();
        [, $plain] = ApiToken::issue('Reader', $admin, $this->page->id, 'read');
        $this->withToken($plain)->getJson('/api/v1/components')->assertOk()->assertJsonFragment(['name' => 'Ledger database']);

        $other = StatusPage::create(['name' => 'Other', 'slug' => 'other', 'is_published' => true]);
        [, $foreign] = ApiToken::issue('Other reader', $admin, $other->id, 'read');
        $this->withToken($foreign)->getJson('/api/v1/components')->assertUnauthorized();
    }

    /** The heartbeat token is its own credential: a cron job pings with plain `curl -fsS URL`, which sends GET. */
    public function test_a_heartbeat_on_a_private_page_takes_get_and_post_without_an_api_token(): void
    {
        $check = Check::create([
            'component_id' => $this->component->id, 'type' => CheckType::Heartbeat, 'target' => 'hb_private_job',
            'interval_seconds' => 60, 'retries' => 2, 'last_run_at' => now()->subDay(),
        ]);

        $this->getJson('/api/v1/heartbeat/hb_private_job')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertTrue($check->fresh()->last_run_at->isAfter(now()->subMinute()));
        $this->postJson('/api/v1/heartbeat/hb_private_job')->assertOk();

        // Still nothing about the page for a wrong token, and the rest of the API stays shut.
        $this->getJson('/api/v1/heartbeat/no-such-job')->assertNotFound()->assertExactJson(['error' => 'Unknown heartbeat']);
        $this->getJson('/api/v1/components')->assertUnauthorized();
    }

    public function test_a_private_page_with_its_own_domain_stays_on_the_address_it_was_asked_on(): void
    {
        $page = StatusPage::create(['name' => 'Harbour', 'slug' => 'harbour', 'is_published' => true, 'domain' => 'status.harbour.test']);
        $page->forceFill(['is_private' => true, 'private_password' => 'harbour password'])->save();
        app(PageContext::class)->run($page->id, fn () => Component::create(['name' => 'Harbour crane']));

        // No redirect to the domain: that would name it to someone without the password.
        $this->get('/status/harbour')->assertRedirect('/status/harbour/access');
        $pass = $this->post('/status/harbour/access', ['password' => 'harbour password'])
            ->assertRedirect('/status/harbour')->getCookie(PrivatePass::COOKIE, false)->getValue();
        $this->visit([PrivatePass::COOKIE => $pass], '/status/harbour')->assertOk()->assertSee('Harbour crane');

        // On its own domain the page is locked as well; that host needs its own pass.
        $this->get('https://status.harbour.test/')->assertRedirect('https://status.harbour.test/access');
        $this->get('https://status.harbour.test/access')->assertOk()->assertSee('status.harbour.test')->assertDontSee('Harbour crane')
            // The lock screen names nothing of the page, and a customer's domain is a name.
            ->assertDontSeeText('status.harbour.test');
    }

    /** Asked on the installation address, the page's forms and links stay there: its domain has no pass and another CSP. */
    public function test_a_private_page_asked_on_the_installation_address_subscribes_there(): void
    {
        Setting::put('subscribers.enabled', '1');
        $page = StatusPage::create(['name' => 'Harbour', 'slug' => 'harbour', 'is_published' => true, 'domain' => 'status.harbour.test']);
        $page->forceFill(['is_private' => true, 'private_password' => 'harbour password'])->save();
        $pass = $this->post('/status/harbour/access', ['password' => 'harbour password'])->getCookie(PrivatePass::COOKIE, false)->getValue();

        $html = $this->visit([PrivatePass::COOKIE => $pass], '/status/harbour')->assertOk()->getContent();

        $this->assertStringContainsString('action="http://localhost/status/harbour/subscribe" data-token-url="http://localhost/status/harbour/subscribe/token"', $html);
        $this->assertStringNotContainsString('status.harbour.test', $html);
        $this->visit([PrivatePass::COOKIE => $pass], '/status/harbour/subscribe/token')->assertOk()->assertJsonStructure(['token']);

        // On its own domain it keeps its own address.
        $domainPass = $this->post('https://status.harbour.test/access', ['password' => 'harbour password'])->getCookie(PrivatePass::COOKIE, false)->getValue();
        $this->visit([PrivatePass::COOKIE => $domainPass], 'https://status.harbour.test/')->assertOk()
            ->assertSee('action="https://status.harbour.test/subscribe"', false);
    }

    public function test_subscribing_needs_the_password_first(): void
    {
        Setting::put('subscribers.enabled', '1');
        $this->post('/subscribe', ['email' => 'new@example.net'])->assertNotFound();
        $this->get('/subscribe/token')->assertNotFound();
        $this->assertDatabaseMissing('subscribers', ['email' => 'new@example.net']);

        $pass = $this->unlock();
        $this->visit($pass, '/subscribe/token')->assertOk()->assertJsonStructure(['token']);
    }

    public function test_links_in_a_subscribers_mail_let_that_subscriber_in(): void
    {
        $subscriber = Subscriber::create(['email' => 'ann@example.net', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
        $update = IncidentUpdate::query()->where('incident_id', $this->incident->id)->firstOrFail();
        $html = (new IncidentNoticeMail($update, $subscriber))->render();

        $this->assertDoesNotMatchRegularExpression('#href="http://localhost/incidents/\d+"#', $html);
        $this->assertMatchesRegularExpression('#href="(http://localhost/subscribe/open/'.$subscriber->id.'\?[^"]*incident='.$this->incident->id.'[^"]*)"#', $html);
        preg_match('#href="(http://localhost/subscribe/open/'.$subscriber->id.'\?[^"]*incident=[^"]*)"#', $html, $link);
        $url = html_entity_decode($link[1]);

        $opened = $this->get($url)->assertRedirect('/incidents/'.$this->incident->id);
        $pass = [PrivatePass::COOKIE => $opened->getCookie(PrivatePass::COOKIE, false)->getValue()];
        $this->visit($pass, '/incidents/'.$this->incident->id)->assertOk()->assertSee('Ledger writes slow');

        // Unsubscribing and the preferences work without the password, as before.
        $this->get($subscriber->preferencesUrl())->assertOk()->assertSee('Ledger database');
        $this->get($subscriber->unsubscribeUrl())->assertOk();

        // Changed by a single character, or from someone who left, it opens nothing.
        $this->get(str_replace('incident='.$this->incident->id, 'incident='.($this->incident->id + 1), $url))->assertNotFound();
        $this->post($subscriber->unsubscribeUrl())->assertOk();
        $this->get($url)->assertNotFound();
    }

    public function test_an_error_on_a_private_page_names_nothing(): void
    {
        Setting::put('brand.name', 'Northwind Private');
        $pass = $this->unlock();

        $missing = $this->visit($pass, '/incidents/999999')->assertNotFound();
        $missing->assertDontSee('Northwind Private');
        $this->assertPrivate($missing);
        $this->get('/no/such/address')->assertNotFound()->assertDontSee('Northwind Private');
        $this->get('/access')->assertOk()->assertDontSee('Northwind Private');
    }

    /** A limit trips before the page is known: the error may not fall back on the default page's name and logo. */
    public function test_an_error_before_the_page_is_known_names_no_page(): void
    {
        $this->page->forceFill(['is_private' => false])->save();
        Setting::put('brand.name', 'Northwind Public');
        $page = StatusPage::create(['name' => 'Harbour', 'slug' => 'harbour', 'is_published' => true, 'domain' => 'status.harbour.test']);
        $page->forceFill(['is_private' => true, 'private_password' => 'harbour password'])->save();

        foreach (['/status/harbour/access', 'https://status.harbour.test/access'] as $lock) {
            $limited = null;
            for ($try = 0; $try < 12 && $limited === null; $try++) {
                $response = $this->post($lock, ['password' => 'wrong']);
                $limited = $response->getStatusCode() === 429 ? $response : null;
            }
            $this->assertNotNull($limited, $lock);
            $limited->assertDontSee('Northwind Public')->assertDontSee('rel="icon"', false);
        }

        // The public default page keeps its name on its own errors.
        $this->get('http://localhost/no/such/address')->assertNotFound()->assertSee('Northwind Public');
    }

    public function test_the_lock_screen_only_sends_visitors_to_this_host(): void
    {
        foreach (['//evil.test/x', 'https://evil.test/', '/\\evil.test', "/\tevil", 'incidents/1'] as $to) {
            $this->post('/access', ['password' => self::PASSWORD, 'to' => $to])->assertRedirect('/');
        }
        $this->post('/access', ['password' => self::PASSWORD, 'to' => '/reports?month=2026-11'])->assertRedirect('/reports?month=2026-11');
    }

    public function test_a_public_page_is_left_as_it_was(): void
    {
        $this->page->forceFill(['is_private' => false])->save();

        $page = $this->get('/')->assertOk()->assertSee('Ledger database')->assertDontSee('href="http://localhost/access"', false);
        $this->assertStringContainsString('public', (string) $page->headers->get('Cache-Control'));
        $this->assertNull($page->headers->get('X-Robots-Tag'));
        $this->get('/feed.xml')->assertOk();
        $this->get('/access')->assertRedirect('/');
    }

    /**
     * One request with the pass. Not withUnencryptedCookies(): that keeps the
     * cookie for every later request of the test, which would hide a sign out.
     *
     * @param  array<string, string>  $cookies
     */
    private function visit(array $cookies, string $uri): TestResponse
    {
        return $this->call('GET', $uri, [], $cookies);
    }

    /** @param  array<string, string>  $cookies */
    private function visitJson(array $cookies, string $uri): TestResponse
    {
        return $this->call('GET', $uri, [], $cookies, [], ['HTTP_ACCEPT' => 'application/json']);
    }

    /** @return array<string, string> the pass, as a cookie for the next requests */
    private function unlock(): array
    {
        $cookie = $this->post('/access', ['password' => self::PASSWORD])->assertRedirect('/')->getCookie(PrivatePass::COOKIE, false);

        return [PrivatePass::COOKIE => $cookie->getValue()];
    }

    private function assertPrivate(TestResponse $response): void
    {
        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cache);
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringNotContainsString('public', $cache);
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    }
}
