<?php

namespace Tests\Feature;

use App\Console\Commands\RunChecks;
use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\CheckRunner;
use App\Services\License;
use App\Services\Localization;
use App\Services\OutsideWatch;
use App\Services\SafeHttp;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/** The scheduler checks in at an outside address after every run, so somebody else notices when it stops. */
class OutsideWatchTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://203.0.113.30/ping/s3cret-address';

    private const SCREEN = '/admin/outside-watch';

    private const SAVE = '/admin/outside-watch';

    private const NOW = '/admin/outside-watch/check-in';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        @unlink(storage_path(RunChecks::SCHEDULER_MARKER));
        parent::tearDown();
    }

    private function admin(string $locale = 'en'): User
    {
        return User::factory()->create(['role' => UserRole::Admin, 'locale' => $locale]);
    }

    private function watch(): OutsideWatch
    {
        return app(OutsideWatch::class);
    }

    // ---------- the address ----------

    public function test_an_admin_saves_the_address_and_it_is_stored_encrypted(): void
    {
        Http::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->get(self::SCREEN)->assertOk()->assertSee('Outside watch')->assertDontSee('Check in now');
        $this->from(self::SCREEN)->put(self::SAVE, ['address' => self::URL])->assertRedirect(self::SCREEN)->assertSessionHasNoErrors();

        $this->assertSame(self::URL, $this->watch()->address());
        $this->assertStringNotContainsString('s3cret-address', (string) Setting::query()->pluck('value')->implode(' '));
        $this->get(self::SCREEN)->assertOk()->assertSee('value="'.self::URL.'"', false)->assertSee('Check in now')->assertSee('Waiting for the next run');
        Http::assertNotSent(fn (Request $r) => $r->url() === self::URL); // saving is no check in: that would say the scheduler runs
    }

    public function test_the_audit_log_says_that_it_changed_and_never_what_it_is(): void
    {
        $this->actingAs($this->admin());
        $this->put(self::SAVE, ['address' => self::URL])->assertSessionHasNoErrors();
        $this->put(self::SAVE, ['address' => self::URL.'-2'])->assertSessionHasNoErrors();

        $entries = AuditEntry::query()->where('subject_label', OutsideWatch::KEY)->get();
        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertSame(['value'], array_keys($entry->changes));
            $this->assertEqualsCanonicalizing(['from', 'to'], array_keys($entry->changes['value']));
            $this->assertSame(['****', '****'], array_values($entry->changes['value']));
        }

        // The same address again changes nothing, though its encrypted form would differ.
        $this->put(self::SAVE, ['address' => self::URL.'-2'])->assertSessionHasNoErrors();
        $this->assertSame(2, AuditEntry::query()->where('subject_label', OutsideWatch::KEY)->count());
    }

    public function test_an_address_that_is_not_public_https_is_refused_and_not_kept_anywhere(): void
    {
        // Vouched for as an identity provider: that opens nothing here.
        Setting::put('sso.internal_hosts', '192.168.1.20');
        $this->actingAs($this->admin());

        foreach ([
            'http://203.0.113.30/ping/typed-secret',
            'https://192.168.1.20/ping/typed-secret',
            'https://10.0.0.8/ping/typed-secret',
            'https://127.0.0.1/ping/typed-secret',
            'https://[::1]/ping/typed-secret',
            'https://169.254.169.254/ping/typed-secret',
            'https://100.64.0.9/ping/typed-secret',
            'https://user:typed-secret@203.0.113.30/ping',
            'ftp://203.0.113.30/typed-secret',
            'typed-secret',
            'https://203.0.113.30/typed-secret/'.str_repeat('a', 2048),
            'https://203.0.113.30:99999/typed-secret',
            'https://'.str_repeat('a.', 150).'com/typed-secret', // longer than a name can be: PHP warns, which Laravel throws
        ] as $address) {
            $this->from(self::SCREEN)->put(self::SAVE, ['address' => $address])->assertRedirect(self::SCREEN)->assertSessionHasErrors('address');
            $this->assertStringNotContainsString('typed-secret', serialize(session()->all()), $address);
        }
        $this->put(self::SAVE, ['address' => ['a']])->assertSessionHasErrors('address');

        $this->assertNull($this->watch()->address());
    }

    public function test_an_empty_address_turns_it_off(): void
    {
        Http::fake([self::URL => Http::response('OK')]);
        $this->watch()->save(self::URL);
        $this->artisan('pharos:check')->assertSuccessful();
        Http::assertSentCount(1);

        $this->actingAs($this->admin())->put(self::SAVE, ['address' => ''])->assertSessionHasNoErrors();

        $this->assertNull($this->watch()->address());
        $this->artisan('pharos:check')->assertSuccessful();
        Http::assertSentCount(1);
        $this->get(self::SCREEN)->assertOk()->assertDontSee('Last check in')->assertDontSee('Check in now');
    }

    public function test_only_an_installation_administrator_gets_near_it(): void
    {
        Http::fake();
        $this->watch()->save(self::URL);

        $this->put(self::SAVE, ['address' => ''])->assertRedirect('/admin/login');
        $this->actingAs(User::factory()->create(['role' => UserRole::User]));
        $this->get(self::SCREEN)->assertForbidden();
        $this->put(self::SAVE, ['address' => ''])->assertForbidden();
        $this->post(self::NOW)->assertForbidden();

        $this->assertSame(self::URL, $this->watch()->address());
        Http::assertNothingSent();
    }

    // ---------- after a run ----------

    public function test_one_run_is_one_bare_get_however_many_pages_there_are(): void
    {
        StatusPage::create(['name' => 'Second', 'slug' => 'second', 'is_published' => true]);
        Http::fake([self::URL => Http::response('OK')]);
        $this->watch()->save(self::URL);

        $this->artisan('pharos:check')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            $sent = json_encode($r->headers()).$r->body();

            return $r->method() === 'GET' && $r->url() === self::URL && $r->body() === ''
                && $r->header('User-Agent') === ['Pharos']
                && ! str_contains($sent, (string) config('pharos.version'))
                && ! str_contains($sent, 'localhost');
        });
        $this->assertSame('ok', $this->watch()->status()['state']);
    }

    public function test_it_checks_in_when_the_run_is_stamped_and_its_lock_is_free(): void
    {
        $seen = null;
        Http::fake([self::URL => function () use (&$seen) {
            $lock = Cache::lock('pharos:checks', 5);
            $seen = [is_file(storage_path(RunChecks::SCHEDULER_MARKER)), Setting::get('checks.last_run_at') !== null, $lock->get()];
            $lock->release();

            return Http::response('OK');
        }]);
        $this->watch()->save(self::URL);

        $this->artisan('pharos:check')->assertSuccessful();

        $this->assertSame([true, true, true], $seen);
    }

    public function test_a_receiver_that_fails_never_breaks_a_run(): void
    {
        $log = Log::spy();
        $this->watch()->save(self::URL);
        $answers = [
            '500' => fn () => Http::response('no', 500),
            '301' => fn () => Http::response('', 301, ['Location' => 'https://203.0.113.31/elsewhere']),
            'no answer' => fn () => throw new ConnectionException('cURL error 28 for '.self::URL),
            'anything' => fn () => throw new RuntimeException('odd '.self::URL),
        ];
        $current = null;
        $asked = [];
        Http::fake(function (Request $r, array $options) use (&$current, &$asked, $answers) {
            $asked[] = $r->url();
            $this->assertLessThanOrEqual(OutsideWatch::TIMEOUT_SECONDS, $options['timeout']);
            $this->assertArrayHasKey('sink', $options, 'the answer has a size limit');

            return $answers[$current]();
        });

        foreach (array_keys($answers) as $current) {
            Setting::put('checks.last_run_at', null);
            $this->watch()->save(null);
            $this->watch()->save(self::URL); // forgets the last outcome
            $this->artisan('pharos:check')->doesntExpectOutputToContain('s3cret-address')->assertSuccessful();

            $this->assertNotNull(Setting::get('checks.last_run_at'), $current);
            $this->assertNull(Setting::get('checks.last_error'), $current);
            $this->assertSame('failed', $this->watch()->status()['state'], $current);
            $this->assertSame(is_numeric($current) ? null : 'no_answer', $this->watch()->status()['reason'], $current);
        }
        $this->assertSame(array_fill(0, 4, self::URL), $asked, 'one try per run, and the redirect was not followed');

        $log->shouldNotHaveReceived('error');
        $log->shouldNotHaveReceived('warning');
        $this->actingAs($this->admin())->get(self::SCREEN)->assertOk()->assertSee('Check in failed');
    }

    public function test_a_run_that_fails_or_is_skipped_stays_silent(): void
    {
        Http::fake();
        $this->watch()->save(self::URL);

        $lock = Cache::lock('pharos:checks', 60);
        $lock->get();
        $this->artisan('pharos:check')->assertSuccessful();
        $lock->release();
        Http::assertNothingSent();

        $this->mock(CheckRunner::class)->shouldReceive('runDue')->andThrow(new RuntimeException('disk full'));
        try {
            $this->artisan('pharos:check')->run();
            $this->fail('the run should have failed');
        } catch (RuntimeException) {
        }
        Http::assertNothingSent();
    }

    public function test_the_address_is_vetted_again_at_every_check_in(): void
    {
        Http::fake();
        Setting::put('sso.internal_hosts', '192.168.1.20'); // opens nothing here either
        $this->watch()->save('https://192.168.1.20/ping'); // public when it was saved, moved since

        $this->artisan('pharos:check')->assertSuccessful();

        Http::assertNothingSent();
        $this->actingAs($this->admin())->get(self::SCREEN)->assertOk()
            ->assertSee('Check in failed')->assertSee('The address does not resolve or is not on the public internet.');
    }

    public function test_an_address_that_cannot_be_read_says_so_and_can_be_set_again(): void
    {
        Http::fake([self::URL => Http::response('OK')]);
        Setting::put(OutsideWatch::KEY, (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString(self::URL)); // another APP_KEY

        $this->artisan('pharos:check')->assertSuccessful();
        Http::assertNothingSent();
        $this->actingAs($this->admin())->get(self::SCREEN)->assertOk()->assertSee('The saved address cannot be read. Set it again.');

        // Emptying it works too: the unreadable value does not stay behind.
        $this->put(self::SAVE, ['address' => ''])->assertSessionHasNoErrors();
        $this->assertSame('off', $this->watch()->status()['state']);
        $this->put(self::SAVE, ['address' => self::URL])->assertSessionHasNoErrors();
        $this->assertSame(self::URL, $this->watch()->address());
    }

    // ---------- what the screen says ----------

    public function test_the_card_shows_the_last_check_in_with_its_time(): void
    {
        $this->travelTo('2026-12-21 20:14:07');
        Http::fake([self::URL => Http::response('OK')]);
        $this->watch()->save(self::URL);
        $this->artisan('pharos:check')->assertSuccessful();
        $this->actingAs($this->admin());

        $this->get(self::SCREEN)->assertOk()->assertSee('Checking in')->assertSee('Last check in 20:14:07')->assertSee('answered 200');

        // The scheduler stopped: the last good check in is no longer good news.
        $this->travel(6)->minutes();
        $this->get(self::SCREEN)->assertOk()->assertSee('No recent run')->assertDontSee('Checking in')
            ->assertSee('The scheduler has not finished a run in the last 5 minutes.')->assertDontSee('Next one after the next run');

        // One by hand reaches the receiver, but does not make the scheduler run.
        $this->post(self::NOW)->assertSessionHas('status', 'Checked in.');
        $this->get(self::SCREEN)->assertOk()->assertSee('Last check in 20:20:07')->assertSee('No recent run')->assertDontSee('Checking in');

        // On another day the time alone would mislead.
        $this->travel(2)->days();
        $this->get(self::SCREEN)->assertOk()->assertSee('Last check in 21 Dec 20:20:07');
    }

    /** @return array{0: string, 1: string} the card marked as theirs, and its html */
    private function currentCard(): array
    {
        $html = (string) $this->get(self::SCREEN)->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/data-card="(\w+)"\s+aria-current="true"/', $html, $found));

        return [$found[1][0], explode('data-card="', explode('data-card="'.$found[1][0].'"', $html)[1])[0]];
    }

    private function licence(string ...$features): void
    {
        $license = $this->partialMock(License::class);
        $license->shouldReceive('payload')->andReturn(['features' => $features]);
        $license->shouldReceive('statusPageLimit')->andReturn(5);
    }

    public function test_without_an_address_it_says_so_and_offers_ours_with_its_price(): void
    {
        $this->actingAs($this->admin());

        $this->get(self::SCREEN)->assertOk()->assertSee('Not watched')->assertSee('Nobody watches this server.')
            ->assertSee('€4 a month · €39 a year')
            ->assertSee('href="https://pharosstatus.app/outside-watch"', false)
            ->assertSee('href="https://pharosstatus.app/account/watch"', false)->assertSee('Already ordered?')
            ->assertDontSee('Turn off');
        $this->assertSame('free', $this->currentCard()[0]);
    }

    private function askedForThePage(): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/page'))->count();
    }

    /** The watch measured it; Pharos only draws it, and asking for it is no check in. */
    public function test_the_screen_shows_how_fast_the_page_answered_our_watch(): void
    {
        config(['pharos.watch_url' => 'https://203.0.113.30/account/watch']);
        $address = 'https://203.0.113.30/in/'.str_repeat('Ab1', 10);
        $at = intdiv(now()->getTimestamp(), 300) * 300;
        Http::fake([$address.'/page' => Http::response(['page' => 'status.example.net', 'location' => '<b>Lauterbourg</b>', 'points' => [[$at - 600, 210.5, 180, 260, 5], [$at - 300, 190, 150, 900, 5], ['x'], [1, 2, 3, 4, '5']]])]);
        $this->watch()->save($address);

        $page = $this->actingAs($this->admin())->get(self::SCREEN)->assertOk()->assertSee('Response time')
            ->assertSee('status.example.net · opened every minute from <b>Lauterbourg</b>')->assertSee('900 ms')->assertSee('200 ms');
        $page->assertDontSee('/components/')->assertSee('pharos-chart.js');
        $this->get(self::SCREEN)->assertSee('Response time');
        $this->assertSame(1, $this->askedForThePage());
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === $address.'/page');
    }

    public function test_without_an_answer_from_our_watch_the_screen_is_as_it_was(): void
    {
        config(['pharos.watch_url' => 'https://203.0.113.30/account/watch']);
        $address = 'https://203.0.113.30/in/'.str_repeat('Ab1', 10);
        $this->actingAs($this->admin());
        foreach ([Http::response('Unknown address', 404), Http::response('<html>'), Http::response(['page' => 1]), Http::failedConnection()] as $answer) {
            Http::swap(new Factory);
            Http::fake(['*' => $answer]);
            $this->watch()->save('');
            $this->watch()->save($address);
            $this->get(self::SCREEN)->assertOk()->assertDontSee('Response time');
            $this->get(self::SCREEN)->assertOk();
            $this->assertSame(1, $this->askedForThePage());
        }

        // Another service has no such page: it is never asked.
        Http::swap(new Factory);
        Http::fake();
        $this->watch()->save(self::URL);
        $this->watch()->save('https://203.0.113.31/in/'.str_repeat('Ab1', 10));
        $this->get(self::SCREEN)->assertOk()->assertDontSee('Response time');
        $this->assertSame(0, $this->askedForThePage());
    }

    public function test_the_card_that_is_theirs_follows_the_address(): void
    {
        Http::fake(['*' => Http::response('OK')]);
        $this->actingAs($this->admin());

        $this->watch()->save('https://watch.pharosstatus.app/in/secret');
        [$card, $html] = $this->currentCard();
        $this->assertSame('watch', $card);
        $this->assertStringContainsString('Waiting for the next run', $html);
        $this->get(self::SCREEN)->assertSee('Open your watch')->assertSee('Turn off')->assertDontSee('Order Outside watch')->assertDontSee('Already ordered?');

        // Another heartbeat service: nothing of ours to open, and ours can still be ordered.
        foreach (['https://hc.example.com/ping/secret', 'https://notpharosstatus.app/in/secret'] as $other) {
            $this->watch()->save($other);
            $this->assertSame('free', $this->currentCard()[0], $other);
            $this->get(self::SCREEN)->assertSee('Another service')->assertSee('Order Outside watch')->assertSee('Already ordered?')->assertDontSee('Open your watch');
        }
    }

    public function test_a_supported_licence_has_it_included(): void
    {
        $this->licence(License::FEATURE_BRAND_PACK, License::FEATURE_MULTI_PAGES);
        $this->actingAs($this->admin());

        [$card, $html] = $this->currentCard();
        $this->assertSame('supported', $card);
        $this->assertStringContainsString('Get your address', $html);
        $this->get(self::SCREEN)->assertSee('Outside watch comes with your licence.')->assertSee('Included in your plan')
            ->assertDontSee('Order Outside watch')->assertDontSee('Nobody watches this server.');
    }

    public function test_a_supported_licence_can_always_get_its_address_until_it_is_set(): void
    {
        $this->licence(License::FEATURE_BRAND_PACK, License::FEATURE_MULTI_PAGES);
        $this->actingAs($this->admin());
        $link = 'href="https://pharosstatus.app/account/watch"';
        $count = fn () => substr_count((string) $this->get(self::SCREEN)->assertOk()->getContent(), $link);

        $this->assertSame(1, $count());
        config(['pharos.watch_order_url' => '']);
        $this->assertSame(1, $count(), 'without the offer');
        config(['pharos.watch_order_url' => 'https://pharosstatus.app/outside-watch']);

        $this->watch()->save('https://hc.example.com/ping/secret');
        $this->assertSame(1, $count(), 'on another service');
        $this->get(self::SCREEN)->assertSee('Get your address')->assertDontSee('Already ordered?');

        $this->watch()->save(null);
        config(['pharos.watch_url' => '']);
        $this->get(self::SCREEN)->assertOk()->assertDontSee('href=""', false)->assertDontSee('>Get your address<', false);
    }

    public function test_the_offer_can_be_taken_out_and_the_address_stays(): void
    {
        config(['pharos.watch_order_url' => '']);
        $this->actingAs($this->admin());

        $this->get(self::SCREEN)->assertOk()->assertDontSee('a month')->assertDontSee('Order')->assertDontSee('Already ordered?')->assertSee('Check in address');
        $this->get(route('admin.branding'))->assertOk()->assertDontSee('See Outside watch');
    }

    public function test_our_own_watch_that_no_longer_knows_the_address_says_what_to_do(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $this->mock(SafeHttp::class)->shouldReceive('toPublic')->andReturnUsing(fn () => Http::withHeaders([]));
        $this->watch()->save('https://watch.pharosstatus.app/in/secret');
        $this->watch()->checkIn();

        $this->actingAs($this->admin())->get(self::SCREEN)->assertOk()->assertSee('answered 404')->assertSee('Copy the address again from your watch.');
    }

    public function test_branding_and_the_scheduler_screen_lead_to_it(): void
    {
        $to = 'href="'.route('admin.outside-watch').'"';
        $row = 'data-item="outside_watch"';
        $this->actingAs($this->admin());

        $this->get(route('admin.branding'))->assertOk()->assertSee($row, false)->assertSee('€4 a month')->assertSee('Outside watch included');
        $this->get(route('admin.system-monitoring'))->assertOk()->assertSee('class="ow-row" '.$to, false)->assertDontSee('Check in address');

        // Someone who runs one page cannot open the screen, so Branding does not send them there.
        $member = User::factory()->create(['role' => UserRole::User]);
        $member->statusPages()->attach(StatusPage::default()->id, ['role' => 'admin']);
        $this->actingAs($member)->get(route('page.admin.branding', StatusPage::default()->id))->assertOk()->assertDontSee($row, false)->assertDontSee($to, false);
    }

    public function test_the_menu_shows_a_dot_when_the_check_ins_go_wrong(): void
    {
        $this->travelTo('2026-12-21 20:14:07');
        Http::fake([self::URL => Http::sequence()->push('OK')->push('', 500)]);
        $this->assertNull($this->watch()->dot());
        $this->watch()->save(self::URL);
        $this->assertNull($this->watch()->dot());
        $this->artisan('pharos:check')->assertSuccessful();
        $this->assertNull($this->watch()->dot());

        $this->travel(6)->minutes();
        $this->assertSame(['level' => 'recommended', 'label' => 'No recent run'], $this->watch()->dot());
        $this->artisan('pharos:check')->assertSuccessful();
        $this->assertSame(['level' => 'required', 'label' => 'Check in failed'], $this->watch()->dot());
        $this->actingAs($this->admin())->get('/admin/users')->assertOk()->assertSee('data-level="required" role="img" aria-label="Check in failed"', false);
    }

    public function test_check_in_now_sends_one_and_tells_how_it_went(): void
    {
        Http::fake([self::URL => Http::sequence()->push('OK')->push('', 404)]);
        $this->actingAs($this->admin());

        $this->from(self::SCREEN)->post(self::NOW)->assertRedirect(self::SCREEN)->assertSessionHasErrors('address');
        Http::assertNothingSent();

        $this->watch()->save(self::URL);
        $audited = AuditEntry::count();
        $this->from(self::SCREEN)->post(self::NOW)->assertRedirect(self::SCREEN)->assertSessionHas('status', 'Checked in.');
        $this->from(self::SCREEN)->post(self::NOW)->assertRedirect(self::SCREEN)->assertSessionMissing('status')
            ->assertSessionHasErrors(['check_in' => 'Check in failed. The reason is under Outside watch.']);

        Http::assertSentCount(2);
        $this->assertSame(404, $this->watch()->status()['code']);
        $this->assertSame($audited, AuditEntry::count(), 'a check in changes no setting');
    }

    public function test_check_in_now_cannot_be_hammered(): void
    {
        Http::fake([self::URL => Http::response('OK')]);
        $this->watch()->save(self::URL);
        $this->actingAs($this->admin());

        foreach (range(1, 6) as $ignored) {
            $this->post(self::NOW)->assertRedirect();
        }
        $this->post(self::NOW)->assertTooManyRequests();
    }

    public function test_every_language_has_the_card(): void
    {
        $this->watch()->save(self::URL);
        $texts = ['Check in address', 'Checking in', 'Check in failed', 'No recent run', 'Waiting for the next run', 'Check in now',
            'Nobody watches this server.', 'The scheduler opens this address after every run. No names, checks or data go with it.', 'Turn off Outside watch?'];

        foreach (array_diff(array_keys(Localization::LANGUAGES), ['en']) as $locale) {
            foreach ($texts as $text) {
                $this->assertNotSame($text, __($text, locale: $locale), $locale);
            }
        }
        $this->actingAs($this->admin('nl'))->get(self::SCREEN)->assertOk()->assertSee('Wacht op de volgende run')->assertDontSee('Check in now');
    }
}
