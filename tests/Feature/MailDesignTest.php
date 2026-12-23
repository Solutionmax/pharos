<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Mail\IncidentNoticeMail;
use App\Mail\MaintenanceNoticeMail;
use App\Mail\SubscribeConfirmMail;
use App\Models\Component;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\MailTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The design of 1.6: a coloured head with one sentence, the course of the incident, the newest message, then the older ones. */
class MailDesignTest extends TestCase
{
    use RefreshDatabase;

    private const RED_HEAD = 'bgcolor="#fee4e2"';

    private const BLUE_HEAD = 'bgcolor="#e8f1fd"';

    private const GREEN_HEAD = 'bgcolor="#e6f7ef"';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Setting::put('brand.name', 'Acme Cloud');
        Carbon::setTestNow('2026-11-28 01:04:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function subscriber(bool $all = true): Subscriber
    {
        return Subscriber::create(['email' => 'anna@example.net', 'token' => Subscriber::freshToken(), 'verified_at' => now(), 'all_services' => $all]);
    }

    private function incident(int $impact = 4): Incident
    {
        $incident = Incident::create(['name' => 'Website unreachable', 'status' => IncidentStatus::Investigating, 'occurred_at' => now()]);
        $incident->components()->attach(Component::create(['name' => 'Website'])->id, ['status' => $impact]);

        return $incident;
    }

    private function say(Incident $incident, string $time, IncidentStatus $status, string $message): IncidentUpdate
    {
        Carbon::setTestNow('2026-11-28 '.$time);
        if ($status === IncidentStatus::Resolved) {
            $incident->update(['resolved_at' => now(), 'status' => $status]);
        }

        return IncidentUpdate::create(['incident_id' => $incident->id, 'status' => $status, 'message' => $message])->fresh();
    }

    /** @return array{0: string, 1: string} html and text */
    private function mail(IncidentUpdate $update, ?Subscriber $subscriber = null): array
    {
        $mail = new IncidentNoticeMail($update, $subscriber ?? $this->subscriber());

        return [$mail->render(), (string) view($mail->textView, $mail->buildViewData())];
    }

    public function test_each_state_has_its_own_sentence_and_colour_in_the_head(): void
    {
        $incident = $this->incident();
        $subscriber = $this->subscriber();
        $steps = [
            ['01:04', IncidentStatus::Investigating, 'We are investigating', self::RED_HEAD],
            ['01:08', IncidentStatus::Identified, 'We found the cause', self::RED_HEAD],
            ['01:13', IncidentStatus::Watching, 'We are watching the recovery', self::BLUE_HEAD],
            ['01:19', IncidentStatus::Resolved, 'Resolved after 15 min', self::GREEN_HEAD],
        ];

        foreach ($steps as [$time, $status, $sentence, $head]) {
            [$html, $text] = $this->mail($this->say($incident, $time, $status, 'Message of '.$time), $subscriber);
            $this->assertStringContainsString($sentence, $html);
            $this->assertStringContainsString($head, $html);
            $this->assertStringContainsString($sentence, $text);
        }
    }

    public function test_the_head_says_how_long_it_takes_so_far_once_it_takes_a_while(): void
    {
        $incident = $this->incident();
        [$first] = $this->mail($this->say($incident, '01:04', IncidentStatus::Investigating, 'Looking.'));
        $this->assertStringNotContainsString('so far', $first);

        [$html, $text] = $this->mail($this->say($incident, '01:13', IncidentStatus::Watching, 'Back.'), Subscriber::first());
        $this->assertStringContainsString('9 min so far', $html);
        $this->assertStringContainsString('9 min so far', $text);
    }

    public function test_a_mail_shows_the_course_up_to_its_own_message_and_nothing_later(): void
    {
        $incident = $this->incident();
        $this->say($incident, '01:04', IncidentStatus::Investigating, 'Site does not answer.');
        $second = $this->say($incident, '01:08', IncidentStatus::Identified, 'The web server stopped.');
        $this->say($incident, '01:13', IncidentStatus::Watching, 'The site loads again.');

        [$html, $text] = $this->mail($second);

        $this->assertStringContainsString('Unreachable', $html);
        $this->assertStringContainsString('still open', $html);
        $this->assertStringContainsString('01:04', $html);
        $this->assertStringContainsString('01:08', $html);
        $this->assertStringNotContainsString('01:13', $html);
        $this->assertStringNotContainsString('The site loads again.', $html.$text);
        // The older message stands below the newest one, in both parts.
        $this->assertGreaterThan(strrpos($html, 'The web server stopped.'), strrpos($html, 'Site does not answer.'));
        $this->assertStringContainsString("Investigating, 01:04\nSite does not answer.", $text);
    }

    public function test_a_resolved_mail_ends_the_line_in_green(): void
    {
        $incident = $this->incident();
        $this->say($incident, '01:04', IncidentStatus::Investigating, 'Looking.');
        [$html] = $this->mail($this->say($incident, '01:19', IncidentStatus::Resolved, 'It works.'));

        $this->assertStringContainsString('Back online', $html);
        $this->assertStringContainsString('01:19', $html);
        $this->assertStringNotContainsString('still open', $html);
        $this->assertStringContainsString('Affected', $html);
    }

    public function test_an_incident_reported_when_it_was_over_still_has_a_course(): void
    {
        $incident = $this->incident();
        [$html] = $this->mail($this->say($incident, '01:34', IncidentStatus::Resolved, 'Was brief.'));

        $this->assertStringContainsString('Resolved after 30 min', $html);
        $this->assertStringContainsString('01:04', $html);
        $this->assertStringContainsString('01:34', $html);
    }

    public function test_a_long_incident_keeps_the_mail_short(): void
    {
        $incident = $this->incident();
        for ($n = 1; $n <= 9; $n++) {
            $this->say($incident, "02:0$n", $n % 2 ? IncidentStatus::Investigating : IncidentStatus::Identified, "Note $n ".str_repeat('long ', 200));
        }
        [$html, $text] = $this->mail($this->say($incident, '03:00', IncidentStatus::Identified, 'Newest.'));

        $this->assertStringContainsString('Note 9', $html);
        $this->assertStringNotContainsString('Note 4', $html);
        $this->assertStringContainsString('4 earlier messages are on the status page.', $html);
        $this->assertStringContainsString('4 earlier messages are on the status page.', $text);
        // Gmail cuts a mail off at 102 kB, and with it the way to unsubscribe.
        $this->assertLessThan(60000, strlen($html));
    }

    public function test_an_older_message_is_printed_as_text(): void
    {
        $incident = $this->incident();
        $this->say($incident, '01:04', IncidentStatus::Investigating, '**Down** <script>alert(1)</script>');
        [$html] = $this->mail($this->say($incident, '01:08', IncidentStatus::Identified, 'A {timeline} and {earlier} typed by the operator.'));

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('Down &lt;script&gt;', $html);
        $this->assertStringContainsString('A {timeline} and {earlier} typed by the operator.', $html);
    }

    public function test_the_foot_says_why_this_mail_came_and_the_zone_of_its_times(): void
    {
        Setting::put('app.timezone', 'Europe/Madrid');
        $incident = $this->incident();
        $update = $this->say($incident, '01:04', IncidentStatus::Investigating, 'Looking.');
        [$html, $text] = $this->mail($update);

        $this->assertStringContainsString('You get this mail because anna@example.net follows all services of Acme Cloud.', $html);
        $this->assertStringContainsString('Times in UTC+01:00.', $html);
        $this->assertStringContainsString('You get this mail because anna@example.net follows all services of Acme Cloud.', $text);

        $picky = Subscriber::create(['email' => 'bo@example.net', 'token' => Subscriber::freshToken(), 'verified_at' => now(), 'all_services' => false]);
        $picky->components()->attach($incident->components->first()->id);
        [$html] = $this->mail($update, $picky);
        $this->assertStringContainsString('because bo@example.net follows 1 service of Acme Cloud.', $html);
    }

    /** Wording saved before 1.6 starts with the status and the name: that becomes the head, with the customer's own words. */
    public function test_a_template_from_before_keeps_its_words_and_gets_the_head(): void
    {
        $vars = ['status' => 'Identified', 'incident' => 'Queue *full*', 'message' => 'Busy.', 'components' => 'Mail', 'tone' => 'b', 'elapsed' => '4 min so far', 'unsubscribe' => 'https://s.example.net/u'];
        $r = app(MailTemplates::class)->render('incident_updated', $vars, body: "{status}\n\n# {incident}\n\n> {message}");

        $this->assertStringContainsString(self::RED_HEAD, $r['html']);
        $this->assertStringContainsString('>Identified</p>', $r['html']);
        $this->assertStringContainsString('Queue *full*', $r['html']);
        $this->assertStringContainsString('<blockquote', $r['html']);
        $this->assertSame(1, substr_count($r['html'], 'Queue *full*'));

        // Without that opening there is no head, and nothing is added to what they wrote.
        $r = app(MailTemplates::class)->render('incident_updated', $vars, body: 'Dear {name}, {incident} is **{status}**.');
        $this->assertStringNotContainsString(self::RED_HEAD, $r['html']);
        $this->assertStringNotContainsString('so far', $r['html']);
    }

    public function test_a_block_never_ends_up_in_a_subject_or_a_sentence(): void
    {
        $sample = app(MailTemplates::class)->sample('incident_updated', User::factory()->make(['email' => 'ray@example.net']));
        $r = app(MailTemplates::class)->render('incident_updated', $sample, 'Now {timeline}{earlier}!', 'Before {timeline} after');

        $this->assertSame('Now !', $r['subject']);
        $this->assertStringContainsString('Before  after', $r['html']);

        // Nor in the head, where only words belong.
        foreach (["{timeline}\n# {incident}\n\n{message}", "{headline}\n\n# {incident} {timeline}\n\n{message}", "{headline} {earlier}\n\n# {incident}"] as $body) {
            $r = app(MailTemplates::class)->render('incident_updated', $sample, null, $body);
            $this->assertDoesNotMatchRegularExpression('/block[0-9a-f]{24}/', $r['html'].$r['text'], $body);
            $this->assertStringContainsString('Outbound email delayed', $r['html']);
        }
    }

    public function test_the_words_of_the_operator_are_never_read_as_tags_also_in_a_quote(): void
    {
        $vars = ['headline' => 'H', 'incident' => 'I', 'status' => 'S', 'message' => "Type {timeline} or {link} here.\nSecond line.", 'components' => '', 'link' => 'https://s.example.net/', 'tone' => 'b'];
        $r = app(MailTemplates::class)->render('incident_updated', $vars, null, '> {message}');

        // On the text part: the html also holds the message as the hidden inbox line.
        $this->assertStringContainsString('Type {timeline} or {link} here.', $r['text']);
        $this->assertMatchesRegularExpression('/<blockquote[^>]*>.*Second line\..*<\/blockquote>/s', $r['html']);
    }

    /** The first "Resolved" may leave late, after the incident was opened and closed again. */
    public function test_a_late_mail_tells_the_course_as_it_was(): void
    {
        $incident = $this->incident();
        $this->say($incident, '01:04', IncidentStatus::Investigating, 'Looking.');
        $first = $this->say($incident, '01:14', IncidentStatus::Resolved, 'Fixed.');
        $this->say($incident, '02:00', IncidentStatus::Investigating, 'Back again.');
        $second = $this->say($incident, '04:04', IncidentStatus::Resolved, 'Really fixed.');

        $reader = $this->subscriber();
        $this->assertStringContainsString('Resolved after 10 min', $this->mail($first, $reader)[0]);
        $this->assertStringContainsString('Resolved after 3 h', $this->mail($second, $reader)[0]);
    }

    public function test_the_foot_counts_only_services_the_reader_can_see(): void
    {
        $incident = $this->incident();
        $picky = $this->subscriber(all: false);
        $picky->components()->attach([$incident->components->first()->id, Component::create(['name' => 'Old', 'enabled' => false])->id]);

        $this->assertStringContainsString('follows 1 service of', $this->mail($this->say($incident, '01:04', IncidentStatus::Investigating, 'x'), $picky)[0]);
    }

    public function test_maintenance_names_the_zone_and_the_day_of_its_own_times(): void
    {
        Setting::put('app.timezone', 'Europe/Madrid');
        $mail = function (string $start, string $end): string {
            $window = Maintenance::create(['title' => 'Move', 'starts_at' => $start, 'ends_at' => $end])->fresh();

            return (new MaintenanceNoticeMail($window, $this->subscriber()))->render();
        };
        // Sent in winter, about a window in summer time.
        Carbon::setTestNow('2027-03-26 10:00:00');
        $this->assertStringContainsString('Times in UTC+02:00.', $mail('2027-03-30 22:00:00', '2027-03-31 00:00:00'));
        Subscriber::query()->delete();
        // Midnight on its own is the end of the day it started, not of a day later that week.
        $this->assertStringContainsString('6 May, 00:00', $mail('2027-05-02 22:00:00', '2027-05-06 00:00:00'));
    }

    public function test_the_maintenance_mail_draws_the_window(): void
    {
        Carbon::setTestNow('2026-12-23 10:00:00');
        $maintenance = Maintenance::create(['title' => 'Database upgrade', 'message' => 'Short interruptions.', 'starts_at' => '2026-12-29 22:00:00', 'ends_at' => '2026-12-30 00:00:00']);
        $maintenance->components()->attach(Component::create(['name' => 'Database'])->id);
        $mail = new MaintenanceNoticeMail($maintenance->fresh(), $this->subscriber());
        $html = $mail->render();
        $text = (string) view($mail->textView, $mail->buildViewData());

        $this->assertStringContainsString('Maintenance on 29 December', $html);
        $this->assertStringContainsString('in 6 days', $html);
        $this->assertStringContainsString(self::BLUE_HEAD, $html);
        $this->assertStringContainsString('2 h', $html);
        $this->assertStringContainsString('#maintenance-'.$maintenance->id, $html);
        // The text part cannot draw: it says the window in full.
        $this->assertStringContainsString('From 29 December 2026, 22:00 until 30 December 2026, 00:00', $text);
    }

    public function test_the_confirmation_mail_wears_the_same_frame_without_a_head(): void
    {
        $html = (new SubscribeConfirmMail($this->subscriber()))->render();

        $this->assertStringContainsString('Confirm your subscription', $html);
        $this->assertStringNotContainsString('You get this mail because', $html);
        foreach ([self::RED_HEAD, self::BLUE_HEAD, self::GREEN_HEAD] as $head) {
            $this->assertStringNotContainsString($head, $html);
        }
    }

    public function test_every_template_has_a_sample_that_leaves_no_tag_behind(): void
    {
        $user = User::factory()->make(['email' => 'ray@example.net']);
        $templates = app(MailTemplates::class);
        foreach (MailTemplates::keys() as $key) {
            $r = $templates->render($key, $templates->sample($key, $user));
            $this->assertDoesNotMatchRegularExpression('/\{[a-z]+\}/', $r['html'].$r['text'].$r['subject'], $key);
        }
    }
}
