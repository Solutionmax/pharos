<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Component;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\PageContext;
use App\Services\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The Channels card: every way a page sends news, each with its own switch.
 * Email is the switch that was there; Webhook is new and starts off.
 */
class SubscriberChannelsTest extends TestCase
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

    public function test_email_starts_on_and_webhook_starts_off(): void
    {
        $this->assertTrue(Subscriptions::on('email'));
        $this->assertFalse(Subscriptions::on('webhook'));
        $this->assertSame(['email'], Subscriptions::offered());
    }

    public function test_the_card_has_a_row_per_channel_and_a_switch_for_email_and_webhook(): void
    {
        $this->actingAs($this->user)->get('/admin/subscribers')->assertOk()
            ->assertSee('Channels')
            ->assertSeeInOrder(['Email', 'Every incident update, and planned maintenance.', 'Switch off', 'Webhook', 'The same news, posted to a system of theirs.', 'Switch on', 'Text message', 'Only when an incident is reported, and when it is resolved.'])
            ->assertSee('name="channel" value="email"', false)
            ->assertSee('name="channel" value="webhook"', false)
            ->assertDontSee('name="channel" value="text"', false);

        // Texts have screens of their own, so this switch refuses them.
        $this->flip('text', '1')->assertSessionHasErrors('channel');
    }

    public function test_switching_webhook_on_is_stored_per_page_and_audited(): void
    {
        $other = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);

        $this->flip('webhook', '1')->assertRedirect('/admin/subscribers')->assertSessionHas('status');

        $this->assertSame('1', Setting::get(Subscriptions::WEBHOOK_KEY));
        $this->assertTrue(Subscriptions::on('email'), 'Email is left alone.');
        $this->assertSame(1, AuditEntry::where('action', 'subscribers.webhook_enabled')->count());
        $this->assertFalse(app(PageContext::class)->run($other->id, fn () => Subscriptions::on('webhook')));

        $this->actingAs($this->user)->get('/admin/subscribers')->assertOk()
            ->assertSeeInOrder(['Webhook', 'Switch off']);

        $this->flip('webhook', '0');
        $this->assertFalse(Subscriptions::on('webhook'));
        $this->assertSame(1, AuditEntry::where('action', 'subscribers.webhook_disabled')->count());
    }

    public function test_the_switch_knows_only_the_channels_that_exist(): void
    {
        $this->actingAs($this->user)->postJson('/admin/subscribers/enabled', ['channel' => 'sms', 'enabled' => '1'])
            ->assertStatus(422)->assertJsonValidationErrors('channel');
    }

    public function test_the_old_form_without_a_channel_still_switches_email(): void
    {
        $this->actingAs($this->user)->post('/admin/subscribers/enabled', ['enabled' => '0'])->assertRedirect('/admin/subscribers');

        $this->assertFalse(Subscriptions::on('email'));
        $this->assertFalse(Subscriptions::on('webhook'));
    }

    public function test_the_sidebar_says_off_only_when_no_channel_is_on(): void
    {
        $this->flip('email', '0');
        $this->actingAs($this->user)->get('/admin/incidents')->assertOk()->assertSee('<span class="navhint">off</span>', false);

        $this->flip('webhook', '1');
        $this->actingAs($this->user)->get('/admin/incidents')->assertOk()->assertDontSee('<span class="navhint">off</span>', false);
    }
}
