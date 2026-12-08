<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\FallbackCopy;
use App\Services\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * "Get notified" offers a tab for each channel that is on, and nothing that
 * cannot work: no email without a mail transport, nothing in the static copy.
 */
class SubscribeFormChannelsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->user = User::create(['name' => 'Admin', 'email' => 'admin@example.net', 'password' => Hash::make('correct-horse-battery')]);
        Component::create(['name' => 'Website', 'position' => 1, 'enabled' => true]);
    }

    protected function flip(string $channel, string $enabled)
    {
        return $this->actingAs($this->user)->post('/admin/subscribers/enabled', ['channel' => $channel, 'enabled' => $enabled]);
    }

    public function test_with_both_on_the_form_has_a_tab_per_channel(): void
    {
        $this->flip('webhook', '1');

        $this->get('/')->assertOk()
            ->assertSee('Get notified')
            ->assertSee('class="ways"', false)
            ->assertSeeInOrder(['for="sub-way-email"', 'Email', 'for="sub-way-webhook"', 'Webhook'], false)
            ->assertSee('id="sub-email"', false)
            ->assertSee('name="channel" value="webhook"', false)
            ->assertSee('id="sub-url" name="url" type="url"', false)
            ->assertSee('Webhook address');
    }

    public function test_with_only_webhook_on_there_are_no_tabs_and_no_email_field(): void
    {
        $this->flip('webhook', '1');
        $this->flip('email', '0');

        $this->get('/')->assertOk()
            ->assertSee('Get notified')
            ->assertDontSee('class="ways"', false)
            ->assertDontSee('id="sub-email"', false)
            ->assertSee('id="sub-url"', false);
    }

    public function test_webhook_needs_no_mail_transport(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '']);
        $this->get('/')->assertOk()->assertDontSee('Get notified');

        $this->flip('webhook', '1');

        $this->get('/')->assertOk()
            ->assertSee('Get notified')
            ->assertDontSee('class="ways"', false)
            ->assertDontSee('id="sub-email"', false)
            ->assertSee('id="sub-url"', false);
    }

    public function test_with_every_channel_off_there_is_no_button_and_no_token(): void
    {
        $this->flip('email', '0');

        $this->get('/')->assertOk()->assertDontSee('Get notified');
        $this->get('/subscribe/token')->assertNotFound();

        $this->flip('webhook', '1');
        $this->get('/subscribe/token')->assertOk()->assertJsonStructure(['token']);
    }

    public function test_the_fallback_copy_offers_no_channel_at_all(): void
    {
        // No request before it: the copy is made by the scheduler, without a session.
        Setting::put(Subscriptions::WEBHOOK_KEY, '1');
        $page = StatusPage::default();
        $page->forceFill(['is_published' => true])->save();

        [$html] = app(FallbackCopy::class)->render($page, now());

        $this->assertStringNotContainsString('Get notified', $html);
        $this->assertStringNotContainsString('Webhook address', $html);
        // The stylesheet is inlined, so the tab rules are in the file; the tabs themselves are not.
        $this->assertStringNotContainsString('id="sub-way-webhook"', $html);
        $this->assertStringNotContainsString('id="sub-url"', $html);
    }
}
