<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Models\StatusPage;
use App\Models\UptimeDay;
use App\Models\User;
use App\Services\MonthlyUptimeReport;
use App\Support\Duration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The admin's monthly report: the month as figures, time written as time with the
 * exact seconds one hover away, the services under their group with a strip of days
 * each, and a row that opens the service. The downloads keep their exact seconds.
 */
class AdminReportsPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Component $web;

    private Component $mail;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 12:00:00');
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->web = Component::create(['name' => 'Website']);
        $this->mail = Component::create(['name' => 'Mail']);
        Component::create(['name' => 'Backups']);
        // Website: three whole days, one of them with 87 minutes down. Mail: one clean day.
        UptimeDay::create(['component_id' => $this->web->id, 'day' => '2026-09-01', 'up_seconds' => 86400, 'down_seconds' => 0]);
        UptimeDay::create(['component_id' => $this->web->id, 'day' => '2026-09-02', 'up_seconds' => 86400 - 5220, 'down_seconds' => 5220]);
        UptimeDay::create(['component_id' => $this->web->id, 'day' => '2026-09-04', 'up_seconds' => 86280, 'down_seconds' => 120]);
        UptimeDay::create(['component_id' => $this->mail->id, 'day' => '2026-09-01', 'up_seconds' => 86400, 'down_seconds' => 0]);
        UptimeDay::create(['component_id' => $this->mail->id, 'day' => '2026-10-01', 'up_seconds' => 0, 'down_seconds' => 86400]);
    }

    public function test_seconds_read_as_time(): void
    {
        $this->assertSame('0', Duration::human(0));
        $this->assertSame('0', Duration::human(-5));
        $this->assertSame('< 1 min', Duration::human(59));
        $this->assertSame('34 min', Duration::human(34 * 60));
        $this->assertSame('1 h 27 min', Duration::human(5220));
        $this->assertSame('2 h', Duration::human(7200));
        $this->assertSame('3 d', Duration::human(259200));
        $this->assertSame('2 d 22 h', Duration::human(254000));
        // The visitor's wording did not change: nothing down is "none" there.
        $this->assertSame('none', MonthlyUptimeReport::downtime(0));
        $this->assertSame('1 h 12 min', MonthlyUptimeReport::downtime(4320));
    }

    public function test_the_month_is_summed_up_in_figures_that_say_something(): void
    {
        Incident::create(['name' => 'Down', 'status' => 4, 'occurred_at' => '2026-09-02 10:00:00', 'resolved_at' => '2026-09-02 11:27:00', 'visibility' => 'internal']);
        Incident::create(['name' => 'Earlier', 'status' => 4, 'occurred_at' => '2026-08-31 23:00:00', 'resolved_at' => '2026-09-01 01:00:00']);

        $notes = app(MonthlyUptimeReport::class)->adminNotes(app(MonthlyUptimeReport::class)->build('2026-09', false));

        // Measured seconds of every service together: 4 days measured, 5,340 seconds of them down.
        $this->assertSame(round((4 * 86400 - 5340) / (4 * 86400) * 100, 2), $notes['uptime']);
        $this->assertSame(5340, $notes['down_seconds']);
        $this->assertSame(2, $notes['with_data']);
        // The internal incident counts for the admin; the one that began in August does not.
        $this->assertSame(1, $notes['incidents']);

        $page = $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk();
        $page->assertSeeInOrder(['Uptime', '98.45%', 'Downtime', '1 h 29 min', 'In 1 of 3 services', 'Incidents', '1', 'Started in September', 'Measured', '4.4%', 'Of September']);
        $page->assertSee('title="5,340 seconds"', false);
        $page->assertDontSee('Of September so far');
    }

    public function test_a_month_without_measurements_has_no_uptime_to_show(): void
    {
        $notes = app(MonthlyUptimeReport::class)->adminNotes(app(MonthlyUptimeReport::class)->build('2026-08', false));

        $this->assertNull($notes['uptime']);
        $this->assertSame(0, $notes['down_seconds']);
        $this->assertSame(0, $notes['with_data']);
        $this->actingAs($this->admin)->get('/admin/reports?month=2026-08')->assertOk()->assertSeeInOrder(['No data', 'In 0 of 3 services', 'Measured', '0%']);
    }

    public function test_the_measured_share_leaves_maintenance_out_and_knows_a_month_under_way(): void
    {
        // November is 14.5 days old for three services; Website was measured for one of those days.
        UptimeDay::create(['component_id' => $this->web->id, 'day' => '2026-11-10', 'up_seconds' => 86400, 'down_seconds' => 0]);
        $reports = app(MonthlyUptimeReport::class);
        // 1 of 43.5 days is 2.298...%, cut off and not rounded up.
        $this->assertSame(2.2, $reports->adminNotes($reports->build('2026-11', false))['measured']);

        // A window over the whole month for one of them leaves two services to measure.
        $window = Maintenance::create(['title' => 'Move', 'starts_at' => '2026-11-01 00:00:00', 'ends_at' => '2026-11-30 00:00:00', 'started_at' => '2026-11-01 00:00:00']);
        $window->components()->attach($this->mail->id);
        $this->assertSame(3.4, $reports->adminNotes($reports->build('2026-11', false))['measured']);

        $this->actingAs($this->admin)->get('/admin/reports?month=2026-11')->assertOk()->assertSee('Of November so far')->assertSee('Day 15 of 30');
        $this->get('/admin/reports?month=2026-09')->assertOk()->assertDontSee('Day 15 of 30');
    }

    public function test_the_measured_share_never_rounds_a_gap_away_and_counts_no_service_double(): void
    {
        $reports = app(MonthlyUptimeReport::class);
        $row = ['id' => 1, 'uptime' => 100.0, 'up_seconds' => 2592000, 'down_seconds' => 0, 'excluded_seconds' => 0];
        $report = ['month' => '2026-09', 'elapsed_seconds' => 2592000, 'rows' => array_fill(0, 500, $row)];
        $this->assertSame(100.0, $reports->adminNotes($report)['measured']);
        // One service of 500 misses a day: 99.993% is not all of it.
        $report['rows'][0]['up_seconds'] -= 86400;
        $this->assertSame(99.9, $reports->adminNotes($report)['measured']);

        // Website was in maintenance all September: the days it was measured do not stand in for the other two services.
        Maintenance::create(['title' => 'Move', 'starts_at' => '2026-09-01 00:00:00', 'ends_at' => '2026-10-01 00:00:00', 'started_at' => '2026-09-01 00:00:00', 'completed_at' => '2026-10-01 00:00:00'])
            ->components()->attach($this->web->id);
        $this->assertSame(1.6, $reports->adminNotes($reports->build('2026-09', false))['measured']);
    }

    public function test_rows_show_time_with_the_exact_seconds_in_the_title(): void
    {
        $page = $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk();

        $heads = ['Service', 'Per day', 'Uptime', 'Down', 'Maintenance', 'Not measured'];
        preg_match_all('#<th scope="col" role="columnheader"[^>]*>(.*?)</th>#s', $page->getContent(), $found);
        $this->assertSame($heads, array_map(fn (string $head) => trim(strip_tags(preg_replace('#<span class="rr-ticks".*#s', '', $head))), $found[1]));
        // Website: 5,340 seconds down, the other 27 days of September not measured.
        $page->assertSeeInOrder(['Website', '97.94%', 'title="5,340 seconds"', '1 h 29 min', 'title="0 seconds"', 'title="2,332,800 seconds"', '27 d'], false);
        $page->assertSeeInOrder(['Backups', 'No data', 'title="2,592,000 seconds"', '30 d'], false);
        $page->assertSee('How this report is counted');
    }

    public function test_services_stand_under_their_group_and_those_without_one_come_first(): void
    {
        $email = ComponentGroup::create(['name' => 'Email', 'position' => 2]);
        $hosting = ComponentGroup::create(['name' => 'Hosting', 'position' => 1]);
        $this->web->update(['component_group_id' => $hosting->id]);
        $this->mail->update(['component_group_id' => $email->id]);
        Component::create(['name' => 'Webmail', 'component_group_id' => $email->id]);

        $html = $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk()
            ->assertSeeInOrder(['Backups', 'Hosting', '1 service', 'Website', 'Email', '2 services', 'Mail', 'Webmail'])->getContent();
        $this->assertSame(2, substr_count($html, 'class="rr-group"'));
    }

    public function test_without_groups_there_is_no_group_line(): void
    {
        $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk()->assertDontSee('rr-group', false);
    }

    public function test_a_service_says_how_many_incidents_began_in_the_month(): void
    {
        foreach (['2026-09-02', '2026-09-20', '2026-08-31'] as $day) {
            Incident::create(['name' => 'Down', 'status' => 4, 'occurred_at' => $day.' 10:00:00', 'resolved_at' => $day.' 11:00:00', 'visibility' => 'internal'])
                ->components()->attach($this->web->id, ['status' => 4]);
        }
        Incident::create(['name' => 'Slow', 'status' => 4, 'occurred_at' => '2026-09-03 10:00:00', 'resolved_at' => '2026-09-03 11:00:00'])
            ->components()->attach($this->mail->id, ['status' => 2]);

        $reports = app(MonthlyUptimeReport::class);
        $this->assertSame([2, 1, 0], array_values($reports->adminNotes($reports->build('2026-09', false))['service_incidents']));
        $page = $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk();
        $page->assertSeeInOrder(['Website', '2 incidents', 'Mail', '1 incident', 'Backups']);
        $page->assertDontSee('0 incidents');
    }

    public function test_the_colour_of_the_uptime_follows_the_worst_day_of_the_strip(): void
    {
        UptimeDay::create(['component_id' => $this->mail->id, 'day' => '2026-09-05', 'up_seconds' => 86400 - 600, 'down_seconds' => 600]);

        $html = $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk()->getContent();
        // Website lost 87 minutes in one day, Mail ten minutes, Backups was not measured.
        $this->assertSame(['rr-v rr-up bad', 'rr-v rr-up warn', 'rr-v rr-up quiet'], preg_match_all('#class="(rr-v rr-up[^"]*)"#', $html, $found) ? $found[1] : []);
    }

    public function test_the_arrows_go_one_month_back_and_forth_and_stop_at_the_ends(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/reports?month=2026-09')->assertOk()
            ->assertSee('/admin/reports?month=2026-08" aria-label="August 2026"', false)
            ->assertSee('/admin/reports?month=2026-10" aria-label="October 2026"', false);
        $this->get('/admin/reports?month=2026-11')->assertOk()->assertSee('/admin/reports?month=2026-10"', false)->assertDontSee('month=2026-12', false);
        $this->get('/admin/reports?month=2000-01')->assertOk()->assertSee('/admin/reports?month=2000-02"', false)->assertDontSee('month=1999-12', false);
    }

    public function test_a_picked_month_opens_by_itself_and_without_javascript_there_is_a_button(): void
    {
        $html = $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk()->assertSee('data-month-submit', false)->getContent();
        $this->assertMatchesRegularExpression('#<noscript>\s*<button type="submit"[^>]*>Show report</button>\s*</noscript>#', $html);
        $this->assertSame(1, substr_count($html, 'Show report'));
        $this->assertStringContainsString("hasAttribute('data-month-submit')", (string) file_get_contents(public_path('assets/pharos-month-picker.js')));
        // The visitor's page keeps its button and does not leave by itself.
        $this->get('/reports?month=2026-09')->assertOk()->assertSee('Show report')->assertDontSee('data-month-submit', false);
    }

    public function test_a_row_opens_the_service_for_who_may_edit(): void
    {
        $link = 'href="'.route('admin.components.edit', $this->web).'"';
        $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk()->assertSee($link.'>Website</a>', false)->assertSee('rr-chev', false)
            ->assertSee("querySelectorAll('.rr-row')", false);

        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach(StatusPage::default()->id, ['role' => 'viewer']);
        $this->actingAs($viewer)->get('/admin/reports?month=2026-09')->assertOk()->assertSee('Website')->assertDontSee('/edit">Website', false)->assertDontSee('<svg class="rr-chev"', false);
    }

    public function test_every_service_gets_one_cell_per_day_of_the_month(): void
    {
        $report = app(MonthlyUptimeReport::class)->build('2026-09', false);
        $days = app(MonthlyUptimeReport::class)->days($report);

        $this->assertCount(30, $days[$this->web->id]);
        $this->assertSame(['day' => '2026-09-01', 'tone' => 'ok', 'pct' => 100.0], $days[$this->web->id][0]);
        // 87 minutes down is an outage, two minutes a blip, a day without rows was not measured.
        $this->assertSame(['day' => '2026-09-02', 'tone' => 'b', 'pct' => 93.96], $days[$this->web->id][1]);
        $this->assertSame(['day' => '2026-09-03', 'tone' => 'n', 'pct' => null], $days[$this->web->id][2]);
        $this->assertSame('t', $days[$this->web->id][3]['tone']);
        // October's day stays out of September.
        $this->assertSame(['ok', 'n'], array_values(array_unique(array_column($days[$this->mail->id], 'tone'))));

        $html = $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'class="report-days"'));
        $this->assertSame(90, preg_match_all('#<i class="s-(ok|t|p|b|n)" title="\d+ Sep 2026 · [^"]+"></i>#u', $html));
        $this->assertStringContainsString('<i class="s-b" title="2 Sep 2026 · 93.96%"></i>', $html);
        $this->assertStringContainsString('<i class="s-n" title="3 Sep 2026 · Not measured"></i>', $html);
    }

    public function test_days_of_the_running_month_that_have_yet_to_come_are_not_called_unmeasured(): void
    {
        UptimeDay::create(['component_id' => $this->web->id, 'day' => '2026-11-15', 'up_seconds' => 43200, 'down_seconds' => 0]);
        $days = app(MonthlyUptimeReport::class)->days(app(MonthlyUptimeReport::class)->build('2026-11', false))[$this->web->id];

        $this->assertSame('n', $days[13]['tone']);
        $this->assertSame('ok', $days[14]['tone']);
        $this->assertSame('ahead', $days[15]['tone']);
        $this->assertSame('ahead', $days[29]['tone']);
        $this->actingAs($this->admin)->get('/admin/reports?month=2026-11')->assertOk()->assertSee('<i class="ahead" title="16 Nov 2026"></i>', false)->assertSee('Still to come');
        $this->get('/admin/reports?month=2026-09')->assertOk()->assertDontSee('Still to come');
    }

    public function test_the_downloads_keep_their_exact_seconds(): void
    {
        $csv = $this->actingAs($this->admin)->get('/admin/reports.csv?month=2026-09')->assertOk()->getContent();
        $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($csv)));

        $this->assertSame(['Service', 'Up seconds', 'Down seconds', 'Uptime %', 'Coverage %', 'Excluded maintenance seconds', 'Unobserved seconds', 'Month', 'Timezone', 'Accounting notes'], $rows[0]);
        $this->assertSame(['Website', '253860', '5340', '97.94', '10', '0', '2332800', '2026-09', 'UTC'], array_slice($rows[1], 0, 9));
        $this->assertStringStartsWith('%PDF-', $this->actingAs($this->admin)->get('/admin/reports.pdf?month=2026-09')->assertOk()->getContent());
    }

    public function test_visitors_get_neither_the_link_nor_the_seconds(): void
    {
        $this->get('/reports?month=2026-09')->assertOk()->assertSee('Website')
            ->assertDontSee('/edit">Website', false)->assertDontSee('report-days', false)->assertDontSee('Not measured');
    }
}
