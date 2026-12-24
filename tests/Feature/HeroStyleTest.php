<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Models\Check;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\Setting;
use App\Models\User;
use App\Services\HeroStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The headline styles of Appearance › Layout: Classic, Line, Horizon and Core, each in the
 * three states a page can be in, the fallback to Classic where a style has nothing to draw,
 * the example states of the preview, and the 30 second refresh that must not see the clock.
 *
 * The clock is pinned to 10:07:30 UTC on a Monday.
 */
class HeroStyleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private ComponentGroup $hosting;

    private Component $web;

    private Component $mail;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:07:30', 'UTC'));
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->hosting = ComponentGroup::create(['name' => 'Shared hosting', 'position' => 1]);
        $email = ComponentGroup::create(['name' => 'Email', 'position' => 2]);
        $this->web = Component::create(['name' => 'web-03', 'component_group_id' => $this->hosting->id, 'status' => ComponentStatus::Operational]);
        Component::create(['name' => 'web-04', 'component_group_id' => $this->hosting->id, 'status' => ComponentStatus::Operational]);
        $this->mail = Component::create(['name' => 'Outbound queue', 'component_group_id' => $email->id, 'status' => ComponentStatus::Operational]);
    }

    private function style(string $style): void
    {
        Setting::put(HeroStyle::KEY, $style);
    }

    private function outage(int $minutesAgo, ?int $resolvedMinutesAgo = null): Incident
    {
        $incident = Incident::create([
            'name' => 'Outbound email delayed',
            'status' => $resolvedMinutesAgo === null ? IncidentStatus::Investigating : IncidentStatus::Resolved,
            'occurred_at' => now()->subMinutes($minutesAgo),
            'resolved_at' => $resolvedMinutesAgo === null ? null : now()->subMinutes($resolvedMinutesAgo),
        ]);
        $incident->components()->attach($this->mail->id, ['status' => ComponentStatus::PartialOutage->value]);
        if ($resolvedMinutesAgo === null) {
            $this->mail->update(['status' => ComponentStatus::PartialOutage]);
            IncidentUpdate::create(['incident_id' => $incident->id, 'status' => IncidentStatus::Investigating, 'message' => 'The queue is draining.', 'created_at' => now()->subMinutes(3)]);
        }

        return $incident;
    }

    private function planned(string $title, int $daysAhead): Maintenance
    {
        return Maintenance::create(['title' => $title, 'starts_at' => now()->addDays($daysAhead)->setTime(2, 0), 'ends_at' => now()->addDays($daysAhead)->setTime(4, 0)]);
    }

    /** A check a minute on web-03 for the past 24 hours, answering in $ms. */
    private function measured(int $ms): void
    {
        $this->web->update(['show_latency' => true]);
        Check::create(['component_id' => $this->web->id, 'type' => 'http', 'target' => 'https://web-03.example.net', 'interval_seconds' => 60]);
        $rows = [];
        for ($minute = 24 * 60; $minute >= 1; $minute--) {
            $rows[] = ['component_id' => $this->web->id, 'ok' => true, 'latency_ms' => $ms, 'checked_at' => now()->subMinutes($minute)->utc()->format('Y-m-d H:i:s')];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('check_results')->insert($chunk);
        }
    }

    /** The headline section of the public page. */
    private function hero(string $html): string
    {
        $this->assertSame(1, preg_match('/<section class="now[^"]*".*?<\/section>/s', $html, $match), 'the page has a headline');

        return $match[0];
    }

    public function test_the_layout_screen_offers_four_styles_and_saves_the_choice(): void
    {
        $this->actingAs($this->admin)->get('/admin/status-page')->assertOk()
            ->assertSee('Headline style')
            ->assertSeeInOrder(['Classic', 'Line', 'Horizon', 'Core'])
            ->assertSee('name="hero" value="classic" checked', false)
            // No service shows its response time yet: Horizon says what it needs.
            ->assertSee('Needs response time on a service');

        // As the form sends it: every group ticked, or saving hides them.
        $form = ['theme' => 'system', 'incident_days' => 5, 'modules' => ['page.show_overall' => 1], 'groups' => ComponentGroup::pluck('id')->mapWithKeys(fn ($id) => [$id => 1])->all()];
        $this->put('/admin/status-page', $form + ['hero' => 'core'])->assertRedirect();
        $this->assertSame('core', HeroStyle::current());

        $this->measured(180);
        $this->get('/admin/status-page')->assertSee('name="hero" value="core" checked', false)->assertDontSee('Needs response time on a service');

        $this->put('/admin/status-page', $form + ['hero' => 'teller'])->assertSessionHasErrors('hero');
        $this->assertSame('core', HeroStyle::current());
    }

    public function test_classic_is_the_default_and_renders_as_before(): void
    {
        Setting::put('checks.last_run_at', now()->toIso8601String());
        $hero = $this->hero($this->get('/')->assertOk()->getContent());

        $this->assertStringStartsWith('<section class="now is-ok" data-live-key="overall"', $hero);
        $this->assertStringContainsString('All systems operational', $hero);
        $this->assertStringContainsString('Checked at', $hero);
    }

    public function test_line_shows_the_past_twelve_hours_and_the_planned_work_after_now(): void
    {
        $this->style(HeroStyle::LINE);
        $this->outage(180, 150);
        $this->planned('Storage upgrade on web-03 and web-04', 2);

        $hero = $this->hero($this->get('/')->assertOk()->getContent());

        $this->assertStringContainsString('class="now is-ok hero-line"', $hero);
        $this->assertStringContainsString('Past 12 hours', $hero);
        $this->assertStringContainsString('Now, 10:07', $hero);
        // The incident of three hours ago colours its half hour: 75% to 79.17% of the line.
        $this->assertStringContainsString('class="line seg is-p" style="left:75%;width:4.17%"', $hero);
        $this->assertStringContainsString('style="--past:78%"', $hero);
        $this->assertStringContainsString('Pinned, in 2 days', $hero);
        $this->assertStringContainsString('Storage upgrade on web-03 and web-04', $hero);
        $this->assertStringContainsString('Wed 16 Dec, 02:00 to 04:00', $hero);
        $this->assertStringNotContainsString('Checked at', $hero);
    }

    public function test_line_during_an_incident_and_during_maintenance(): void
    {
        $this->style(HeroStyle::LINE);
        $incident = $this->outage(133);

        $hero = $this->hero($this->get('/')->getContent());
        $this->assertStringContainsString('hero-line', $hero);
        $this->assertStringContainsString('Outbound email delayed', $hero);
        $this->assertStringContainsString('<span class="start near" style="left:81.53%"><em>07:54</em></span>', $hero);
        $this->assertStringContainsString('The queue is draining.', $hero);

        $incident->update(['status' => IncidentStatus::Resolved, 'resolved_at' => now()->subMinute()]);
        $this->mail->update(['status' => ComponentStatus::Operational]);
        $work = Maintenance::create(['title' => 'Storage upgrade', 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay()->setTime(23, 59)]);
        $work->components()->attach($this->web->id, ['previous_status' => 1, 'applied_status' => 5]);

        $hero = $this->hero($this->get('/')->getContent());
        $this->assertStringContainsString('Storage upgrade', $hero);
        $this->assertStringContainsString('Started 09:07', $hero);
        $this->assertStringContainsString('Ends Tue 15 Dec, 23:59', $hero);
        $this->assertStringContainsString('future ends-only', $hero);
    }

    /** The window is read from storage in UTC: in a zone behind UTC an incident of three hours ago is on the line. */
    public function test_line_finds_recent_incidents_in_a_zone_behind_utc(): void
    {
        Setting::put('app.timezone', 'America/New_York');
        $this->style(HeroStyle::LINE);
        $this->outage(180, 150);

        $hero = $this->hero($this->get('/')->getContent());

        $this->assertStringContainsString('class="line seg is-p" style="left:75%;width:4.17%"', $hero);
        $this->assertStringContainsString('Now, 05:07', $hero);
    }

    public function test_horizon_needs_a_measured_response_time_and_falls_back_to_classic(): void
    {
        $this->style(HeroStyle::HORIZON);
        $this->assertStringStartsWith('<section class="now is-ok" data-live-key', $this->hero($this->get('/')->getContent()));

        $this->measured(180);
        $hero = $this->hero($this->get('/')->getContent());

        $this->assertStringContainsString('hero-horizon', $hero);
        $this->assertStringContainsString('Response time of web-03, past 24 hours', $hero);
        $this->assertStringContainsString('Now, 180 ms', $hero);
        $this->assertMatchesRegularExpression('/<path class="line" d="M0,[\d.]+ Q/', $hero);
        $this->assertStringNotContainsString('class="hot', $hero);
    }

    public function test_horizon_colours_the_line_from_the_start_of_an_incident(): void
    {
        $this->style(HeroStyle::HORIZON);
        $this->measured(180);
        $this->outage(133);

        $hero = $this->hero($this->get('/')->getContent());

        $this->assertStringContainsString('class="hot is-p"', $hero);
        $this->assertStringContainsString('<span class="f-start is-p"><em>07:54</em></span>', $hero);
        $this->assertStringContainsString('Since 07:54', $hero);
    }

    public function test_core_puts_every_service_on_its_own_line_with_its_state(): void
    {
        $this->style(HeroStyle::CORE);
        $this->outage(133);
        $this->planned('Mail server maintenance', 3);

        $hero = $this->hero($this->get('/')->getContent());

        $this->assertStringContainsString('hero-core', $hero);
        $this->assertStringContainsString('<li class="node is-ok"><i class="dot"></i><div><b>Shared hosting</b><small>2 services</small></div><span class="st">Operational</span></li>', $hero);
        $this->assertStringContainsString('<b>Email</b><small>Outbound queue, since 07:54</small></div><span class="st">Partial outage</span>', $hero);
        $this->assertStringContainsString('node is-p hit', $hero);
        $this->assertStringContainsString('Mail server maintenance', $hero);
        $this->assertStringContainsString('Pinned, in 3 days', $hero);
    }

    public function test_with_the_services_list_switched_off_no_headline_names_a_service(): void
    {
        Setting::put('page.show_services', '0');
        $this->measured(180);

        // Core is the list of services: it gives way to the classic headline.
        $this->style(HeroStyle::CORE);
        $html = $this->get('/')->getContent();
        $this->assertStringStartsWith('<section class="now is-ok" data-live-key', $this->hero($html));
        $this->assertStringNotContainsString('Shared hosting', $html);
        $this->assertStringNotContainsString('id="service-', $html);

        // Horizon keeps its line, without the name of the service it measures.
        $this->style(HeroStyle::HORIZON);
        $hero = $this->hero($this->get('/')->getContent());
        $this->assertStringContainsString('hero-horizon', $hero);
        $this->assertStringContainsString('Response time, past 24 hours', $hero);
        $this->assertStringNotContainsString('web-03', $hero);
    }

    public function test_the_preview_shows_an_example_incident_and_example_maintenance_without_saving_them(): void
    {
        $query = 'm[page.show_overall]=1&m[page.show_services]=1&m[page.show_incidents]=1&theme=system&days=5';
        $this->actingAs($this->admin);

        foreach (['line', 'horizon', 'core', 'classic'] as $style) {
            $html = $this->get('/admin/status-page/preview?'.$query.'&hero='.$style.'&state=incident')->assertOk()->getContent();
            $hero = $this->hero($html);
            $this->assertStringContainsString('Example: email is delayed', $hero, $style);
            $this->assertStringContainsString('Example: the queue is draining.', $hero, $style);
            // Only the headline pretends: the log below holds what really happened.
            $this->assertStringNotContainsString('Ongoing', $html, $style);
        }

        $hero = $this->hero($this->get('/admin/status-page/preview?'.$query.'&hero=core&state=maintenance')->getContent());
        $this->assertStringContainsString('Example: storage upgrade, short pause possible', $hero);
        $this->assertStringContainsString('Under maintenance', $hero);

        $hero = $this->hero($this->get('/admin/status-page/preview?'.$query.'&hero=line&state=maintenance')->getContent());
        $this->assertStringContainsString('Started 08:32', $hero);

        $this->assertSame(0, Incident::count());
        $this->assertSame(0, Maintenance::count());
        $this->assertSame(ComponentStatus::Operational, $this->web->fresh()->status);
        // The preview never changes what the page shows.
        $this->assertSame(HeroStyle::CLASSIC, HeroStyle::current());
    }

    /**
     * The status page swaps in a fresh copy of itself when its markup changed, ignoring .when
     * parts (pharos-v06.js). A minute later, with nothing new, every style must compare equal,
     * or the page would swap itself every 30 seconds.
     */
    public function test_a_minute_later_nothing_but_the_clock_parts_differ(): void
    {
        $this->measured(180);
        $this->planned('Storage upgrade', 2);
        $this->outage(600, 560);

        foreach ([HeroStyle::LINE, HeroStyle::HORIZON, HeroStyle::CORE] as $style) {
            $this->style($style);
            Carbon::setTestNow(Carbon::parse('2026-12-14 10:07:30', 'UTC'));
            $before = $this->withoutClock($this->get('/')->getContent());
            Carbon::setTestNow(Carbon::parse('2026-12-14 10:08:30', 'UTC'));
            $after = $this->withoutClock($this->get('/')->getContent());

            $this->assertStringContainsString('hero-'.$style, $before);
            $this->assertSame($before, $after, $style);
        }
    }

    /** The style cards share the admin with every other screen: a loose .opt there kept them on one line, under the preview. */
    public function test_no_admin_stylesheet_reaches_the_style_cards(): void
    {
        foreach (glob(public_path('assets/pharos-*.css')) ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression('/(?:^|[{},])\s*\.opts?\s*[{,:]/m', (string) file_get_contents($file), basename($file));
        }
    }

    /** The live region as pharos-v06.js compares it: without the parts marked .when. */
    private function withoutClock(string $html): string
    {
        libxml_use_internal_errors(true);
        $dom = new \DOMDocument;
        $dom->loadHTML($html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);
        foreach (iterator_to_array($xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " when ")]')) as $node) {
            $node->parentNode?->removeChild($node);
        }
        $live = $xpath->query('//*[@id="pharos-live"]')->item(0);

        return $dom->saveHTML($live);
    }

    /** "Checked at" was the time the page was drawn, so it kept running when nothing was checked any more. */
    public function test_checked_at_is_when_the_checks_last_ran(): void
    {
        $facts = fn () => trim(strip_tags((string) preg_replace('/^.*?<p class="facts">(.*?)<\/p>.*$/s', '$1', (string) $this->get('/')->assertOk()->getContent())));

        Setting::put('checks.last_run_at', now()->subMinute()->toIso8601String());
        $this->assertStringContainsString('Checked at '.now()->subMinute()->format('H:i').'.', $facts());

        Setting::put('checks.last_run_at', now()->subDays(3)->toIso8601String());
        $this->assertStringContainsString('Checked at '.now()->subDays(3)->format('j M H:i').'.', $facts());

        Setting::query()->where('key', 'checks.last_run_at')->delete();
        Cache::flush();
        Cache::memo()->flush();
        $this->assertStringNotContainsString('Checked at', $facts());
    }
}
