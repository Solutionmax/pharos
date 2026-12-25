<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Models\Component;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\Setting;
use App\Models\User;
use App\Services\Localization;
use App\Services\StatusTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * What the log of the status page says once something is over: a resolved incident
 * shows when it was back, finished maintenance stays on its day, and planned work
 * under way says how long is left.
 */
class FinishedEntriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->create(['role' => UserRole::Admin]);
        $this->travelTo(Carbon::parse('2026-12-02 17:28:00', 'UTC'));
    }

    public function test_a_resolved_incident_shows_when_it_was_back_online(): void
    {
        $incident = $this->outage('Website unreachable', ComponentStatus::MajorOutage, '08:58', '09:13');

        $html = $this->get('/')->assertOk()
            ->assertSee('class="entry is-b done"', false)
            ->assertSee('<i class="node"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 12.5 4 4 8-9"/></svg></i>', false)
            ->assertSee('Major outage · 15 min · <b class="ok">Resolved</b>', false)
            ->assertSee('<span class="at start" style="left:0">Unreachable</span>', false)
            ->assertSee('<span class="at done" style="left:72%">Back online</span>', false)
            ->assertSee('<span class="under dur" style="left:36%">15 min outage</span>', false)
            ->assertSee('<span class="under" style="left:72%">09:13</span>', false)
            ->assertSee('<i class="seg up" style="left:72%;width:28%"></i>', false)
            ->getContent();

        // The fix is the last dot, at the fix point, and the time no longer trails the bar.
        $this->assertMatchesRegularExpression('~class="dot done cur"\s+style="left:72%"~', $html);
        $this->assertStringNotContainsString('<span>09:13</span>', $html);
        $this->assertStringContainsString('id="incident-'.$incident->id.'"', $html);
    }

    public function test_an_open_incident_keeps_its_course_as_it_was(): void
    {
        $component = Component::create(['name' => 'Website', 'status' => ComponentStatus::MajorOutage]);
        $incident = Incident::create(['name' => 'Website unreachable', 'status' => IncidentStatus::Investigating, 'occurred_at' => now()->subMinutes(20)]);
        $incident->components()->attach($component->id, ['status' => ComponentStatus::MajorOutage->value]);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Investigating, 'message' => 'Looking.', 'created_at' => now()->subMinutes(20)]);

        $this->get('/')->assertOk()
            ->assertSee('class="entry is-b live"', false)
            ->assertSee('<i class="node"></i>', false)
            ->assertSee('class="strip when"', false)
            ->assertSee('<i class="open"></i>', false)
            ->assertSee('class="dot cur beat"', false)
            ->assertSee('<span>now</span>', false)
            ->assertDontSee('Back online')
            ->assertDontSee('class="seg up"', false)
            ->assertDontSee('<b class="ok">', false);
    }

    public function test_an_incident_reported_once_after_the_fact_runs_from_when_it_began(): void
    {
        $component = Component::create(['name' => 'API', 'status' => ComponentStatus::Operational]);
        $incident = Incident::create(['name' => 'API errors', 'status' => IncidentStatus::Resolved,
            'occurred_at' => Carbon::parse('2026-12-02 12:00:00'), 'resolved_at' => Carbon::parse('2026-12-02 13:00:00')]);
        $incident->components()->attach($component->id, ['status' => ComponentStatus::PartialOutage->value]);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Resolved, 'message' => 'Fixed.', 'created_at' => Carbon::parse('2026-12-02 13:00:00')]);

        $html = $this->get('/')->assertOk()
            ->assertSee('<span class="at start" style="left:0">Degraded</span>', false)
            ->assertSee('1 h disruption')
            ->assertSee('<i class="seg ph0" style="left:0;width:72%"></i>', false)
            ->assertSee('<span>12:00</span>', false)
            ->getContent();
        $this->assertStringNotContainsString('strip solo', $html);
    }

    public function test_the_strip_of_a_resolved_incident_ends_its_outage_at_the_fix_point(): void
    {
        $incident = $this->outage('Docs slow', ComponentStatus::PerformanceIssues, '10:00', '11:00', '10:30');
        $strip = StatusTimeline::resolvedStrip($incident->fresh(['updates']));

        $this->assertSame([0.0, 0.36, 0.72], $strip['points']);
        $this->assertSame('10:00', $strip['from']);
        $this->assertSame('11:00', $strip['fixed']);
        $this->assertFalse($strip['lead']);
        $this->assertSame(['start' => 'Slow', 'span' => '1 h'], StatusTimeline::outageWords('w', '1 h'));
    }

    public function test_maintenance_under_way_says_how_long_is_left(): void
    {
        $this->maintenance('AI services down for cooling', '10:00', '17:59');

        $this->get('/')->assertOk()
            ->assertSee('<b>Maintenance in progress · until 17:59 · <span class="when">31 min left</span></b>', false)
            ->assertSee('<span class="at start" style="left:0">Started</span>', false)
            ->assertSeeInOrder(['class="at" style="left:', '">Now</span>', 'class="under"', '>31 min left</span>'], false)
            ->assertSee('<strong>In progress</strong>', false);
    }

    public function test_time_left_counts_minutes_then_half_hours(): void
    {
        $now = Carbon::parse('2026-12-02 10:00:00');

        $this->assertSame('31 min left', StatusTimeline::timeLeft($now->copy()->addMinutes(31), $now));
        $this->assertSame('1 min left', StatusTimeline::timeLeft($now->copy()->addSeconds(20), $now));
        $this->assertSame('90 min left', StatusTimeline::timeLeft($now->copy()->addMinutes(90), $now));
        $this->assertSame('1.5 h left', StatusTimeline::timeLeft($now->copy()->addMinutes(100), $now));
        $this->assertSame('6 h left', StatusTimeline::timeLeft($now->copy()->addMinutes(359), $now));
        $this->assertSame('2 d left', StatusTimeline::timeLeft($now->copy()->addDays(2), $now));
    }

    public function test_just_started_maintenance_leaves_the_left_edge_to_now(): void
    {
        $this->maintenance('Database upgrade', '17:20', '23:00');

        $this->get('/')->assertOk()->assertSee('Maintenance in progress')->assertDontSee('class="at start"', false);
    }

    public function test_finished_maintenance_stays_on_its_day_among_the_incidents(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $work = $this->maintenance('AI services down for cooling', '10:00', '17:59', 'Affects **the chatbot**.');
        $work->components()->attach(Component::create(['name' => 'Chatbot'])->id);
        $this->outage('Later outage', ComponentStatus::MajorOutage, '12:00', '12:10');
        $this->outage('Earlier outage', ComponentStatus::MajorOutage, '08:00', '08:05');

        $html = $this->get('/')->assertOk()
            ->assertSee('class="entry is-m done" data-day="2026-12-02"', false)
            ->assertSee('Maintenance · 8 h · <b class="ok">Completed</b>', false)
            ->assertSee('Affected Chatbot')
            ->assertSee('<span class="at done" style="left:100%">Completed</span>', false)
            ->assertSee('<span class="under" style="left:50%">8 h maintenance</span>', false)
            ->assertSeeInOrder(['<li class="done">', '<strong>Completed</strong>', '<time>17:59</time>', 'The maintenance is over.', '<strong>Started</strong>', '<time>10:00</time>', 'the chatbot'], false)
            ->assertSeeInOrder(['Later outage', 'AI services down for cooling', 'Earlier outage'])
            ->assertDontSee('class="entry quiet" data-day="2026-12-02"', false)
            ->assertDontSee('Maintenance in progress')
            ->getContent();

        $this->assertStringContainsString('id="maintenance-'.$work->id.'"', $html);
    }

    public function test_a_day_with_only_finished_maintenance_is_not_quiet(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->maintenance('Database upgrade', '10:00', '12:00');

        $this->get('/')->assertOk()
            ->assertSee('Database upgrade')
            ->assertDontSee('class="log is-quiet"', false)
            ->assertDontSee('No incidents in the past');
    }

    public function test_the_log_does_not_call_a_span_with_finished_maintenance_empty(): void
    {
        Setting::put('page.incident_days', 5);
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        Incident::create(['name' => 'Router swap', 'status' => IncidentStatus::Resolved,
            'occurred_at' => now()->subDays(4), 'resolved_at' => now()->subDays(4)->addMinutes(5)]);
        $this->get('/')->assertOk()->assertSee('Nothing in the past 4 days');

        $this->maintenance('Database upgrade', '10:00', '12:00');
        $this->get('/')->assertOk()->assertSee('Database upgrade')->assertSee('Router swap')->assertDontSee('Nothing in the past');
    }

    public function test_cancelled_and_old_maintenance_stay_out_of_the_log(): void
    {
        Setting::put('page.incident_days', 5);
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->maintenance('Cancelled window', '10:00', '12:00', null, ['cancelled_at' => Carbon::parse('2026-12-01 09:00:00')]);
        Maintenance::create(['title' => 'Long ago window', 'starts_at' => now()->subDays(20), 'ends_at' => now()->subDays(20)->addHour()]);

        $this->get('/')->assertOk()->assertDontSee('Cancelled window')->assertDontSee('Long ago window');
    }

    public function test_a_pinned_incident_is_not_hidden_by_maintenance_of_the_same_number(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $work = $this->maintenance('Database upgrade', '10:00', '12:00');
        // Given, not counted on: MySQL does not start again at 1 for every test.
        $pinned = Incident::forceCreate(['id' => $work->id, 'name' => 'Pinned long ago', 'status' => IncidentStatus::Resolved, 'pinned' => true,
            'occurred_at' => now()->subDays(40), 'resolved_at' => now()->subDays(40)->addHour()]);
        $this->assertSame($pinned->id, $work->id);

        $this->get('/')->assertOk()->assertSee('Pinned long ago')->assertSee('Database upgrade');
    }

    public function test_the_state_of_maintenance_is_in_every_language(): void
    {
        foreach (['de' => ['Läuft', 'Abgeschlossen', 'Abgebrochen'], 'nl' => ['Bezig', 'Afgerond', 'Geannuleerd'], 'es' => ['En curso', 'Completado', 'Cancelado']] as $locale => $words) {
            $this->assertSame($words, [__('In progress', [], $locale), __('Completed', [], $locale), __('Cancelled', [], $locale)]);
        }

        Setting::put('page.locale', 'de');
        $this->maintenance('KI-Dienste nicht verfügbar', '10:00', '17:59');

        $this->get('/')->assertOk()
            ->assertSee('<b>Wartung läuft · bis 17:59 · <span class="when">noch 31 Min.</span></b>', false)
            ->assertSee('<strong>Läuft</strong>', false)
            ->assertSee('>Gestartet</span>', false)
            ->assertDontSee('In progress');
    }

    public function test_every_new_word_on_the_page_has_a_translation(): void
    {
        $keys = ['In progress', 'Completed', 'Cancelled', 'Back online', 'Unreachable', 'Degraded', ':duration outage',
            ':duration disruption', ':duration left', ':duration maintenance', 'The maintenance is over.',
            'Nothing ticked: the status page will not show any service as under maintenance.'];
        foreach (array_keys(Localization::LANGUAGES) as $locale) {
            $lines = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $lines, "$key is missing in $locale.json");
            }
        }
    }

    public function test_bold_in_a_message_is_not_styled_as_its_label(): void
    {
        $css = (string) file_get_contents(public_path('assets/pharos-status.css'));

        $this->assertStringContainsString('.msgs li>strong{', $css);
        $this->assertStringContainsString('.msgs li.done>strong{', $css);
        // No selector that reaches a <strong> inside the message itself.
        $this->assertDoesNotMatchRegularExpression('~\.msgs(\s+li(\.done)?)?\s+strong\b~', $css);
    }

    public function test_the_maintenance_form_says_what_no_ticked_component_means(): void
    {
        Component::create(['name' => 'Database']);

        $this->actingAs(User::firstOrFail())->get('/admin/maintenance/create')->assertOk()
            ->assertSee('<p class="help op-none">Nothing ticked: the status page will not show any service as under maintenance.</p>', false);
        $this->assertStringContainsString('.op-pick:has(input:checked)+.op-none{display:none}', (string) file_get_contents(public_path('assets/pharos-ops.css')));
    }

    /** A resolved incident on 2 December with a message at each given time, the last one resolving it. */
    private function outage(string $name, ComponentStatus $status, string $from, string $to, string ...$between): Incident
    {
        $day = '2026-12-02';
        $component = Component::create(['name' => $name.' service', 'status' => ComponentStatus::Operational]);
        $incident = Incident::create(['name' => $name, 'status' => IncidentStatus::Resolved,
            'occurred_at' => Carbon::parse("$day $from"), 'resolved_at' => Carbon::parse("$day $to")]);
        $incident->components()->attach($component->id, ['status' => $status->value]);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Investigating, 'message' => 'Not answering.', 'automatic' => true, 'created_at' => Carbon::parse("$day $from")]);
        foreach ($between as $time) {
            IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Identified, 'message' => 'Found it.', 'created_at' => Carbon::parse("$day $time")]);
        }
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Resolved, 'message' => 'Back.', 'automatic' => true, 'created_at' => Carbon::parse("$day $to")]);

        return $incident;
    }

    /** Planned work on 2 December between the given times. */
    private function maintenance(string $title, string $from, string $to, ?string $message = 'Planned work.', array $extra = []): Maintenance
    {
        return Maintenance::create($extra + [
            'title' => $title,
            'message' => $message,
            'starts_at' => Carbon::parse('2026-12-02 '.$from, 'UTC'),
            'ends_at' => Carbon::parse('2026-12-02 '.$to, 'UTC'),
            'announce_minutes' => 0,
        ]);
    }
}
