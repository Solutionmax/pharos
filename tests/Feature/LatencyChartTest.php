<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Check;
use App\Models\CheckResult;
use App\Models\Component;
use App\Models\Setting;
use App\Models\User;
use App\Services\LatencyChart;
use App\Services\LatencyHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The response time chart: what LatencyHistory folds into buckets, the figures above the
 * plot, and what the two styles draw. Bars with the slow limit for the admin, a band
 * without it for the public page.
 *
 * The clock is pinned to 10:07:30 UTC, so a day ends at 10:15 and a week at 11:00.
 */
class LatencyChartTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-18 10:07:30';

    private Component $component;

    private Check $check;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->component = Component::create(['name' => 'web-03']);
        $this->check = Check::create(['component_id' => $this->component->id, 'type' => 'http', 'target' => 'https://web-03.example.net', 'interval_seconds' => 60]);
    }

    /** One measurement, $at in UTC ("2026-11-18 09:58:00") or as minutes before now. */
    private function measured(string|int $at, ?int $ms): void
    {
        $when = is_int($at) ? now()->subMinutes($at) : Carbon::parse($at, 'UTC');
        CheckResult::create(['component_id' => $this->component->id, 'ok' => $ms !== null, 'latency_ms' => $ms, 'checked_at' => $when]);
    }

    /** A check a minute from $from to $to minutes ago, every one answering in $ms. */
    private function steady(int $from, int $to, int $ms): void
    {
        $rows = [];
        for ($minute = $from; $minute >= $to; $minute--) {
            $rows[] = ['component_id' => $this->component->id, 'ok' => true, 'latency_ms' => $ms, 'checked_at' => now()->subMinutes($minute)->utc()->format('Y-m-d H:i:s')];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('check_results')->insert($chunk);
        }
    }

    /** @return array<string, mixed> */
    private function chart(string $style, mixed $range = null, ?int $limit = null): array
    {
        return app(LatencyChart::class)->build($this->component->fresh(), $style, $range, $limit);
    }

    private function partial(array $with = []): string
    {
        return view('partials.latency-chart', ['component' => $this->component->fresh()] + $with)->render();
    }

    /** @return array<string, array{0:string, 1:int, 2:int, 3:string, 4:string}> */
    public static function ranges(): array
    {
        return [
            // range, buckets, seconds per bucket, start, end (UTC)
            '24 hours' => ['24h', 288, 300, '2026-11-17 10:15:00', '2026-11-18 10:15:00'],
            '7 days' => ['7d', 168, 3600, '2026-11-11 11:00:00', '2026-11-18 11:00:00'],
            '30 days' => ['30d', 120, 21600, '2026-10-19 12:00:00', '2026-11-18 12:00:00'],
        ];
    }

    #[DataProvider('ranges')]
    public function test_every_range_has_its_own_fixed_buckets_on_round_times(string $range, int $buckets, int $step, string $start, string $end): void
    {
        $history = app(LatencyHistory::class)->for($this->component, $range);

        $this->assertSame($range, $history['range']);
        $this->assertSame($step, $history['step']);
        $this->assertCount($buckets, $history['buckets']);
        $this->assertSame($start, gmdate('Y-m-d H:i:s', $history['start']));
        $this->assertSame($end, gmdate('Y-m-d H:i:s', $history['end']));
        $this->assertSame($history['start'], $history['buckets'][0]['at']);
        $this->assertSame($history['end'] - $step, $history['buckets'][$buckets - 1]['at']);
        $this->assertSame(0, $history['checks']);
        $this->assertNull($history['average']);
        $this->assertNull($history['slowest']);
    }

    #[DataProvider('ranges')]
    public function test_a_bucket_holds_the_average_the_fastest_and_the_slowest_check_and_a_gap_is_null(string $range, int $buckets, int $step, string $start, string $end): void
    {
        $first = Carbon::parse($start, 'UTC');
        // Three checks in the first bucket, one in the third, none in the second.
        $this->measured($first->copy()->addSeconds(1)->toDateTimeString(), 100);
        $this->measured($first->copy()->addSeconds(intdiv($step, 2))->toDateTimeString(), 400);
        $this->measured($first->copy()->addSeconds($step - 1)->toDateTimeString(), 250);
        $this->measured($first->copy()->addSeconds(2 * $step)->toDateTimeString(), 90);
        // Outside the window on both sides, and a failed check without a time: none of them count.
        $this->measured($first->copy()->subSecond()->toDateTimeString(), 9000);
        $this->measured(now()->addHours(7)->toDateTimeString(), 9000);
        $this->measured($first->copy()->addSeconds(10)->toDateTimeString(), null);

        $history = app(LatencyHistory::class)->for($this->component, $range);

        $this->assertSame(['at' => $first->getTimestamp(), 'avg' => 250.0, 'min' => 100, 'max' => 400, 'sum' => 750, 'count' => 3], $history['buckets'][0]);
        $this->assertSame(['avg' => null, 'min' => null, 'max' => null, 'count' => 0], array_intersect_key($history['buckets'][1], array_flip(['avg', 'min', 'max', 'count'])));
        $this->assertSame(90.0, $history['buckets'][2]['avg']);
        $this->assertSame(4, $history['checks']);
        $this->assertSame(210.0, $history['average']);
        $this->assertSame(['ms' => 400, 'at' => $first->getTimestamp() + intdiv($step, 2)], $history['slowest']);
        $this->assertNull($history['buckets'][$buckets - 1]['avg']);
    }

    public function test_the_window_ends_on_a_round_time_in_the_display_zone(): void
    {
        // Kolkata is UTC+05:30: 10:07 UTC is 15:37 there, so its hour ends at 16:00 local, 10:30 UTC.
        Setting::put('app.timezone', 'Asia/Kolkata');

        $week = app(LatencyHistory::class)->for($this->component, '7d');
        $month = app(LatencyHistory::class)->for($this->component, '30d');

        $this->assertSame('2026-11-18 10:30:00', gmdate('Y-m-d H:i:s', $week['end']));
        // A quarter of a day there ends at 18:00 local, 12:30 UTC.
        $this->assertSame('2026-11-18 12:30:00', gmdate('Y-m-d H:i:s', $month['end']));
    }

    public function test_thirty_days_of_checks_are_read_without_loading_them_all_at_once(): void
    {
        $this->steady(43000, 0, 120);
        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            $queries += (int) str_contains($query->sql, 'check_results');
        });

        $history = app(LatencyHistory::class)->for($this->component, '30d');

        $this->assertSame(30, $queries, 'One query per day of the window, never all 43,000 rows at once');
        $this->assertGreaterThan(42000, $history['checks']);
        $this->assertSame(120.0, $history['average']);
    }

    public static function rangeInputs(): array
    {
        return [
            'a day' => ['24h', '24h'], 'a week' => ['7d', '7d'], 'a month' => ['30d', '30d'],
            'nothing' => [null, '24h'], 'empty' => ['', '24h'], 'unknown' => ['90d', '24h'], 'other case' => ['7D', '24h'],
            'a list' => [['7d'], '24h'], 'a number' => [7, '24h'], 'markup' => ['7d"><script>', '24h'],
        ];
    }

    #[DataProvider('rangeInputs')]
    public function test_only_a_known_range_is_accepted_and_anything_else_is_a_day(mixed $input, string $range): void
    {
        $this->assertSame($range, LatencyHistory::range($input));
    }

    public function test_the_range_in_the_address_chooses_the_chart_and_a_wrong_one_falls_back_to_a_day(): void
    {
        $this->measured(10, 300);
        $edit = '/admin/components/'.$this->component->id.'/edit';

        $this->actingAs($this->admin)->get($edit)->assertOk()
            ->assertSee('id="response-time"', false)
            ->assertSeeInOrder(['?range=24h#response-time" aria-current="page"', '?range=7d#response-time">7 d<', '?range=30d#response-time">30 d<'], false)
            ->assertSee('Average per 15 minutes')->assertSee('last 24 hours');
        $this->actingAs($this->admin)->get($edit.'?range=7d')->assertOk()
            ->assertSee('?range=7d#response-time" aria-current="page"', false)
            ->assertSee('Average per hour')->assertSee('last 7 days');
        $this->actingAs($this->admin)->get($edit.'?range=30d')->assertOk()
            ->assertSee('?range=30d#response-time" aria-current="page"', false)
            ->assertSee('Average per 6 hours')->assertSee('last 30 days');
        foreach (['?range=1y', '?range[]=7d', '?range=%22%3E%3Cscript%3Ealert(1)%3C/script%3E'] as $wrong) {
            $this->actingAs($this->admin)->get($edit.$wrong)->assertOk()
                ->assertSee('?range=24h#response-time" aria-current="page"', false)
                ->assertDontSee('alert(1)', false);
        }
    }

    public function test_the_figures_say_now_average_95_percent_slowest_and_time_above_the_limit(): void
    {
        // 101 buckets of five minutes at 400 ms, of which 15 (75 minutes) at 1,800 ms; one check of 2,098 ms at 09:10.
        $this->steady(499, 0, 400);
        DB::table('check_results')->where('checked_at', '>=', '2026-11-18 08:00:00')->where('checked_at', '<', '2026-11-18 09:15:00')->update(['latency_ms' => 1800]);
        DB::table('check_results')->where('checked_at', '2026-11-18 09:10:30')->update(['latency_ms' => 2098]);

        $figures = collect($this->chart(LatencyChart::BARS, '24h', 1500)['figures'])->keyBy('key');

        $this->assertSame(['Now', 'Average', '95% under', 'Slowest', 'Above the limit'], $figures->keys()->all());
        $this->assertSame(['value' => '400 ms', 'note' => '34% under the average'], Arr::except($figures['Now'], 'key'));
        // 425 checks of 400 ms, 74 of 1,800 ms and one of 2,098 ms.
        $this->assertSame(['value' => '611 ms', 'note' => 'last 24 hours'], Arr::except($figures['Average'], 'key'));
        // 15 of the 101 buckets are slow, so the value 95% of them stay under is one of those.
        $this->assertSame(['value' => '1,800 ms', 'note' => 'of the time'], Arr::except($figures['95% under'], 'key'));
        $this->assertSame(['value' => '2,098 ms', 'note' => 'at 09:10'], Arr::except($figures['Slowest'], 'key'));
        $this->assertSame(['value' => '1 h 15 m', 'note' => 'limit 1,500 ms'], Arr::except($figures['Above the limit'], 'key'));
    }

    public function test_the_figures_follow_the_range_and_leave_the_limit_out_where_there_is_none(): void
    {
        $this->steady(3000, 0, 200);
        $this->measured('2026-11-16 03:04:00', 5200);

        $week = collect($this->chart(LatencyChart::BARS, '7d')['figures'])->keyBy('key');
        $this->assertSame(['Now', 'Average', '95% under', 'Slowest'], $week->keys()->all());
        $this->assertSame('last 7 days', $week['Average']['note']);
        $this->assertSame(['value' => '5,200 ms', 'note' => 'Mon 16 Nov, 03:04'], Arr::except($week['Slowest'], 'key'));

        // Above a limit of 150 ms: the 3,001 checks of one minute, not the 51 hours on the clock they touch.
        $slow = collect($this->chart(LatencyChart::BARS, '7d', 150)['figures'])->keyBy('key');
        $this->assertSame('2 d 2 h', $slow['Above the limit']['value']);
        $this->assertSame('0 m', collect($this->chart(LatencyChart::BARS, '7d', 9000)['figures'])->keyBy('key')['Above the limit']['value']);
    }

    /** 25 slow minutes are 25 minutes on every range, not the hour or six hours they fall in. */
    public function test_time_above_the_limit_is_the_same_on_every_range(): void
    {
        $this->steady(600, 0, 300);
        DB::table('check_results')->where('checked_at', '>=', '2026-11-18 06:10:00')->where('checked_at', '<', '2026-11-18 06:35:00')->update(['latency_ms' => 2500]);

        foreach (['24h', '7d', '30d'] as $range) {
            $figures = collect($this->chart(LatencyChart::BARS, $range, 1000)['figures'])->keyBy('key');
            $this->assertSame('25 m', $figures['Above the limit']['value'], $range);
        }
    }

    public function test_a_check_that_stopped_shows_its_last_answer_with_its_time_instead_of_now(): void
    {
        $this->measured('2026-11-18 03:02:00', 480);

        $first = $this->chart(LatencyChart::BAND)['figures'][0];

        $this->assertSame(['key' => 'Last measured', 'value' => '480 ms', 'note' => 'Wed 18 Nov, 03:02'], $first);
    }

    public function test_times_are_shown_in_the_display_zone(): void
    {
        Setting::put('app.timezone', 'Europe/Madrid');
        $this->steady(120, 0, 200);
        $this->measured('2026-11-18 09:10:00', 900);

        $chart = $this->chart(LatencyChart::BAND);

        $this->assertSame('at 10:10', $chart['figures'][3]['note']);
        $this->assertSame('Europe/Madrid', $chart['data']['zone']);
        // Madrid is an hour ahead: the window ends at 11:15 there, and a label stands on every fourth hour.
        $this->assertSame(['12:00', '16:00', '20:00', '00:00', '04:00', '08:00'], array_column($chart['xTicks'], 'label'));
    }

    public function test_the_admin_chart_draws_bars_the_limit_and_amber_above_it(): void
    {
        $this->check->update(['slow_ms' => 1500]);
        $this->steady(200, 0, 400);
        DB::table('check_results')->where('checked_at', '>=', '2026-11-18 08:00:00')->where('checked_at', '<', '2026-11-18 08:30:00')->update(['latency_ms' => 1900]);

        $html = $this->actingAs($this->admin)->get('/admin/components/'.$this->component->id.'/edit')->assertOk()
            ->assertSee('assets/pharos-chart.css', false)->assertSee('assets/pharos-chart.js', false)
            ->assertSee('SLOW ABOVE 1,500 MS')
            ->assertSee('stroke-dasharray="4 4"', false)
            ->assertSeeInOrder(['Average per 15 minutes', 'Above the slow limit', 'No measurements'])
            ->assertSee('web-03 · checked every 1 minute')
            ->getContent();

        $this->assertSame(2, substr_count($html, 'class="rt-bar slow"'), 'Two quarters of an hour above the limit');
        // 08:00 to 08:30 are bars 87 and 88 of the day that began at 10:15.
        $this->assertStringContainsString('class="rt-bar slow" data-i="87"', $html);
        $this->assertStringContainsString('class="rt-bar slow" data-i="88"', $html);
        $this->assertSame(12, substr_count($html, 'class="rt-bar"'), 'The other measured quarters are plain bars');
        $this->assertStringContainsString('class="rt-bar none"', $html);
        $this->assertStringNotContainsString('rt-band', $html);
        $this->assertStringContainsString('<th scope="row">08:00 to 08:15</th><td>1,900 ms</td><td>1,900 ms</td><td>1,900 ms</td><td>Yes</td>', $html);
    }

    public function test_the_admin_chart_without_a_limit_has_no_line_no_amber_and_no_figure_for_it(): void
    {
        $this->steady(60, 0, 400);

        $html = $this->partial(['style' => LatencyChart::BARS, 'limit' => null]);

        $this->assertStringContainsString('class="rt-bar"', $html);
        foreach (['stroke-dasharray', 'rt-bar slow', 'SLOW ABOVE', 'Above the limit', 'Above the slow limit'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
    }

    public function test_the_public_chart_draws_the_band_without_the_limit_or_a_word_about_slow_limits(): void
    {
        // A limit that is no round number, so it cannot be mistaken for a line of the scale.
        $this->check->update(['slow_ms' => 1234]);
        $this->component->update(['show_latency' => true]);
        $this->steady(200, 0, 400);
        DB::table('check_results')->where('checked_at', '>=', '2026-11-18 08:00:00')->where('checked_at', '<', '2026-11-18 08:30:00')->update(['latency_ms' => 1900]);

        $page = $this->get('/')->assertOk()
            ->assertSee('assets/pharos-chart.css', false)->assertSee('assets/pharos-chart.js', false)
            ->assertSeeInOrder(['Response time', 'Last 24 hours', 'Now', 'Average', '95% under', 'Slowest', 'Fastest to slowest check'])
            ->getContent();

        $chart = substr($page, strpos($page, 'class="panel latency-chart"'));
        $chart = substr($chart, 0, strpos($chart, '</table>'));
        $this->assertStringContainsString('class="rt-band"', $chart);
        $this->assertStringContainsString('class="rt-line"', $chart);
        $this->assertStringContainsString('class="rt-end"', $chart);
        foreach (['1,234', '1234', 'slow limit', 'SLOW ABOVE', 'Slow above', 'Above the', 'limit', 'amber', 'rt-bar', 'stroke-dasharray', 'range=', 'class="seg"', 'checked every'] as $absent) {
            $this->assertStringNotContainsStringIgnoringCase($absent, $chart);
        }
        // The page refreshes itself by comparing its markup: a nonce in here would differ on every load.
        $this->assertStringNotContainsString('nonce', $chart);
        $this->assertStringNotContainsString('<script', $chart);
    }

    public function test_the_public_chart_stays_one_day_and_without_a_limit_whatever_it_is_handed(): void
    {
        $this->steady(60, 0, 400);

        $chart = $this->chart(LatencyChart::BAND, '30d', 100);

        $this->assertSame('24h', $chart['range']);
        $this->assertNull($chart['limit']);
        $this->assertArrayNotHasKey('slow', $chart['data']['text']);
        $this->assertCount(288, $chart['data']['points']);
        $this->assertSame([400, 400, 400], $chart['data']['points'][280]);
    }

    public function test_the_status_page_loads_the_chart_files_only_where_a_chart_is_shown(): void
    {
        $this->steady(60, 0, 400);

        $this->get('/')->assertOk()->assertDontSee('pharos-chart', false)->assertDontSee('latency-chart', false);
    }

    public function test_nothing_measured_keeps_the_message_and_draws_no_chart(): void
    {
        $this->measured(10, null);

        foreach ([['style' => LatencyChart::BARS, 'limit' => 1500], []] as $with) {
            $html = $this->partial($with);
            $this->assertStringContainsString('No measured response times yet.', $html);
            $this->assertStringNotContainsString('<svg', $html);
            $this->assertStringNotContainsString('rt-facts', $html);
        }
        // The admin can still look further back from an empty day.
        $this->assertStringContainsString('?range=30d#response-time', $this->partial(['style' => LatencyChart::BARS]));
    }

    public function test_a_gap_breaks_the_band_and_becomes_a_stub_between_the_bars(): void
    {
        // Measured until 09:00, nothing for 35 minutes, measured again from 09:35.
        $this->steady(200, 68, 300);
        $this->steady(32, 0, 300);

        $band = $this->chart(LatencyChart::BAND);
        $this->assertCount(2, $band['runs'], 'One path before the gap and one after it');
        $this->assertSame([], $band['dots']);
        $this->assertNull($band['data']['points'][273], 'The bucket of 09:00 is a gap');
        $this->assertSame([300, 300, 300], $band['data']['points'][272]);

        $bars = collect($this->chart(LatencyChart::BARS)['bars'])->keyBy('i');
        // Bars of 09:00 and 09:15 hold nothing; 09:30 has the checks from 09:35.
        $this->assertSame(['none', 'none', 'ok'], [$bars[91]['tone'], $bars[92]['tone'], $bars[93]['tone']]);
        $this->assertNull($bars[91]['y']);
        $rows = collect($this->chart(LatencyChart::BARS)['rows'])->keyBy('when');
        $this->assertNull($rows['09:00 to 09:15']['avg']);
        $this->assertSame('300 ms', $rows['09:30 to 09:45']['avg']);
    }

    public function test_a_single_measurement_is_a_dot_on_the_band_and_one_bar(): void
    {
        $this->measured(3, 250);

        $band = $this->chart(LatencyChart::BAND);
        $this->assertSame([], $band['runs']);
        $this->assertCount(1, $band['dots']);
        $this->assertSame($band['dots'][0]['x'], $band['end']['x']);
        $html = $this->partial();
        $this->assertSame(1, substr_count($html, 'class="rt-dot"'));
        $this->assertSame(0, substr_count($html, 'class="rt-line"'));

        $bars = array_values(array_filter($this->chart(LatencyChart::BARS)['bars'], fn (array $bar) => $bar['tone'] === 'ok'));
        $this->assertCount(1, $bars);
        $this->assertSame(95, $bars[0]['i']);
    }

    public function test_a_check_that_runs_less_often_than_a_bucket_is_long_is_one_line_without_stubs(): void
    {
        // Every ten minutes: every other bucket of five minutes is empty by design, not by failure.
        $this->check->update(['interval_seconds' => 600]);
        foreach (range(0, 30) as $i) {
            $this->measured(4 + $i * 10, 300 + $i);
        }

        $band = $this->chart(LatencyChart::BAND);
        $this->assertCount(1, $band['runs']);
        $this->assertSame([], $band['dots']);
        $this->assertNotContains(null, array_slice($band['data']['points'], 228, 58), 'Nothing between two checks is called a gap');

        // One check an hour leaves three of four quarters without a bar: none of them is a stub.
        $this->check->update(['interval_seconds' => 3600]);
        CheckResult::query()->delete();
        foreach (range(0, 10) as $i) {
            $this->measured(4 + $i * 60, 300);
        }
        $tones = array_count_values(array_column(array_filter($this->chart(LatencyChart::BARS)['bars'], fn (array $bar) => $bar['i'] >= 55), 'tone'));
        $this->assertSame(['ok' => 11], $tones);
    }

    public function test_the_limit_line_stays_inside_the_plot_however_far_it_is_above_the_answers(): void
    {
        $this->steady(60, 0, 40);

        $chart = $this->chart(LatencyChart::BARS, '24h', 9999);

        $this->assertGreaterThan(0, $chart['limit']['y']);
        $this->assertLessThan(100, $chart['limit']['y']);
        $this->assertGreaterThanOrEqual(9999, $chart['data']['top']);
        // A bar of 40 ms on that scale is still a bar.
        $this->assertSame(99.0, collect($chart['bars'])->firstWhere('tone', 'ok')['y']);
        $this->assertSame('0', $chart['yTicks'][0]['label']);
        $this->assertSame(number_format($chart['data']['top']), end($chart['yTicks'])['label']);
    }

    public function test_every_bar_above_the_limit_is_amber_and_the_whole_time_counts(): void
    {
        // From 08:45: six quarters of an hour, 83 checks of one minute.
        $this->steady(82, 0, 3000);

        $chart = $this->chart(LatencyChart::BARS, '24h', 1500);

        $this->assertSame(['slow' => 6], array_count_values(array_column(array_filter($chart['bars'], fn (array $bar) => $bar['tone'] !== 'none'), 'tone')));
        $this->assertSame('1 h 23 m', collect($chart['figures'])->firstWhere('key', 'Above the limit')['value']);
        $this->assertSame([3000, 3000, 3000, 1], $chart['data']['points'][95]);
    }

    public function test_very_large_answers_get_a_scale_with_round_numbers_and_stay_inside_it(): void
    {
        $this->steady(30, 0, 250);
        $this->measured(12, 4000000);

        foreach ([LatencyChart::BAND, LatencyChart::BARS] as $style) {
            $chart = $this->chart($style);
            $top = $chart['data']['top'];
            $this->assertGreaterThanOrEqual($style === LatencyChart::BAND ? 4000000 : 250, $top);
            $this->assertLessThanOrEqual(6, count($chart['yTicks']) - 1);
            $this->assertGreaterThanOrEqual(3, count($chart['yTicks']) - 1);
            foreach ($chart['yTicks'] as $tick) {
                $this->assertGreaterThanOrEqual(0, $tick['y']);
                $this->assertLessThanOrEqual(100, $tick['y']);
            }
        }
        $this->assertStringContainsString('4,000,000 ms', $this->partial());
        $this->assertDoesNotMatchRegularExpression('/[MLZ ,](-\d|\d{5,})/', implode(' ', array_merge(...array_map('array_values', $this->chart(LatencyChart::BAND)['runs']))), 'No point of the band leaves its 1000 by 200 frame');
    }

    public function test_the_chart_reads_without_a_script_and_carries_what_the_readout_needs(): void
    {
        $this->steady(30, 0, 250);

        $html = $this->partial(['style' => LatencyChart::BARS, 'limit' => 200]);
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new \DOMXPath($document);

        $svg = $xpath->query('//svg[@role="img"]')->item(0);
        $this->assertSame('web-03, last 24 hours. Response time in milliseconds. Gaps mean no measurements.', $svg->getAttribute('aria-label'));
        $this->assertSame('0', $svg->getAttribute('tabindex'));
        $this->assertGreaterThan(3, $xpath->query('//svg/text[contains(@class, "rt-tick")]')->length, 'Tick labels are real text in the picture');
        $this->assertSame(5, $xpath->query('//dl/div[@class="rt-fact"]')->length);
        $this->assertSame(3, $xpath->query('//div[@class="rt-key"]/span')->length);
        $this->assertSame(96, $xpath->query('//table/tbody/tr')->length, 'One row per bar for a screen reader');

        $data = json_decode($xpath->query('//div[@class="rt-plot"]')->item(0)->getAttribute('data-chart'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(900, $data['step']);
        $this->assertTrue($data['span']);
        $this->assertCount(96, $data['points']);
        $this->assertSame([250, 250, 250, 1], $data['points'][94]);
        $this->assertSame(['none', 'range', 'to', 'slow'], array_keys($data['text']));
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString(' style=', $html);
    }
}
