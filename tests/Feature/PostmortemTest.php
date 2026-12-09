<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\PostmortemMail;
use App\Models\Component;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\PostmortemNotification;
use App\Models\StatusPage;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\MailTemplates;
use App\Services\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** After an incident: what happened, why, and what changes, written once and shown where the incident is. */
class PostmortemTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $with */
    protected function incident(array $with = []): Incident
    {
        $incident = Incident::create($with + ['name' => 'web-06 unreachable', 'status' => 4, 'occurred_at' => '2026-11-30 16:53:00', 'resolved_at' => '2026-11-30 17:27:00']);
        $incident->components()->attach(Component::firstOrCreate(['name' => 'web-06'])->id, ['status' => 4]);
        // Written before any subscriber exists, so the only mail in these tests is the postmortem.
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => $incident->status, 'message' => 'Back.', 'created_at' => '2026-11-30 17:27:00']);

        return $incident;
    }

    /** @param array<string, mixed> $with */
    protected function save(Incident $incident, array $with = [])
    {
        return $this->actingAs($this->admin)->post('/admin/pages/'.StatusPage::default()->id.'/incidents/'.$incident->id.'/postmortem', $with + [
            'happened' => 'A disk on web-06 filled up and the web server stopped answering.',
            'cause' => 'Log rotation was **off** after the last migration.',
            'changes' => "Log rotation is back on.\nA check now warns at 80 percent disk use.",
        ]);
    }

    protected function subscriber(string $email = 'a@example.test'): Subscriber
    {
        return Subscriber::create(['email' => $email, 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
    }

    // ---------- writing it ----------

    public function test_the_card_is_offered_on_a_resolved_incident_only(): void
    {
        $page = '/admin/pages/'.StatusPage::default()->id.'/incidents/';
        $this->actingAs($this->admin)->get($page.$this->incident()->id.'/update')->assertOk()->assertSee('Save postmortem');
        $open = $this->incident(['name' => 'Still down', 'status' => 1, 'resolved_at' => null]);
        $this->actingAs($this->admin)->get($page.$open->id.'/update')->assertOk()->assertDontSee('Save postmortem');
    }

    public function test_a_saved_postmortem_stays_a_draft_until_it_is_published(): void
    {
        $incident = $this->incident();
        $this->save($incident)->assertSessionHasNoErrors()->assertRedirect();

        $incident->refresh();
        $this->assertSame('A disk on web-06 filled up and the web server stopped answering.', $incident->postmortem_happened);
        $this->assertNull($incident->postmortem_published_at);
        $this->get('/incidents/'.$incident->id)->assertOk()->assertDontSee('Postmortem')->assertDontSee('Log rotation');
        $this->actingAs($this->admin)->get('/admin/pages/'.StatusPage::default()->id.'/incidents/'.$incident->id.'/update')
            ->assertSee('A disk on web-06 filled up')->assertSee('Draft');
    }

    public function test_an_open_incident_takes_no_postmortem(): void
    {
        $open = $this->incident(['status' => 1, 'resolved_at' => null]);
        $this->save($open, ['published' => 1])->assertSessionHasErrors('happened');

        $this->assertNull($open->fresh()->postmortem_happened);
    }

    public function test_publishing_an_empty_postmortem_is_refused(): void
    {
        $incident = $this->incident();
        $this->save($incident, ['happened' => '', 'cause' => ' ', 'changes' => '', 'published' => 1])->assertSessionHasErrors('happened');

        $this->assertNull($incident->fresh()->postmortem_published_at);
    }

    public function test_a_viewer_cannot_write_one(): void
    {
        $incident = $this->incident();
        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach(StatusPage::default()->id, ['role' => 'viewer']);

        $this->actingAs($viewer)->post('/admin/pages/'.StatusPage::default()->id.'/incidents/'.$incident->id.'/postmortem', ['happened' => 'x', 'published' => 1])->assertForbidden();
        $this->assertNull($incident->fresh()->postmortem_happened);
    }

    // ---------- reading it ----------

    public function test_a_published_postmortem_shows_under_the_incident_with_its_parts(): void
    {
        $incident = $this->incident();
        $this->save($incident, ['published' => 1])->assertSessionHasNoErrors();

        $this->get('/incidents/'.$incident->id)->assertOk()
            ->assertSeeInOrder(['Back.', 'Postmortem', 'Published 1 Dec', 'What happened', 'A disk on web-06 filled up', 'Root cause', 'What we change'])
            ->assertSee('Log rotation was <strong>off</strong> after the last migration.', false)
            ->assertSee('<li>Log rotation is back on.</li>', false)
            ->assertSee('<li>A check now warns at 80 percent disk use.</li>', false);
    }

    public function test_a_part_left_empty_is_left_out(): void
    {
        $incident = $this->incident();
        $this->save($incident, ['cause' => '', 'published' => 1])->assertSessionHasNoErrors();

        $this->get('/incidents/'.$incident->id)->assertOk()->assertSee('What happened')->assertDontSee('Root cause')->assertSee('What we change');
    }

    public function test_what_looks_like_a_tag_is_shown_and_never_run(): void
    {
        $incident = $this->incident();
        $this->save($incident, ['happened' => '<script>alert(1)</script>', 'changes' => '<img src=x onerror=alert(2)>', 'published' => 1]);

        $this->get('/incidents/'.$incident->id)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<img src=x', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_saving_again_keeps_the_day_it_was_first_published_and_unpublishing_hides_it(): void
    {
        $incident = $this->incident();
        $this->save($incident, ['published' => 1]);
        Carbon::setTestNow('2026-12-05 09:00:00');
        $this->save($incident, ['happened' => 'Reworded.', 'published' => 1]);

        $this->assertSame('2026-12-01', $incident->fresh()->postmortem_published_at->toDateString());

        $this->save($incident);
        $this->assertNull($incident->fresh()->postmortem_published_at);
        $this->get('/incidents/'.$incident->id)->assertOk()->assertDontSee('Postmortem');
    }

    public function test_the_api_carries_a_published_postmortem_and_nothing_of_a_draft(): void
    {
        $draft = $this->incident(['name' => 'Draft one']);
        $this->save($draft);
        $published = $this->incident();
        $this->save($published, ['published' => 1]);

        $rows = collect($this->getJson('/api/v1/incidents')->assertOk()->json('data'))->keyBy('id');
        $this->assertNull($rows[$draft->id]['postmortem']);
        $this->assertSame([
            'published_at' => $published->fresh()->postmortem_published_at->toIso8601String(),
            'what_happened' => 'A disk on web-06 filled up and the web server stopped answering.',
            'root_cause' => 'Log rotation was **off** after the last migration.',
            'what_we_change' => ['Log rotation is back on.', 'A check now warns at 80 percent disk use.'],
        ], $rows[$published->id]['postmortem']);
    }

    public function test_the_feed_gets_an_item_for_a_published_postmortem(): void
    {
        $incident = $this->incident();
        $this->get('/feed.xml')->assertOk()->assertDontSee('Postmortem');
        $this->save($incident, ['published' => 1]);

        $this->get('/feed.xml')->assertOk()
            ->assertSee('<title>Postmortem: web-06 unreachable</title>', false)
            ->assertSee('A disk on web-06 filled up')
            ->assertSee('/incidents/'.$incident->id.'#postmortem', false);
    }

    public function test_the_monthly_report_links_the_postmortems_of_that_month(): void
    {
        $incident = $this->incident();
        $this->get('/reports?month=2026-11')->assertOk()->assertDontSee('Postmortems');
        $this->save($incident, ['published' => 1]);

        $this->get('/reports?month=2026-11')->assertOk()
            ->assertSee('Postmortems')->assertSee('web-06 unreachable')->assertSee('/incidents/'.$incident->id.'#postmortem', false);
        $this->get('/reports?month=2026-10')->assertOk()->assertDontSee('Postmortems');
    }

    // ---------- mailing it ----------

    public function test_it_is_mailed_once_to_subscribers_when_asked(): void
    {
        Mail::fake();
        $incident = $this->incident();
        $this->subscriber();
        $this->save($incident, ['published' => 1, 'mail' => 1])->assertSessionHasNoErrors();
        $this->assertNotNull($incident->fresh()->postmortem_mailed_at);

        $this->artisan('pharos:notify')->assertSuccessful();

        Mail::assertSent(PostmortemMail::class, function (PostmortemMail $mail) {
            $html = $mail->render();

            return $mail->hasTo('a@example.test') && $mail->envelope()->subject === '[Pharos] Postmortem: web-06 unreachable'
                && str_contains($html, 'What happened') && str_contains($html, 'A disk on web-06 filled up')
                && str_contains($html, 'Log rotation is back on.') && str_contains($html, '/incidents/');
        });
        $this->assertNotNull(PostmortemNotification::sole()->sent_at);

        // Asked again, sent again by the outbox: neither mails anyone twice.
        $this->save($incident, ['published' => 1, 'mail' => 1]);
        $this->artisan('pharos:notify')->assertSuccessful();
        Mail::assertSent(PostmortemMail::class, 1);
    }

    public function test_nothing_is_mailed_without_the_tick_for_a_draft_or_for_an_incident_that_is_not_public(): void
    {
        $this->subscriber();
        $this->save($this->incident(), ['published' => 1]);
        // A draft with the tick says the tick waits for publishing, instead of dropping it silently.
        $this->save($this->incident(), ['mail' => 1])->assertSessionHas('status', 'Postmortem saved as a draft. Nothing was sent: subscribers get it when you publish it with the tick on.');
        $this->save($this->incident(['visibility' => 'internal']), ['published' => 1, 'mail' => 1]);
        Subscriptions::set(false);
        $this->save($this->incident(), ['published' => 1, 'mail' => 1]);

        $this->assertSame(0, PostmortemNotification::count());
    }

    public function test_a_mail_that_could_not_be_queued_can_still_be_asked_for_later(): void
    {
        $incident = $this->incident();
        $this->subscriber();
        Subscriptions::set(false);
        $this->save($incident, ['published' => 1, 'mail' => 1])->assertSessionHasNoErrors();

        // Nothing went out, so the tick stays on offer for when subscriptions are back on.
        $this->assertNull($incident->fresh()->postmortem_mailed_at);
        Subscriptions::set(true);
        $this->save($incident, ['published' => 1, 'mail' => 1]);
        $this->assertNotNull($incident->fresh()->postmortem_mailed_at);
        $this->assertSame(1, PostmortemNotification::count());
    }

    public function test_only_subscribers_of_the_affected_service_get_it(): void
    {
        $incident = $this->incident();
        $this->subscriber('all@example.test');
        $follows = $this->subscriber('web06@example.test');
        $follows->update(['all_services' => false]);
        $follows->components()->attach(Component::where('name', 'web-06')->value('id'));
        $other = $this->subscriber('other@example.test');
        $other->update(['all_services' => false]);
        $other->components()->attach(Component::create(['name' => 'mail-01'])->id);

        $this->save($incident, ['published' => 1, 'mail' => 1]);

        $this->assertEqualsCanonicalizing(['all@example.test', 'web06@example.test'], PostmortemNotification::with('subscriber')->get()->pluck('subscriber.email')->all());
    }

    public function test_a_postmortem_taken_back_before_the_mail_left_is_not_sent(): void
    {
        Mail::fake();
        $incident = $this->incident();
        $this->subscriber();
        $this->save($incident, ['published' => 1, 'mail' => 1]);
        $this->save($incident);

        $this->artisan('pharos:notify')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_the_mail_is_a_template_like_the_other_five(): void
    {
        $this->assertContains('incident_postmortem', MailTemplates::keys());
        $this->assertSame('[{brand}] Postmortem: {incident}', MailTemplates::defaultSubject('incident_postmortem'));
        $this->assertContains('{message}', MailTemplates::tags('incident_postmortem'));
        $rendered = app(MailTemplates::class)->render('incident_postmortem', app(MailTemplates::class)->sample('incident_postmortem', $this->admin));
        $this->assertStringContainsString('Root cause', $rendered['html']);
    }

    /** The incident log on the status page folds the postmortem in under the messages, so nobody has to find the incident page. */
    public function test_the_status_page_folds_a_published_postmortem_into_the_incident_log(): void
    {
        $incident = $this->incident();
        $this->save($incident, ['published' => '1'])->assertSessionHasNoErrors();

        $this->get('/')->assertOk()
            ->assertSee('href="#pm-incident-'.$incident->id.'"', false)
            ->assertSee('<details class="more pm-more" id="pm-incident-'.$incident->id.'">', false)
            ->assertSeeInOrder(['Back.', 'Postmortem', 'Published 1 Dec', 'What happened', 'A disk on web-06 filled up', 'Full incident with all messages'])
            ->assertSee('Log rotation was <strong>off</strong> after the last migration.', false);
    }

    public function test_a_draft_postmortem_stays_off_the_status_page(): void
    {
        $incident = $this->incident();
        $this->save($incident)->assertSessionHasNoErrors();

        $this->get('/')->assertOk()
            ->assertDontSee('pm-incident-'.$incident->id, false)
            ->assertDontSee('A disk on web-06 filled up');
    }
}
