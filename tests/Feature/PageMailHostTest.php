<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\TestMail;
use App\Models\StatusPage;
use App\Models\StatusPageSetting;
use App\Models\User;
use App\Services\MailConfig;
use App\Services\PageContext;
use App\Services\SafeHttp;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Page SMTP set by a page administrator must not turn Send test into a blind
 * probe of the server's own networks. Installation administrators may still
 * point a page at an internal relay.
 */
class PageMailHostTest extends TestCase
{
    use RefreshDatabase;

    protected StatusPage $page;

    protected User $pageAdmin;

    protected User $globalAdmin;

    /** @var array<string, list<string>> what the fake DNS answers */
    protected array $dns = [
        'smtp.public.test' => ['203.0.113.25'],
        'smtp.internal.test' => ['10.1.2.3'],
        'smtp.mixed.test' => ['203.0.113.25', '192.168.1.5'],
        'smtp.cgnat.test' => ['100.64.8.9'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->page = StatusPage::create(['name' => 'Beta page', 'slug' => 'beta']);
        $this->globalAdmin = User::factory()->create(['role' => UserRole::Admin]);
        $this->pageAdmin = User::factory()->create(['role' => UserRole::User, 'email' => 'pageadmin@example.test']);
        $this->pageAdmin->statusPages()->attach($this->page->id, ['role' => 'admin']);

        $test = $this;
        $this->app->instance(SafeHttp::class, new class($test) extends SafeHttp
        {
            public function __construct(private PageMailHostTest $test)
            {
                parent::__construct();
            }

            public function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->test->answers()[$host] ?? []);
            }
        });
    }

    /** @return array<string, list<string>> */
    public function answers(): array
    {
        return $this->dns;
    }

    /** @param array<string, mixed> $overrides */
    protected function form(array $overrides = []): array
    {
        return array_merge([
            'mode' => 'custom',
            'host' => 'smtp.public.test',
            'port' => 587,
            'encryption' => 'tls',
            'username' => '',
            'password' => '',
            'from_address' => 'status@beta.example.test',
            'from_name' => '',
            'reply_to' => '',
        ], $overrides);
    }

    protected function save(User $user, array $overrides = [])
    {
        return $this->actingAs($user)->put('/admin/pages/'.$this->page->id.'/mail', $this->form($overrides));
    }

    protected function storedHost(): string
    {
        return app(PageContext::class)->run($this->page->id, fn () => app(MailConfig::class)->storedPage()['host']);
    }

    public static function internalHosts(): array
    {
        return [
            'loopback' => ['127.0.0.1'],
            'private 10.x' => ['10.0.0.5'],
            'private 192.168.x' => ['192.168.10.162'],
            'link local' => ['169.254.169.254'],
            'CGNAT' => ['100.64.1.1'],
            'IPv6 loopback' => ['::1'],
            'IPv6 loopback in brackets' => ['[::1]'],
            'IPv6 unique local' => ['fd00::25'],
            'IPv4 mapped IPv6' => ['::ffff:10.0.0.1'],
            'name on a private network' => ['smtp.internal.test'],
            'name with one private answer' => ['smtp.mixed.test'],
            'name on CGNAT' => ['smtp.cgnat.test'],
        ];
    }

    #[DataProvider('internalHosts')]
    public function test_a_page_admin_cannot_point_page_smtp_at_an_internal_host(string $host): void
    {
        $this->save($this->pageAdmin, ['host' => $host])
            ->assertSessionHasErrors(['host' => 'The SMTP host must be a public mail server. '.trim($host, '[]').' is on a private or local network, and only an installation administrator can use such a server here.'])
            ->assertSessionDoesntHaveErrors('port');

        $this->assertSame('', $this->storedHost());
    }

    public function test_a_page_admin_cannot_use_a_name_that_resolves_to_this_machine(): void
    {
        // The real resolver: localhost is 127.0.0.1 on every system.
        $this->app->forgetInstance(SafeHttp::class);
        $this->app->offsetUnset(SafeHttp::class);

        $this->save($this->pageAdmin, ['host' => 'localhost'])->assertSessionHasErrors('host');
        $this->assertSame('', $this->storedHost());
    }

    public function test_a_page_admin_cannot_use_a_name_that_does_not_resolve(): void
    {
        $this->save($this->pageAdmin, ['host' => 'smtp.nowhere.test'])
            ->assertSessionHasErrors(['host' => 'The SMTP host smtp.nowhere.test could not be resolved. Check the name.']);
        $this->assertSame('', $this->storedHost());
    }

    public function test_a_page_admin_can_use_a_public_host(): void
    {
        $this->save($this->pageAdmin)->assertSessionHasNoErrors()->assertRedirect('/admin/pages/'.$this->page->id.'/mail');
        $this->assertSame('smtp.public.test', $this->storedHost());

        $this->save($this->pageAdmin, ['host' => '203.0.113.40'])->assertSessionHasNoErrors();
        $this->assertSame('203.0.113.40', $this->storedHost());
    }

    public function test_a_page_admin_switching_to_central_mail_is_not_checked(): void
    {
        $this->save($this->pageAdmin, ['mode' => 'central', 'host' => '', 'port' => ''])->assertSessionHasNoErrors();
    }

    public function test_a_global_admin_may_use_an_internal_relay(): void
    {
        $this->save($this->globalAdmin, ['host' => '127.0.0.1'])->assertSessionHasNoErrors();
        $this->assertSame('127.0.0.1', $this->storedHost());

        $this->save($this->globalAdmin, ['host' => 'smtp.internal.test'])->assertSessionHasNoErrors();
        $this->assertSame('smtp.internal.test', $this->storedHost());
    }

    public function test_send_test_checks_the_host_again_when_a_page_admin_set_it(): void
    {
        Mail::fake();
        $this->save($this->pageAdmin)->assertSessionHasNoErrors();

        // The name moved to a private address after it was saved.
        $this->dns['smtp.public.test'] = ['10.9.9.9'];

        $this->actingAs($this->pageAdmin)->post('/admin/pages/'.$this->page->id.'/mail-test')
            ->assertRedirect('/admin/pages/'.$this->page->id.'/mail')
            ->assertSessionHasErrors(['mail' => 'The SMTP host must be a public mail server. smtp.public.test is on a private or local network, and only an installation administrator can use such a server here.']);
        Mail::assertNothingSent();
    }

    public function test_send_test_by_a_page_admin_works_on_a_relay_a_global_admin_set(): void
    {
        Mail::fake();
        $this->save($this->globalAdmin, ['host' => 'smtp.internal.test'])->assertSessionHasNoErrors();

        $this->actingAs($this->pageAdmin)->post('/admin/pages/'.$this->page->id.'/mail-test')
            ->assertSessionHas('status', 'Test email sent to pageadmin@example.test.');
        Mail::assertSent(TestMail::class);
    }

    public function test_a_page_admin_saving_again_takes_the_trust_away(): void
    {
        Mail::fake();
        $this->save($this->globalAdmin, ['host' => 'smtp.internal.test'])->assertSessionHasNoErrors();
        $this->save($this->pageAdmin, ['host' => 'smtp.internal.test'])->assertSessionHasErrors('host');
        $this->save($this->pageAdmin)->assertSessionHasNoErrors();
        $this->dns['smtp.public.test'] = ['127.0.0.1'];

        $this->actingAs($this->pageAdmin)->post('/admin/pages/'.$this->page->id.'/mail-test')->assertSessionHasErrors('mail');
        Mail::assertNothingSent();
    }

    /** An installation administrator reads why it failed, as under Settings › Mail; a page admin does not, so it is no probe. */
    public function test_a_failed_send_test_names_the_reason_to_an_installation_admin_only(): void
    {
        $this->save($this->globalAdmin, ['host' => 'smtp.internal.test'])->assertSessionHasNoErrors();
        // The page's own server goes through a mailer of its own (MailConfig::sendTo).
        Mail::shouldReceive('purge');
        Mail::shouldReceive('mailer')->andThrow(new \RuntimeException('Connection could not be established (Connection refused)'));

        $this->actingAs($this->globalAdmin)->post('/admin/pages/'.$this->page->id.'/mail-test')
            ->assertSessionHasErrors(['mail' => 'Test email failed: Connection could not be established (Connection refused)']);
        $this->actingAs($this->pageAdmin)->post('/admin/pages/'.$this->page->id.'/mail-test')
            ->assertSessionHasErrors(['mail' => 'Test email failed. Check this page’s delivery settings and the server log.']);
    }

    public function test_send_test_is_throttled_per_user(): void
    {
        Mail::fake();
        $this->save($this->pageAdmin)->assertSessionHasNoErrors();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->pageAdmin)->post('/admin/pages/'.$this->page->id.'/mail-test')->assertRedirect();
        }
        $this->actingAs($this->pageAdmin)->post('/admin/pages/'.$this->page->id.'/mail-test')->assertStatus(429);
        Mail::assertSentCount(5);

        // Someone else is not held up by it.
        $this->actingAs($this->globalAdmin)->post('/admin/pages/'.$this->page->id.'/mail-test')->assertRedirect();
    }

    // ---------- every real send, not only save and Send test ----------

    /** Sends the way a subscriber notice does: inside the page, without a user. */
    protected function sendNotice(): void
    {
        app(PageContext::class)->run($this->page->id, fn () => app(MailConfig::class)->sendTo('reader@example.test', new TestMail($this->pageAdmin)));
    }

    public function test_every_send_checks_a_page_admins_host_again(): void
    {
        Mail::fake();
        $this->save($this->pageAdmin)->assertSessionHasNoErrors();
        $this->sendNotice();
        Mail::assertSentCount(1);

        // Rebound to a private address after it was saved and tested.
        $this->dns['smtp.public.test'] = ['192.168.1.25'];

        try {
            $this->sendNotice();
            $this->fail('A send to a rebound host must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('smtp.public.test is on a private or local network', $e->getMessage());
        }
        Mail::assertSentCount(1);
    }

    public function test_a_send_to_a_name_that_no_longer_resolves_is_refused(): void
    {
        Mail::fake();
        $this->save($this->pageAdmin)->assertSessionHasNoErrors();
        $this->dns['smtp.public.test'] = [];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not be resolved');
        $this->sendNotice();
    }

    public function test_one_private_answer_among_public_ones_is_enough_to_refuse(): void
    {
        Mail::fake();
        $this->save($this->pageAdmin)->assertSessionHasNoErrors();
        $this->dns['smtp.public.test'] = ['203.0.113.25', '::ffff:10.0.0.9'];

        $this->expectException(\RuntimeException::class);
        $this->sendNotice();
    }

    public function test_an_installation_admins_internal_relay_is_not_checked_on_send(): void
    {
        Mail::fake();
        $this->save($this->globalAdmin, ['host' => 'smtp.internal.test'])->assertSessionHasNoErrors();

        $this->sendNotice();

        Mail::assertSentCount(1);
    }

    public function test_the_connection_goes_to_the_address_that_was_vetted(): void
    {
        Mail::fake();
        $this->save($this->pageAdmin)->assertSessionHasNoErrors();
        $spy = new class extends MailConfig
        {
            /** @var list<array{string, string}> */
            public array $pins = [];

            public function pinTransport(Mailer $mailer, string $host, string $ip): void
            {
                $this->pins[] = [$host, $ip];
                parent::pinTransport($mailer, $host, $ip);
            }
        };
        $this->app->instance(MailConfig::class, $spy);

        $this->sendNotice();
        $this->assertSame([['smtp.public.test', '203.0.113.25']], $spy->pins);

        // A trusted relay is neither checked nor pinned.
        $this->save($this->globalAdmin, ['host' => 'smtp.internal.test'])->assertSessionHasNoErrors();
        $this->sendNotice();
        $this->assertCount(1, $spy->pins);
    }

    public function test_pinning_connects_to_the_address_and_verifies_tls_against_the_name(): void
    {
        foreach (['ssl' => [465, 'smtps'], 'tls' => [587, 'smtp']] as [$port, $scheme]) {
            config(['mail.mailers.pin_test' => ['transport' => 'smtp', 'scheme' => $scheme, 'host' => 'smtp.public.test', 'port' => $port, 'timeout' => 1]]);
            Mail::purge('pin_test');
            $mailer = Mail::mailer('pin_test');

            app(MailConfig::class)->pinTransport($mailer, 'smtp.public.test', '203.0.113.25');

            $stream = $mailer->getSymfonyTransport()->getStream();
            $this->assertSame('203.0.113.25', $stream->getHost());
            $this->assertSame($port, $stream->getPort());
            $this->assertSame('smtp.public.test', $stream->getStreamOptions()['ssl']['peer_name']);
            $this->assertArrayNotHasKey('verify_peer', $stream->getStreamOptions()['ssl']);
        }

        // An IPv6 address needs brackets in the socket URL.
        app(MailConfig::class)->pinTransport($mailer, 'smtp.public.test', '2001:db8::25');
        $this->assertSame('[2001:db8::25]', $mailer->getSymfonyTransport()->getStream()->getHost());
        Mail::purge('pin_test');
    }

    // ---------- page SMTP saved by 0.7.0, before the trust marker ----------

    protected function legacyPageMail(int $pageId, string $host, ?string $marker = null): void
    {
        foreach (array_filter(['mail.mode' => 'custom', 'mail.host' => $host, 'mail.port' => '587', 'mail.from_address' => 'status@beta.example.test', MailConfig::PAGE_HOST_TRUSTED_KEY => $marker], fn ($v) => $v !== null) as $key => $value) {
            StatusPageSetting::create(['status_page_id' => $pageId, 'key' => $key, 'value' => $value]);
        }
    }

    public function test_the_update_keeps_an_internal_relay_from_before_the_marker_working(): void
    {
        Mail::fake();
        $public = StatusPage::create(['name' => 'Gamma', 'slug' => 'gamma']);
        $refused = StatusPage::create(['name' => 'Delta', 'slug' => 'delta']);
        $this->legacyPageMail($this->page->id, 'smtp.internal.test');
        $this->legacyPageMail($public->id, 'smtp.public.test');
        $this->legacyPageMail($refused->id, 'smtp.internal.test', '0');

        (require database_path('migrations/2026_11_15_150000_keep_older_page_smtp_relays_working.php'))->up();

        $trusted = fn (StatusPage $page) => app(PageContext::class)->run($page->id, fn () => app(MailConfig::class)->pageHostTrusted());
        $this->assertTrue($trusted($this->page));
        $this->assertFalse($trusted($public));
        $this->assertFalse($trusted($refused), 'a page admin saved this after 0.7.1; it stays untrusted');
        $this->assertDatabaseMissing('status_page_settings', ['status_page_id' => $public->id, 'key' => MailConfig::PAGE_HOST_TRUSTED_KEY]);

        $this->sendNotice();
        Mail::assertSentCount(1);
    }
}
