<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Mail\TextLimitMail;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\StatusPage;
use App\Models\TextNotification;
use App\Models\User;
use App\Services\PageContext;
use App\Services\TextBudget;
use App\Services\TextChannel;
use App\Services\TextNotifier;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesTwilio;
use Tests\TestCase;

/** One text when an incident is reported, one when it is resolved, and never twice. */
class TextMessageNotifierTest extends TestCase
{
    use FakesTwilio, RefreshDatabase;

    private const PHONE = '+31612345678';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2026-12-10 12:00:00');
        $this->twilio();
        $this->licence();
        $this->textsOn();
        StatusPage::default()->forceFill(['is_published' => true])->save();
    }

    /** @param  list<int>  $components */
    private function report(string $name = 'Outbound email delayed', string $visibility = 'public', array $components = []): Incident
    {
        $incident = Incident::create(['name' => $name, 'status' => IncidentStatus::Investigating, 'visibility' => $visibility, 'occurred_at' => now()]);
        $incident->components()->sync(array_fill_keys($components, ['status' => 3]));
        $this->update($incident, IncidentStatus::Investigating);

        return $incident;
    }

    private function update(Incident $incident, IncidentStatus $status): void
    {
        $incident->update(['status' => $status, 'resolved_at' => $status === IncidentStatus::Resolved ? now() : null]);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => $status, 'message' => 'Words', 'automatic' => false]);
    }

    private function notify(): void
    {
        $this->artisan('pharos:notify')->assertSuccessful();
    }

    public function test_one_text_when_reported_and_one_when_resolved(): void
    {
        $this->person(self::PHONE);
        $incident = $this->report();
        Http::assertNothingSent();
        $this->notify();

        $this->update($incident, IncidentStatus::Identified);
        $this->update($incident, IncidentStatus::Watching);
        $this->notify();
        $this->assertCount(1, $this->texts());

        $this->travel(134)->minutes();
        $this->update($incident, IncidentStatus::Resolved);
        $this->notify();
        $this->notify();

        $texts = $this->texts();
        $this->assertCount(2, $texts);
        $this->assertSame([self::PHONE, self::SENDER], [$texts[0]['To'], $texts[0]['From']]);
        $this->assertStringContainsString('Outbound email delayed. ', $texts[0]['Body']);
        $this->assertStringContainsString('Resolved after 2 h 14 min: Outbound email delayed.', $texts[1]['Body']);
        $this->assertSame(2, app(TextBudget::class)->used());
    }

    public function test_no_text_for_maintenance_or_for_what_is_not_public(): void
    {
        $this->person(self::PHONE);
        Maintenance::create(['title' => 'Upgrade', 'message' => 'x', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2), 'announce_minutes' => 1440]);
        $this->artisan('pharos:maintenance');
        $this->report('Internal', 'internal');
        $this->report('Signed in', 'authenticated');
        StatusPage::default()->forceFill(['is_published' => false])->save();
        $this->report('Nobody can see this');
        $this->notify();

        $this->assertSame([], $this->texts());
    }

    public function test_an_incident_made_internal_or_removed_before_sending_is_not_texted(): void
    {
        $this->person(self::PHONE);
        $this->report()->update(['visibility' => 'internal']);
        $this->report()->delete();
        $this->notify();

        $this->assertSame([], $this->texts());
        $this->assertSame(0, app(TextBudget::class)->used());
    }

    public function test_the_services_a_person_chose_are_respected(): void
    {
        $mail = ComponentGroup::create(['name' => 'Email', 'visible' => true]);
        $web = Component::create(['name' => 'web-01', 'enabled' => true]);
        $queue = Component::create(['name' => 'Outbound queue', 'component_group_id' => $mail->id, 'enabled' => true]);
        $this->person('+31600000001', 'All');
        $this->person('+31600000002', 'Email only', null, ['all_services' => false, 'component_group_id' => $mail->id]);
        $this->person('+31600000003', 'Web only', null, ['all_services' => false])->components()->sync([$web->id]);

        $this->report('Mail', components: [$queue->id]);
        $this->notify();
        $this->assertSame(['+31600000001', '+31600000002'], array_column($this->texts(), 'To'));

        $this->twilio();
        $this->report('Everything');
        $this->notify();
        $this->assertCount(3, $this->texts());

        // A service that is hidden now is nobody's business, whatever was chosen before.
        $this->twilio();
        $mail->update(['visible' => false]);
        $this->report('Hidden mail', components: [$queue->id]);
        $this->notify();
        $this->assertSame(['+31600000001'], array_column($this->texts(), 'To'));
    }

    public function test_people_switched_off_and_sign_ups_in_the_chosen_mode_get_nothing(): void
    {
        $this->person('+31600000001', 'Off', null, ['enabled' => false]);
        $visitor = $this->person('+31600000002', null);
        $incident = $this->report();
        $this->notify();
        $this->assertSame([], $this->texts());

        $this->textsOn('all');
        $this->update($incident, IncidentStatus::Resolved);
        $this->notify();
        $this->assertSame([$visitor->phone], array_column($this->texts(), 'To'));
    }

    public function test_switching_off_stops_what_was_still_waiting(): void
    {
        $this->person(self::PHONE);
        $this->report();
        TextChannel::switchOff();
        $this->notify();
        $this->textsOn();
        $this->notify();

        $this->assertSame([], $this->texts());
    }

    public function test_a_text_is_claimed_before_it_is_sent_so_a_crash_or_a_second_run_sends_no_other(): void
    {
        $this->person(self::PHONE);
        $this->person('+31687654321', 'Alex');
        $this->report();
        $second = 0;
        // While the first run waits for Twilio, another one works through the same outbox:
        // it leaves the first text alone, and the first run then leaves the second one alone.
        $this->twilio(function () use (&$second) {
            [$second] = app(TextNotifier::class)->sendPending();

            return Http::response(['sid' => 'SM1'], 201);
        });
        app(TextNotifier::class)->sendPending();

        $this->assertSame(1, $second);
        $this->assertEqualsCanonicalizing([self::PHONE, '+31687654321'], array_column($this->texts(), 'To'));

        // A run that died after its claim: nobody knows whether the text left, so it stays at that.
        $this->twilio();
        $this->report('Another');
        TextNotification::query()->whereNull('started_at')->update(['started_at' => now()->subHour()]);
        $this->notify();
        $this->assertSame([], $this->texts());
    }

    public function test_an_incident_is_queued_once_per_moment(): void
    {
        $this->person(self::PHONE);
        $incident = $this->report();
        app(TextNotifier::class)->queue($incident->updates()->first());
        $this->notify();
        $this->update($incident, IncidentStatus::Resolved);
        $this->notify();
        $this->update($incident, IncidentStatus::Investigating);
        $this->update($incident, IncidentStatus::Resolved);
        $this->notify();

        $this->assertCount(2, $this->texts());
    }

    public function test_a_note_on_an_incident_that_was_over_already_is_no_text(): void
    {
        // Over before texts were switched on, or before this person was added.
        $incident = $this->report('Old one');
        $this->update($incident, IncidentStatus::Resolved);
        $this->travel(30)->days();
        $this->person(self::PHONE);

        $this->update($incident, IncidentStatus::Resolved);
        $this->notify();
        $this->assertSame([], $this->texts());

        $this->update($incident, IncidentStatus::Investigating);
        $this->update($incident, IncidentStatus::Resolved);
        $this->notify();
        $this->assertCount(1, $this->texts());
    }

    public function test_reopened_before_the_text_left_it_is_sent_at_the_real_end(): void
    {
        $this->person(self::PHONE);
        $incident = $this->report();
        $this->notify();
        $this->update($incident, IncidentStatus::Resolved);
        $this->update($incident, IncidentStatus::Investigating);
        $this->notify();
        $this->assertCount(1, $this->texts());

        $this->update($incident, IncidentStatus::Resolved);
        $this->notify();
        $this->assertCount(2, $this->texts());
    }

    public function test_an_incident_over_before_the_first_text_left_costs_one_text(): void
    {
        $this->person(self::PHONE);
        $incident = $this->report();
        $this->update($incident, IncidentStatus::Resolved);
        $this->notify();

        $texts = $this->texts();
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('Resolved after', $texts[0]['Body']);
    }

    #[DataProvider('unknown')]
    public function test_after_an_unknown_outcome_it_is_not_sent_again(callable $answer): void
    {
        $this->twilio($answer);
        $this->person(self::PHONE);
        $this->report();
        $this->notify();
        $this->notify();

        $this->assertSame(1, $this->attempts());
        // It may have gone out, so it counts.
        $this->assertSame(1, app(TextBudget::class)->used());
    }

    public static function unknown(): array
    {
        return [
            'a timeout' => [fn () => throw self::connection(28)],
            'a broken connection' => [fn () => throw self::connection(56)],
            'a server error' => [fn () => Http::response('Bad gateway', 502)],
        ];
    }

    #[DataProvider('notSent')]
    public function test_what_certainly_did_not_leave_is_tried_three_times(callable $answer): void
    {
        $this->twilio($answer);
        $this->person(self::PHONE);
        $this->report();
        for ($run = 0; $run < 5; $run++) {
            $this->notify();
        }

        $this->assertSame(3, $this->attempts());
        $this->assertSame(0, app(TextBudget::class)->used());
    }

    public static function notSent(): array
    {
        return [
            'no connection' => [fn () => throw self::connection(7)],
            'too many requests' => [fn () => Http::response(['code' => 20429], 429)],
        ];
    }

    public function test_a_refused_text_is_not_repeated_and_does_not_count(): void
    {
        $this->twilio(Http::response(['code' => 21211, 'message' => 'Invalid To '.self::PHONE], 400));
        Log::spy();
        $this->person(self::PHONE);
        $this->report();
        $this->notify();
        $this->notify();

        $this->assertCount(1, $this->texts());
        $this->assertSame(0, app(TextBudget::class)->used());
        $error = (string) TextNotification::sole()->error;
        $this->assertStringContainsString('21211', $error);
        $this->assertStringNotContainsString('12345678', $error);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains($message.json_encode($context), '12345678')
            && ! str_contains($message.json_encode($context), self::AUTH))->once();
    }

    public function test_stop_marks_a_person_and_a_text_that_arrives_again_clears_it(): void
    {
        $this->twilio(Http::response(['code' => 21610, 'message' => 'unsubscribed'], 400));
        $person = $this->person(self::PHONE);
        $this->report();
        $this->notify();

        $this->assertNotNull($person->fresh()->stopped_at);
        $this->assertTrue($person->fresh()->enabled);
        $this->assertSame(0, app(TextBudget::class)->used());

        // They texted START: the next incident reaches them, and the mark goes.
        $this->twilio();
        $this->report('Another');
        $this->notify();
        $this->assertCount(1, $this->texts());
        $this->assertNull($person->fresh()->stopped_at);
    }

    public function test_the_welcome_text_waits_until_texts_are_on(): void
    {
        TextChannel::switchOff();
        app(TextNotifier::class)->welcome($this->person(self::PHONE));
        $this->notify();
        $this->assertSame([], $this->texts());

        $this->textsOn();
        $this->notify();
        $this->notify();
        $this->assertCount(1, $this->texts());
        $this->assertStringContainsString('STOP', $this->texts()[0]['Body']);
    }

    public function test_at_the_limit_texts_stop_until_the_first_and_the_administrators_get_one_email(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $pageAdmin = User::factory()->create(['role' => UserRole::User]);
        $pageAdmin->statusPages()->attach(StatusPage::defaultId(), ['role' => 'admin']);
        $editor = User::factory()->create(['role' => UserRole::User]);
        $editor->statusPages()->attach(StatusPage::defaultId(), ['role' => 'editor']);
        $this->textsOn('some', 2);
        foreach ([1, 2, 3] as $i) {
            $this->person('+3160000000'.$i, "P$i");
        }

        $this->report();
        $this->notify();
        $this->assertCount(2, $this->texts());
        $this->report('Another');
        $this->notify();
        $this->notify();
        $this->assertCount(2, $this->texts());
        Mail::assertSent(TextLimitMail::class, 2);
        Mail::assertSent(TextLimitMail::class, fn ($mail) => $mail->hasTo($admin->email));
        Mail::assertSent(TextLimitMail::class, fn ($mail) => $mail->hasTo($pageAdmin->email));

        // The first of the month, in UTC: a new count, and what was left out stays left out.
        $this->travelTo('2027-01-01 00:00:30');
        $this->notify();
        $this->assertCount(2, $this->texts());
        $this->report('New year');
        $this->notify();
        $this->assertCount(4, $this->texts());
        $this->assertSame(2, app(TextBudget::class)->used());
    }

    public function test_the_last_fifty_are_kept_for_the_people_the_administrator_added(): void
    {
        $this->textsOn('all', 200);
        $this->person('+31600000001', null);
        $chosen = $this->person('+31600000002', 'Clinic');
        DB::table('text_usage')->insert(['status_page_id' => StatusPage::defaultId(), 'month' => '2026-12', 'used' => 150]);

        $this->report();
        $this->notify();

        $this->assertSame([$chosen->phone], array_column($this->texts(), 'To'));
        $this->assertNull(app(TextBudget::class)->take(false));
        $this->assertSame('2026-12', app(TextBudget::class)->take(true));

        // The administrators hear it twice: when the sign ups stop, and when nobody gets a text any more.
        User::factory()->create(['role' => UserRole::Admin]);
        $this->notify();
        Mail::assertSent(TextLimitMail::class, 1);
        DB::table('text_usage')->update(['used' => 200]);
        for ($i = 0; $i < 2; $i++) {
            $this->assertNull(app(TextBudget::class)->take(true));
            $this->notify();
        }
        Mail::assertSent(TextLimitMail::class, 2);
        Mail::assertSent(TextLimitMail::class, fn (TextLimitMail $mail) => str_contains($mail->render(), 'No more texts go out until the 1st.'));

        // A small limit keeps half, so sign ups still work.
        $this->textsOn('all', 60);
        DB::table('text_usage')->update(['used' => 29]);
        $this->assertNotNull(app(TextBudget::class)->take(false));
        $this->assertNull(app(TextBudget::class)->take(false));
    }

    public function test_the_limit_mail_says_what_happens(): void
    {
        DB::table('text_usage')->insert(['status_page_id' => StatusPage::defaultId(), 'month' => '2026-12', 'used' => 500]);
        $html = (new TextLimitMail(500, 0))->render();

        $this->assertStringContainsString('500', $html);
        $this->assertStringContainsString('/admin/subscribers/texts', $html);
    }

    public function test_every_page_texts_from_its_own_account_and_limit(): void
    {
        $page = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);
        $this->person(self::PHONE);
        app(PageContext::class)->run($page->id, function () {
            $this->person(self::PHONE);
            $this->report('On a page without texts');
        });
        $this->notify();

        $this->assertSame([], $this->texts());
        $this->assertSame(0, app(PageContext::class)->run($page->id, fn () => app(TextBudget::class)->used()));
    }

    private static function connection(int $errno): ConnectionException
    {
        return new ConnectionException("cURL error $errno", 0, new ConnectException("cURL error $errno", new PsrRequest('POST', 'https://api.twilio.com'), null, ['errno' => $errno]));
    }

    /** Http::recorded() leaves out a call that threw, so the outbox does the counting. */
    private function attempts(): int
    {
        return (int) DB::table('text_notifications')->sum('attempts');
    }
}
