<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Component;
use App\Models\Incident;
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
 * exact seconds one hover away, a strip of days per service, and the name of a
 * service leading to its edit screen. The downloads keep their exact seconds.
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
        $page->assertSeeInOrder(['Uptime', '98.45%', 'Downtime', '1 h 29 min', 'Services', '3', '2 with data', 'Incidents', '1', 'Started in September 2026']);
        $page->assertSee('title="5,340 seconds"', false);
        // The picker already names the month: no tile repeats it.
        $page->assertDontSee('Services with data');
    }

    public function test_a_month_without_measurements_has_no_uptime_to_show(): void
    {
        $notes = app(MonthlyUptimeReport::class)->adminNotes(app(MonthlyUptimeReport::class)->build('2026-08', false));

        $this->assertNull($notes['uptime']);
        $this->assertSame(0, $notes['down_seconds']);
        $this->assertSame(0, $notes['with_data']);
        $this->actingAs($this->admin)->get('/admin/reports?month=2026-08')->assertOk()->assertSee('0 with data');
    }

    public function test_rows_show_time_with_the_exact_seconds_in_the_title(): void
    {
        $page = $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk();

        foreach (['Up', 'Down', 'Maintenance', 'Not measured', 'Per day', 'Coverage'] as $head) {
            $page->assertSee('<th scope="col">'.$head.'</th>', false);
        }
        $page->assertDontSee('Up seconds')->assertDontSee('Down seconds')->assertDontSee('Excluded maintenance seconds')->assertDontSee('Unobserved seconds');
        // Website: 253,860 seconds up, 5,340 down, the other 27 days of September not measured.
        $page->assertSeeInOrder(['Website', '97.94%', '10.00%', 'title="253,860 seconds">2 d 22 h<', 'title="5,340 seconds">1 h 29 min<', 'title="0 seconds">0<', 'title="2,332,800 seconds">27 d<'], false);
        $page->assertSeeInOrder(['Backups', 'No data', 'title="2,592,000 seconds">30 d<'], false);
        $page->assertSee('How to read this report');
    }

    public function test_the_name_of_a_service_opens_its_edit_screen_for_who_may_edit(): void
    {
        $link = 'href="'.route('admin.components.edit', $this->web).'"';
        $this->actingAs($this->admin)->get('/admin/reports?month=2026-09')->assertOk()->assertSee($link.'>Website</a>', false);

        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach(StatusPage::default()->id, ['role' => 'viewer']);
        $this->actingAs($viewer)->get('/admin/reports?month=2026-09')->assertOk()->assertSee('Website')->assertDontSee('/edit">Website', false);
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
        $this->actingAs($this->admin)->get('/admin/reports?month=2026-11')->assertOk()->assertSee('<i class="ahead" title="16 Nov 2026"></i>', false);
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
