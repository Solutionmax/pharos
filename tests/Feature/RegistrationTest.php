<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Component;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\Registration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The optional registration: installer, Overview and Settings show one and the same state. */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = 'https://portal.test/account/register';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        config(['pharos.register_url' => self::PORTAL, 'app.url' => 'https://status.example.com']);
        // Requests in a test must arrive on the same host the installation says it has.
        URL::forceRootUrl('https://status.example.com');
        URL::forceScheme('https');
        $this->admin = User::create(['name' => 'Alex', 'email' => 'alex@example.com', 'password' => Hash::make('secret-secret')]);
    }

    private function answer(string $status, array $with = []): array
    {
        return $with + ['status' => $status, 'domain' => 'status.example.com', 'email' => 'alex@example.com', 'since' => $status === 'registered' ? '2026-12-17' : null];
    }

    private function register(array $with = []): TestResponse
    {
        return $this->actingAs($this->admin)->post('/admin/registration', $with + [
            'registration_domain' => 'https://status.example.com/', 'registration_email' => 'alex@example.com',
        ]);
    }

    private function assertPortalNotCalled(): void
    {
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), self::PORTAL));
    }

    public function test_nothing_is_sent_before_someone_presses_register(): void
    {
        Http::fake();
        $this->actingAs($this->admin);
        $this->get('/admin/overview')->assertOk()->assertSee('Register this install')->assertSee('Optional')->assertSee('1 optional');
        $this->get('/admin/settings')->assertOk()->assertSee('You can skip this.')
            ->assertSee('value="status.example.com"', false)->assertSee('value="alex@example.com"', false);
        $this->assertPortalNotCalled();
    }

    public function test_registering_sends_three_things_and_shows_the_same_state_everywhere(): void
    {
        Http::fake([self::PORTAL => Http::response($this->answer('waiting')), self::PORTAL.'/status' => Http::sequence()
            ->push($this->answer('waiting'))->push($this->answer('registered'))]);

        $this->register()->assertRedirect(route('admin.settings', ['tab' => 'general']).'#registration')->assertSessionHasNoErrors();
        Http::assertSent(function (Request $request): bool {
            $this->assertSame(['secret', 'domain', 'email', 'version'], array_keys($request->data()));
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $request['secret']);

            return $request['domain'] === 'status.example.com' && $request['version'] === config('pharos.version');
        });

        $this->get('/admin/settings')->assertSee('We sent a link to alex@example.com.')->assertSee('Send again')->assertDontSee('registration_domain');
        $this->travel(20)->seconds();
        // The link was opened in the meantime: the Overview ticks it off.
        $this->get('/admin/overview')->assertSee('status.example.com is registered. Security updates go to alex@example.com.')->assertDontSee('1 optional');
        $this->get('/admin/settings')->assertSee('Registered on 17 December 2026.')->assertSee('Remove registration');
        Http::assertSentCount(3);
    }

    public function test_the_secret_stays_out_of_the_audit_log_and_is_reused_for_a_change(): void
    {
        Http::fake([self::PORTAL => Http::sequence()->push($this->answer('waiting'))->push($this->answer('waiting', ['email' => 'eva@example.com']))]);
        $this->register();
        $secret = Setting::get('registration.secret');
        $this->register(['registration_email' => 'eva@example.com']);

        $this->assertSame($secret, Setting::get('registration.secret'));
        $this->assertSame('eva@example.com', app(Registration::class)->state()['email']);
        $this->assertStringNotContainsString($secret, AuditEntry::all()->toJson());
    }

    public function test_the_installer_offers_it_and_stays_on_its_last_step(): void
    {
        Http::fake([self::PORTAL => Http::response($this->answer('waiting'))]);
        $this->actingAs($this->admin)->withSession(['pharos.installed' => true])->get('/admin/install/done')->assertOk()
            ->assertSee('Register this install')->assertSee('Skip and open Pharos');

        $this->followingRedirects()->register(['installing' => '1', 'registration_domain' => 'localhost'])
            ->assertSee('Use the address your visitors open, such as status.example.com.')->assertSee('Skip and open Pharos');
        Http::assertNothingSent();

        $this->followingRedirects()->register(['installing' => '1'])->assertOk()
            ->assertSee('Check your inbox')->assertSee('<b>alex@example.com</b>', false)->assertDontSee('Skip and open Pharos');
        // Whoever saw it here is not asked once more by the note for older installs.
        $this->assertTrue($this->admin->fresh()->hasDismissed(Registration::NOTE));
    }

    public function test_the_address_is_left_empty_when_nobody_outside_can_open_it(): void
    {
        config(['app.url' => 'http://localhost:8080']);
        URL::forceRootUrl('http://localhost:8080');
        URL::forceScheme('http');
        $this->assertSame('', Registration::suggestedDomain('192.168.1.20'));
        $this->assertSame('', Registration::suggestedDomain('pharos'));
        $this->assertSame('up.example.com', Registration::suggestedDomain('up.example.com'));

        $this->actingAs($this->admin)->withSession(['pharos.installed' => true])->get('/admin/install/done')
            ->assertSee('Pharos runs on localhost, so we cannot fill this in for you.');
    }

    public function test_a_failure_says_so_and_changes_nothing(): void
    {
        foreach ([[422, 'refused'], [429, 'Too many tries'], [500, 'could not be sent']] as [$status, $words]) {
            Http::swap(new Factory);
            Http::fake([self::PORTAL => Http::response(['message' => 'x'], $status)]);
            $this->followingRedirects()->register()->assertOk()->assertSee($words);
        }
        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('no route'));
        $this->followingRedirects()->register()->assertOk()->assertSee('could not be sent');
        $this->assertSame('none', app(Registration::class)->state()['status']);

        // The answer may have been lost on its way back: the next try is the same registration.
        $secret = Setting::get('registration.secret');
        Http::swap(new Factory);
        Http::fake([self::PORTAL => Http::response($this->answer('waiting'))]);
        $this->register();
        Http::assertSent(fn ($request) => $request['secret'] === $secret && strlen($secret) === 64);
    }

    public function test_removing_waits_for_the_other_side(): void
    {
        // Settings asks the portal for the state when it opens after the failed removal.
        Http::fake([
            self::PORTAL => Http::response($this->answer('registered')),
            self::PORTAL.'/status' => Http::response($this->answer('registered')),
            self::PORTAL.'/remove' => Http::sequence()->push('', 503)->push('', 204),
        ]);
        $this->register();

        $this->followingRedirects()->delete('/admin/registration')->assertSee('could not be removed');
        $this->assertSame('registered', app(Registration::class)->state()['status']);
        $this->followingRedirects()->delete('/admin/registration')->assertSee('Registration removed.');
        $this->assertSame('none', app(Registration::class)->state()['status']);
        $this->assertNull(Setting::get('registration.secret'));
    }

    public function test_an_unsubscribe_from_a_mail_shows_here_within_a_day_and_an_outage_does_not(): void
    {
        Http::fake([self::PORTAL => Http::response($this->answer('registered')), self::PORTAL.'/status' => Http::sequence()->push('', 502)->push('<h1>Not Found</h1>', 404)->push(['message' => 'Not registered.'], 404)]);
        $this->register();
        $this->get('/admin/overview');
        $this->assertSame('registered', app(Registration::class)->state()['status']);
        // Not asked on every page: once a day, or an hour after it failed, because a page waits for it.
        $this->travel(59)->minutes();
        $this->get('/admin/overview');
        Http::assertSentCount(2);
        $this->travel(2)->minutes();
        $this->get('/admin/overview'); // a 404 that is not the answer, as during an update over there
        $this->assertSame('registered', app(Registration::class)->state()['status']);
        $this->travel(61)->minutes();
        $this->get('/admin/overview');
        $this->assertSame('none', app(Registration::class)->state()['status']);
    }

    public function test_a_change_is_followed_at_once_even_after_a_failed_question(): void
    {
        Http::fake([
            self::PORTAL => Http::sequence()->push($this->answer('registered'))->push($this->answer('waiting', ['email' => 'eva@example.com'])),
            self::PORTAL.'/status' => Http::sequence()->push('', 502)->push($this->answer('registered', ['email' => 'eva@example.com'])),
        ]);
        $this->register();
        $this->get('/admin/overview'); // no answer: not asked again for an hour

        $this->register(['email' => 'eva@example.com']);
        $this->get('/admin/overview');
        $this->assertSame('registered', app(Registration::class)->state()['status']);
    }

    public function test_send_again_mails_the_same_address(): void
    {
        Http::fake([self::PORTAL => Http::response($this->answer('waiting')), self::PORTAL.'/status' => Http::response($this->answer('waiting'))]);
        $this->actingAs($this->admin)->post('/admin/registration/resend')->assertNotFound();
        $this->register();
        $this->from('/admin/overview')->post('/admin/registration/resend')->assertRedirect('/admin/overview');
        $this->get('/admin/overview')->assertSee('We sent the link to alex@example.com again.')->assertSee('Confirm your email');
    }

    public function test_an_older_install_gets_one_note_that_stays_away_once_closed(): void
    {
        Component::create(['name' => 'Website']);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.com', 'mail.from.address' => 'status@example.com']);
        $this->actingAs($this->admin);

        $this->get('/admin/overview')->assertDontSee('Get this page ready')->assertSee('Hear about security updates by email.');
        $this->post(route('admin.notes.dismiss', Registration::NOTE));
        $this->get('/admin/overview')->assertDontSee('Hear about security updates by email.');
    }

    public function test_only_the_installation_administrator_sees_it_and_an_empty_address_switches_it_off(): void
    {
        Http::fake();
        $editor = User::create(['name' => 'Eva', 'email' => 'eva@example.com', 'password' => Hash::make('secret-secret'), 'role' => UserRole::User]);
        $editor->statusPages()->attach(StatusPage::default()->id, ['role' => 'editor']);
        $this->actingAs($editor)->get('/admin/overview')->assertOk()->assertDontSee('Register this install')->assertDontSee('1 optional');
        $this->actingAs($editor)->post('/admin/registration', ['registration_domain' => 'a.example.com', 'registration_email' => 'a@example.com'])->assertForbidden();

        config(['pharos.register_url' => '']);
        $this->actingAs($this->admin)->get('/admin/overview')->assertDontSee('Register this install');
        $this->get('/admin/settings')->assertDontSee('id="registration"', false);
        $this->register()->assertNotFound();
        $this->assertPortalNotCalled();
    }
}
