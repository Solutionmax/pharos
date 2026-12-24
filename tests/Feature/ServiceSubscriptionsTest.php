<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\StatusPage;
use App\Models\Subscriber;
use App\Models\SubscriberNotification;
use App\Models\User;
use App\Services\MaintenanceNotifier;
use App\Services\PageContext;
use App\Services\SubscriberNotifier;
use App\Services\SubscriberPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ServiceSubscriptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_selected_services_filter_incidents_and_maintenance_and_keep_legacy_all(): void
    {
        $a = Component::create(['name' => 'A']);
        $b = Component::create(['name' => 'B']);
        $legacy = Subscriber::create(['email' => 'all@example.com', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
        $selected = Subscriber::create(['email' => 'a@example.com', 'token' => Subscriber::freshToken(), 'verified_at' => now(), 'all_services' => false]);
        $selected->components()->sync([$a->id]);
        $incident = Incident::create(['name' => 'B down', 'status' => 1, 'occurred_at' => now()]);
        $incident->components()->attach($b->id, ['status' => 4]);
        $update = IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 1, 'message' => 'B down']);
        $this->assertEquals([$legacy->id], SubscriberNotification::where('incident_update_id', $update->id)->pluck('subscriber_id')->all());
        $incident->components()->sync([$a->id => ['status' => 4]]);
        $next = IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 2, 'message' => 'A affected too']);
        $this->assertSame(2, SubscriberNotification::where('incident_update_id', $next->id)->count());
        $incident->components()->sync([$b->id => ['status' => 1]]);
        $resolved = IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 4, 'message' => 'Resolved']);
        $this->assertSame(2, SubscriberNotification::where('incident_update_id', $resolved->id)->count());
        $maintenance = Maintenance::create(['title' => 'B work', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);
        $maintenance->components()->attach($b->id);
        $this->assertSame(1, app(MaintenanceNotifier::class)->queue($maintenance));
    }

    public function test_signed_preferences_require_current_token_and_scoped_public_components(): void
    {
        $a = Component::create(['name' => 'A']);
        $subscriber = Subscriber::create(['email' => 'a@example.com', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
        $url = $subscriber->preferencesUrl();
        $this->get($url)->assertOk()->assertSee('A');
        $this->post($url, ['all_services' => false, 'component_ids' => [$a->id]])->assertRedirect();
        $this->assertFalse($subscriber->fresh()->all_services);
        $this->assertEquals([$a->id], $subscriber->components()->pluck('components.id')->all());
        $page = StatusPage::create(['name' => 'Other', 'slug' => 'other', 'is_published' => true]);
        $foreign = app(PageContext::class)->run($page->id, fn () => Component::create(['name' => 'Foreign']));
        $this->post($url, ['all_services' => false, 'component_ids' => [$foreign->id]])->assertSessionHasErrors('component_ids.0');
        // Not "The component ids field is required when all services is 0."
        $this->post($url, ['all_services' => false, 'component_ids' => []])->assertSessionHasErrors(['component_ids' => 'Choose at least one service']);
        $this->post($url, ['all_services' => '0'])->assertSessionHasErrors(['component_ids' => 'Choose at least one service']);
        $subscriber->update(['token' => Subscriber::freshToken()]);
        $this->get($url)->assertForbidden();
        $this->get('/subscribe/preferences/'.$subscriber->id)->assertForbidden();
    }

    public function test_the_preferences_page_groups_services_and_says_what_was_saved(): void
    {
        $a = Component::create(['name' => 'Website']);
        $group = ComponentGroup::create(['name' => 'Shared hosting', 'visible' => true]);
        $b = Component::create(['name' => 'Mail', 'component_group_id' => $group->id]);
        $subscriber = Subscriber::create(['email' => 'a@example.com', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
        $url = $subscriber->preferencesUrl();

        $page = $this->get($url)->assertOk()->assertSeeInOrder(['Every service', 'Website', 'Shared hosting', 'Mail', 'What arrives', 'Unsubscribe from all mail'])
            ->assertSee('name="robots" content="noindex"', false);
        $this->assertMatchesRegularExpression('/name="all_services" value="1"\s+checked/', $page->getContent());

        $this->followingRedirects()->post($url, ['all_services' => '0', 'component_ids' => [$b->id]])
            ->assertSee('Saved. You get mail about 1 of 2 services.');
        $page = $this->get($url)->assertDontSee('Saved.');
        $this->assertMatchesRegularExpression('/value="'.$b->id.'"\s+checked/', $page->getContent());
        $this->assertDoesNotMatchRegularExpression('/name="component_ids\[\]" value="'.$a->id.'"\s+checked/', $page->getContent());

        $this->followingRedirects()->post($url, ['all_services' => '1', 'component_ids' => [$b->id]])->assertSee('Saved. You get mail about every service.');
        $this->assertSame(0, $subscriber->components()->count());
    }

    public function test_the_preferences_page_shows_what_was_sent_when_it_is_refused(): void
    {
        $a = Component::create(['name' => 'Website']);
        $hidden = Component::create(['name' => 'Old', 'enabled' => false]);
        $subscriber = Subscriber::create(['email' => 'a@example.com', 'token' => Subscriber::freshToken(), 'verified_at' => now(), 'all_services' => false]);
        $subscriber->components()->attach([$a->id, $hidden->id]);
        $url = $subscriber->preferencesUrl();

        $page = $this->from($url)->followingRedirects()->post($url, ['all_services' => '0'])->assertSee('Choose at least one service');
        $this->assertDoesNotMatchRegularExpression('/value="'.$a->id.'"\s+checked/', $page->getContent());
        $page->assertSee('class="pref-save on"', false);

        // A service that left the page is not counted.
        $this->followingRedirects()->post($url, ['all_services' => '0', 'component_ids' => [$a->id]])->assertSee('about 1 of 1 services');
        $this->get($url)->assertSee('class="pref-save"', false);
    }

    public function test_a_webhook_does_not_read_about_mail_on_its_preferences_page(): void
    {
        Component::create(['name' => 'Website']);
        $hook = Subscriber::create(['channel' => 'webhook', 'webhook_url' => 'https://hooks.example.com/x', 'webhook_key' => 'k', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);

        $this->get($hook->fresh()->preferencesUrl())->assertOk()->assertSee('You follow every service')
            ->assertDontSee('What arrives')->assertDontSee('mail about');
    }

    public function test_preferences_changed_after_queueing_skip_irrelevant_mail(): void
    {
        Mail::fake();
        $a = Component::create(['name' => 'A']);
        $b = Component::create(['name' => 'B']);
        $subscriber = Subscriber::create(['email' => 'pending@example.com', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
        $incident = Incident::create(['name' => 'A down', 'status' => 1, 'occurred_at' => now()]);
        $incident->components()->attach($a->id, ['status' => 4]);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 1, 'message' => 'A down']);
        SubscriberPreferences::save($subscriber, ['all_services' => false, 'component_ids' => [$b->id]]);
        app(SubscriberNotifier::class)->sendPending();
        Mail::assertNothingSent();
        $resolved = IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 4, 'message' => 'Resolved']);
        $this->assertSame(0, SubscriberNotification::where('incident_update_id', $resolved->id)->count());
    }

    public function test_guessed_email_cannot_change_an_active_subscribers_preferences(): void
    {
        $a = Component::create(['name' => 'A']);
        $subscriber = Subscriber::create(['email' => 'victim@example.com', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
        $token = $subscriber->token;
        $this->post('/subscribe', ['email' => 'victim@example.com', 'all_services' => false, 'component_ids' => [$a->id]])->assertRedirect();
        $this->assertTrue($subscriber->fresh()->all_services);
        $this->assertSame($token, $subscriber->fresh()->token);
        $this->assertSame(0, $subscriber->components()->count());
    }

    public function test_signup_rejects_cross_page_choices_before_sending_mail(): void
    {
        $page = StatusPage::create(['name' => 'Other', 'slug' => 'other', 'is_published' => true]);
        $foreign = app(PageContext::class)->run($page->id, fn () => Component::create(['name' => 'Foreign']));
        $this->post('/subscribe', ['email' => 'new@example.com', 'all_services' => false, 'component_ids' => [$foreign->id]])->assertSessionHasErrors('component_ids.0');
        $this->assertDatabaseCount('subscribers', 0);
    }

    /** "All services" stands ticked above the list; without a script it is still ticked when a service is chosen below it. */
    public function test_a_service_chosen_on_the_sign_up_form_is_the_choice(): void
    {
        config(['mail.default' => 'array']);
        User::factory()->create();
        $a = Component::create(['name' => 'Website']);
        Component::create(['name' => 'Mail']);

        $this->post('/subscribe', ['email' => 'one@example.com', 'all_services' => '1', 'component_ids' => [$a->id]])->assertRedirect()->assertSessionHasNoErrors();
        $one = Subscriber::where('email', 'one@example.com')->sole();
        $this->assertFalse($one->all_services);
        $this->assertSame([$a->id], $one->components()->pluck('components.id')->all());

        $this->post('/subscribe', ['email' => 'all@example.com', 'all_services' => '1'])->assertRedirect();
        $this->assertTrue(Subscriber::where('email', 'all@example.com')->sole()->all_services);

        // Neither: the form opens again and says what is missing.
        $page = $this->withCookie((string) config('session.cookie'), session()->getId())->from('/')->followingRedirects()->post('/subscribe', ['email' => 'none@example.com', 'all_services' => '0'])->assertSee('Choose at least one service');
        $this->assertMatchesRegularExpression('/<details class="updates"\s+open/', (string) $page->getContent());
        $this->assertDatabaseMissing('subscribers', ['email' => 'none@example.com']);
    }
}
