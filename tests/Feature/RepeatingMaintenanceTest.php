<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\UserRole;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\Component;
use App\Models\Maintenance;
use App\Models\MaintenanceNotification;
use App\Models\MaintenanceSeries;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\MaintenanceScheduler;
use App\Services\PageContext;
use App\Services\PageDeletion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Maintenance that repeats: the rule, the scheduler, the admin and what a visitor sees of it. */
class RepeatingMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private Component $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-22 08:00:00', 'UTC'));
        Setting::put('app.timezone', 'Europe/Madrid');
        $this->web = Component::create(['name' => 'web-03']);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    }

    /* ---------- the rule ---------- */

    public function test_weeks_and_months_give_the_expected_days(): void
    {
        $this->assertSame(['2026-12-23', '2026-12-30', '2027-01-06', '2027-01-13'], $this->days(['frequency' => 'week', 'every' => 1]));
        $this->assertSame(['2026-12-23', '2027-01-06', '2027-01-20', '2027-02-03'], $this->days(['frequency' => 'week', 'every' => 2]));
        $this->assertSame(['2026-12-23', '2027-01-20', '2027-02-17', '2027-03-17'], $this->days(['frequency' => 'week', 'every' => 4]));
        $this->assertSame(['2026-12-23', '2027-01-23', '2027-02-23', '2027-03-23'], $this->days(['frequency' => 'month', 'month_day' => 'day']));
        // The fourth Wednesday, and the last one, which is the fifth in December and March.
        $this->assertSame(['2026-12-23', '2027-01-27', '2027-02-24', '2027-03-24'], $this->days(['frequency' => 'month', 'month_day' => 'nth']));
        $this->assertSame(['2026-12-30', '2027-01-27', '2027-02-24', '2027-03-31'], $this->days(['frequency' => 'month', 'month_day' => 'last'], '2026-12-30'));
        $this->assertSame(['2026-12-23', '2026-12-30'], $this->days(['frequency' => 'week', 'every' => 1, 'until' => '2027-01-05']));
    }

    public function test_a_month_without_that_day_uses_its_last_day_and_the_next_one_goes_back(): void
    {
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'],
            $this->days(['frequency' => 'month', 'month_day' => 'day'], '2027-01-31', 5));
    }

    public function test_the_clock_time_stays_the_same_when_summer_time_starts_and_ends(): void
    {
        $spring = $this->rule(['frequency' => 'week', 'every' => 1], '2027-03-24', '22:00', '23:30');
        $this->assertSame(['2027-03-24T22:00:00+01:00', '2027-03-31T22:00:00+02:00'], $this->starts($spring));
        $this->assertSame('2027-03-31T23:30:00+02:00', $spring->after('2027-03-24', 1)[0]['end']->toIso8601String());

        $autumn = $this->rule(['frequency' => 'month', 'month_day' => 'day'], '2027-10-15', '22:00', '23:30');
        $this->assertSame(['2027-10-15T22:00:00+02:00', '2027-11-15T22:00:00+01:00'], $this->starts($autumn));
    }

    public function test_an_hour_that_does_not_exist_moves_on_and_never_ends_before_it_starts(): void
    {
        // On 28 March 2027 the clock in Madrid goes from 02:00 to 03:00.
        $this->travelTo(Carbon::parse('2027-03-01 08:00:00', 'UTC'));
        $long = $this->rule(['frequency' => 'week', 'every' => 1], '2027-03-21', '02:00', '04:00')->after('2027-03-21', 1)[0];
        $this->assertSame(['2027-03-28', '03:00', '04:00'], [$long['date'], $long['start']->format('H:i'), $long['end']->format('H:i')]);

        $short = $this->rule(['frequency' => 'week', 'every' => 1], '2027-03-21', '02:30', '03:00')->after('2027-03-21', 1)[0];
        $this->assertSame(30.0, $short['start']->diffInMinutes($short['end']));
    }

    /* ---------- scheduling and the scheduler ---------- */

    public function test_a_window_repeats_only_when_asked(): void
    {
        $this->post('/admin/maintenance', $this->form())->assertRedirect('/admin/maintenance');
        $this->post('/admin/maintenance', $this->form(['repeat' => 'no', 'every' => 1, 'month_day' => 'day', 'stop' => 'never', 'until' => '']))->assertSessionHasNoErrors();

        $this->assertSame(0, MaintenanceSeries::count());
        $this->travelTo(Carbon::parse('2026-12-23 09:00:00', 'UTC'));
        $this->scheduler();
        $this->assertSame(2, Maintenance::count());
    }

    public function test_the_next_window_is_an_ordinary_one_made_when_the_last_is_over(): void
    {
        $this->weekly();
        $first = Maintenance::sole();
        $this->assertSame('2026-12-23T02:00:00+01:00', $first->starts_at->toIso8601String());

        $this->travelTo(Carbon::parse('2026-12-23 01:30:00', 'UTC'));
        $this->scheduler();
        $this->assertSame(ComponentStatus::UnderMaintenance, $this->web->fresh()->status);
        $this->assertSame(1, Maintenance::count());

        $this->travelTo(Carbon::parse('2026-12-23 03:01:00', 'UTC'));
        $this->scheduler();
        $this->scheduler();

        $this->assertSame(ComponentStatus::Operational, $this->web->fresh()->status);
        $this->assertSame('completed', $first->fresh()->state());
        $next = $this->open();
        $this->assertSame('2026-12-30T02:00:00+01:00', $next->starts_at->toIso8601String());
        $this->assertSame('2026-12-30T04:00:00+01:00', $next->ends_at->toIso8601String());
        $this->assertSame([$first->title, $first->message, 1440], [$next->title, $next->message, $next->announce_minutes]);
        $this->assertSame([$this->web->id], $next->components->modelKeys());
        $this->get('/admin/maintenance')->assertOk()->assertSee('Completed');
    }

    public function test_two_runs_at_the_same_time_make_one_window(): void
    {
        // A week of notice: the second run finds the new window open and its own turn already there.
        $this->weekly(['announce_minutes' => 10080]);
        $this->travelTo(Carbon::parse('2026-12-23 03:01:00', 'UTC'));
        $scheduler = app(MaintenanceScheduler::class);
        $scheduler->complete(Maintenance::sole());
        [$one, $other] = [MaintenanceSeries::sole(), MaintenanceSeries::sole()];

        $this->assertNotNull($scheduler->plan($one));
        $this->assertNull($scheduler->plan($other));
        $this->assertSame(2, Maintenance::count());
    }

    public function test_a_scheduler_that_was_down_for_weeks_plans_only_the_next_window_and_announces_nothing_old(): void
    {
        $this->subscriber();
        WebhookEndpoint::create(['label' => 'All', 'url' => 'https://203.0.113.10/a', 'format' => 'generic', 'enabled' => true]);
        $this->weekly();

        $this->travelTo(Carbon::parse('2027-02-04 08:00:00', 'UTC'));
        $this->scheduler();
        $this->scheduler();

        $this->assertSame(2, Maintenance::count());
        $this->assertSame('2027-02-10', $this->open()->starts_at->format('Y-m-d'));
        $this->assertSame(0, MaintenanceNotification::count());
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_every_window_is_announced_once_with_its_own_lead_time(): void
    {
        $this->subscriber();
        WebhookEndpoint::create(['label' => 'All', 'url' => 'https://203.0.113.10/a', 'format' => 'generic', 'enabled' => true]);
        $this->weekly();

        foreach (['2026-12-22 08:01', '2026-12-22 08:02', '2026-12-23 03:01', '2026-12-28 08:00', '2026-12-29 01:01', '2026-12-29 01:02'] as $moment) {
            $this->travelTo(Carbon::parse($moment, 'UTC'));
            $this->scheduler();
        }

        $this->assertSame(Maintenance::orderBy('id')->pluck('id')->all(), MaintenanceNotification::orderBy('id')->pluck('maintenance_id')->all());
        $this->assertSame(2, WebhookDelivery::get()->filter(fn ($d) => $d->payload['event'] === 'maintenance.scheduled')->count());
    }

    public function test_a_week_of_notice_on_a_weekly_window_is_given_while_the_last_one_still_runs(): void
    {
        $this->subscriber();
        $this->weekly(['announce_minutes' => 10080]);

        $this->travelTo(Carbon::parse('2026-12-23 01:00:00', 'UTC'));
        $this->scheduler();

        $next = Maintenance::latest('starts_at')->first();
        $this->assertSame('2026-12-30', $next->starts_at->format('Y-m-d'));
        $this->assertNotNull($next->announced_at);
        $this->assertSame(2, Maintenance::count());
    }

    public function test_after_the_last_day_nothing_is_planned_and_nothing_is_left_behind(): void
    {
        $this->weekly(['stop' => 'date', 'until' => '2026-12-29']);
        $this->assertFalse($this->open()->repeats());

        $this->travelTo(Carbon::parse('2026-12-23 03:01:00', 'UTC'));
        $this->scheduler();

        $this->assertSame(1, Maintenance::count());
        $this->assertSame(0, MaintenanceSeries::count());
        $this->get('/admin/maintenance')->assertOk()->assertSee('Weekly patch round')->assertSee('Completed');
    }

    public function test_an_archived_page_stands_still_and_a_removed_page_takes_its_series_along(): void
    {
        $other = StatusPage::create(['name' => 'Other', 'slug' => 'other', 'is_published' => true]);
        $this->post('/admin/pages/'.$other->id.'/maintenance', $this->form(['repeat' => 'week', 'every' => 1, 'components' => []]))->assertSessionHasNoErrors();
        $other->forceFill(['archived_at' => now()])->save();
        $this->travelTo(Carbon::parse('2026-12-24 08:00:00', 'UTC'));
        $this->scheduler();
        $this->assertSame(1, Maintenance::withoutGlobalScopes()->count());

        app(PageDeletion::class)->delete($other);
        $this->assertSame(0, DB::table('maintenance_series')->count());
        $this->assertSame(0, DB::table('maintenances')->count());
    }

    /* ---------- skip, put back, stop ---------- */

    public function test_a_skipped_window_does_not_come_back_and_the_next_one_is_ready_at_once(): void
    {
        WebhookEndpoint::create(['label' => 'All', 'url' => 'https://203.0.113.10/a', 'format' => 'generic', 'enabled' => true]);
        $this->weekly();
        $this->scheduler();
        $skipped = $this->open();
        $this->post('/admin/maintenance/'.$skipped->id.'/cancel')->assertRedirect('/admin/maintenance');

        $this->assertNotNull($skipped->fresh()->cancelled_at);
        $this->assertSame('2026-12-30', $this->open()->starts_at->format('Y-m-d'));
        $this->assertSame(['maintenance.scheduled', 'maintenance.cancelled'], WebhookDelivery::orderBy('id')->get()->map(fn ($d) => $d->payload['event'])->all());

        $this->travelTo(Carbon::parse('2026-12-23 01:30:00', 'UTC'));
        $this->scheduler();
        $this->assertSame(ComponentStatus::Operational, $this->web->fresh()->status);
        $this->assertSame(2, Maintenance::count());
    }

    public function test_the_list_shows_one_card_with_what_follows_and_what_was_skipped(): void
    {
        $this->weekly();
        $this->get('/admin/maintenance')->assertOk()->assertSee('Every week')->assertSee('Skip this one')->assertSee('Stop repeating')
            ->assertSeeInOrder(['Then', '30 Dec', '6 Jan', '13 Jan', 'and every Wednesday after that'])
            ->assertSee('Skip Wed 23 Dec?')->assertSee('The next one is Wed 30 Dec, 02:00.')->assertDontSee('Put it back');

        $this->post('/admin/maintenance/'.$this->open()->id.'/cancel');
        $html = $this->get('/admin/maintenance')->assertSeeInOrder(['Wed 30 Dec, 02:00', 'Wed 23 Dec', 'skipped', 'Put it back', 'Then', '6 Jan', '13 Jan', '20 Jan'])
            ->assertSee('No past maintenance yet.')->getContent();
        $this->assertSame(1, substr_count($html, '<article'));

        // Once its day has passed it is history like any cancelled window.
        $this->travelTo(Carbon::parse('2026-12-23 02:00:00', 'UTC'));
        $this->get('/admin/maintenance')->assertDontSee('Put it back')->assertDontSee('No past maintenance yet.')->assertSee('Cancelled');
    }

    public function test_a_skipped_window_can_be_put_back_until_it_would_have_started(): void
    {
        WebhookEndpoint::create(['label' => 'All', 'url' => 'https://203.0.113.10/a', 'format' => 'generic', 'enabled' => true]);
        $this->subscriber();
        $this->weekly();
        $this->scheduler();
        $first = $this->open();
        $cancel = '/admin/maintenance/'.$first->id.'/cancel';
        $this->post($cancel);
        $later = $this->open();
        $this->post('/admin/maintenance/'.$later->id.'/put-back', ['date' => '2026-12-23'])->assertRedirect('/admin/maintenance');

        $this->assertSame('scheduled', $first->fresh()->state());
        // One card and one window for visitors, although the one after it exists already.
        $this->assertSame(1, substr_count($this->get('/admin/maintenance')->assertSee('Wed 23 Dec, 02:00')->getContent(), '<article'));
        $this->assertSame([$first->id], Maintenance::visible()->pluck('id')->all());
        // Whoever heard it was cancelled hears it is on again; subscribers never heard otherwise.
        $this->assertSame(['maintenance.scheduled', 'maintenance.cancelled', 'maintenance.scheduled'], $this->sentEvents());
        $this->assertSame(1, MaintenanceNotification::count());
        $this->travel(1)->minutes();
        $this->post($cancel);
        $this->assertSame('maintenance.cancelled', last($this->sentEvents()));
        $this->assertCount(4, $this->sentEvents());

        $this->travelTo(Carbon::parse('2026-12-23 01:00:00', 'UTC'));
        $this->post('/admin/maintenance/'.$later->id.'/put-back', ['date' => '2026-12-23'])->assertSessionHasErrors('maintenance');
        $this->assertSame('cancelled', $first->fresh()->state());
        $this->post('/admin/maintenance/'.$later->id.'/put-back', ['date' => '2027-01-06'])->assertSessionHasErrors('maintenance');
    }

    public function test_a_day_that_was_skipped_before_it_had_a_window_can_be_put_back_as_well(): void
    {
        // The first one, left out in the form that started the series.
        $this->weekly(['skip' => ['2026-12-23']]);
        $this->assertSame('2026-12-30', $this->open()->starts_at->format('Y-m-d'));
        $this->get('/admin/maintenance')->assertSeeInOrder(['Wed 23 Dec', 'skipped', 'Put it back']);
        $this->post('/admin/maintenance/'.$this->open()->id.'/put-back', ['date' => '2026-12-23'])->assertSessionHasNoErrors();
        $first = $this->open();
        $this->assertSame('2026-12-23T02:00:00+01:00', $first->starts_at->toIso8601String());
        $this->assertSame([$this->web->id], $first->components->modelKeys());
        $this->post('/admin/maintenance/'.$first->id.'/put-back', ['date' => '2026-12-23'])->assertSessionHasErrors('maintenance');
        $this->assertSame(2, Maintenance::count());

        // One in between, whose turn passed because the window after it was made.
        MaintenanceSeries::sole()->delete();
        Maintenance::query()->delete();
        $this->weekly(['skip' => ['2026-12-30']]);
        $this->travelTo(Carbon::parse('2026-12-23 03:01:00', 'UTC'));
        $this->scheduler();
        $this->assertSame('2027-01-06', $this->open()->starts_at->format('Y-m-d'));
        $this->get('/admin/maintenance')->assertSeeInOrder(['Wed 30 Dec', 'skipped', 'Put it back']);
        $this->post('/admin/maintenance/'.$this->open()->id.'/put-back', ['date' => '2026-12-30'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-30', $this->open()->starts_at->format('Y-m-d'));
        $this->travelTo(Carbon::parse('2026-12-30 03:01:00', 'UTC'));
        $this->scheduler();
        $this->assertSame(['2026-12-23', '2026-12-30', '2027-01-06'], Maintenance::orderBy('occurrence_on')->pluck('occurrence_on')->all());
    }

    public function test_an_announcement_that_a_skip_stopped_still_goes_out_after_putting_it_back(): void
    {
        $this->subscriber();
        $this->weekly();
        $this->scheduler();
        $first = $this->open();
        $this->post('/admin/maintenance/'.$first->id.'/cancel');
        $this->artisan('pharos:notify')->assertSuccessful();
        $this->assertNull(MaintenanceNotification::sole()->sent_at);

        $this->post('/admin/maintenance/'.$this->open()->id.'/put-back', ['date' => '2026-12-23']);
        $this->artisan('pharos:notify')->assertSuccessful();
        $this->assertNotNull(MaintenanceNotification::sole()->sent_at);
    }

    public function test_stop_repeating_keeps_the_next_window_and_plans_nothing_after_it(): void
    {
        $this->weekly();
        $this->post('/admin/maintenance/'.$this->open()->id.'/stop')->assertRedirect('/admin/maintenance');

        $this->assertSame(0, MaintenanceSeries::count());
        $this->get('/admin/maintenance')->assertSee('Weekly patch round')->assertDontSee('Every week')->assertDontSee('Stop repeating');
        foreach (['2026-12-23 01:30', '2026-12-23 03:01', '2026-12-31 08:00'] as $moment) {
            $this->travelTo(Carbon::parse($moment, 'UTC'));
            $this->scheduler();
        }
        $this->assertSame(1, Maintenance::count());
        $this->assertNotNull(Maintenance::sole()->started_at);
        $this->assertSame(1, AuditEntry::where('action', 'maintenance.repeat_stopped')->count());
    }

    /* ---------- the form ---------- */

    public function test_skips_chosen_in_the_form_count_from_the_start(): void
    {
        $this->weekly(['skip' => ['2026-12-23', '2027-01-06']]);
        $this->assertSame('2026-12-30', $this->open()->starts_at->format('Y-m-d'));
        $this->get('/admin/maintenance')->assertSeeInOrder(['Wed 6 Jan', 'skipped', 'Put it back', 'Then', '13 Jan', '20 Jan', '27 Jan']);

        $this->travelTo(Carbon::parse('2026-12-30 03:01:00', 'UTC'));
        $this->scheduler();
        $this->assertSame('2027-01-13', $this->open()->starts_at->format('Y-m-d'));
    }

    public function test_a_change_for_only_this_one_leaves_the_later_windows_alone(): void
    {
        $this->weekly();
        $window = $this->open();
        $this->put('/admin/maintenance/'.$window->id, $this->form(['repeat' => 'week', 'every' => 1, 'scope' => 'one', 'title' => 'Longer round', 'ends_at' => '2026-12-23T06:00', 'components' => []]))
            ->assertRedirect('/admin/maintenance');
        $this->assertSame(['Longer round', '06:00'], [$window->fresh()->title, $window->fresh()->ends_at->format('H:i')]);

        $this->travelTo(Carbon::parse('2026-12-23 05:01:00', 'UTC'));
        $this->scheduler();
        $next = $this->open();
        $this->assertSame(['Weekly patch round', '02:00', '04:00'], [$next->title, $next->starts_at->format('H:i'), $next->ends_at->format('H:i')]);
        $this->assertSame([$this->web->id], $next->components->modelKeys());
    }

    public function test_a_change_for_all_later_windows_moves_the_whole_series_from_here(): void
    {
        $this->weekly(['skip' => ['2027-01-06']]);
        $window = $this->open();
        $this->put('/admin/maintenance/'.$window->id, $this->form(['repeat' => 'week', 'every' => 1, 'scope' => 'later', 'title' => 'Thursday round',
            'starts_at' => '2026-12-24T03:00', 'ends_at' => '2026-12-24T04:30', 'components' => [], 'skip' => ['2027-01-07']]))->assertSessionHasNoErrors();

        $this->travelTo(Carbon::parse('2026-12-24 03:31:00', 'UTC'));
        $this->scheduler();
        $next = $this->open();
        $this->assertSame(['Thursday round', '2026-12-31 03:00', '04:30'], [$next->title, $next->starts_at->format('Y-m-d H:i'), $next->ends_at->format('H:i')]);
        $this->assertSame([], $next->components->modelKeys());
        $this->travelTo(Carbon::parse('2026-12-31 03:31:00', 'UTC'));
        $this->scheduler();
        $this->assertSame('2027-01-14', $this->open()->starts_at->format('Y-m-d'));
    }

    public function test_a_new_title_for_all_later_windows_does_not_turn_day_31_into_day_28(): void
    {
        $this->travelTo(Carbon::parse('2027-01-30 08:00:00', 'UTC'));
        $this->post('/admin/maintenance', $this->form(['repeat' => 'month', 'month_day' => 'day', 'starts_at' => '2027-01-31T02:00', 'ends_at' => '2027-01-31T04:00']))->assertSessionHasNoErrors();
        $this->travelTo(Carbon::parse('2027-01-31 03:01:00', 'UTC'));
        $this->scheduler();
        $february = $this->open();
        $this->assertSame('2027-02-28', $february->starts_at->format('Y-m-d'));

        $input = ['repeat' => 'month', 'month_day' => 'day', 'scope' => 'later', 'title' => 'Monthly round', 'starts_at' => '2027-02-28T03:00', 'ends_at' => '2027-02-28T04:00'];
        $this->assertSame('Day 31 of the month', $this->getJson('/admin/maintenance/windows?'.http_build_query($input + ['maintenance' => $february->id]))->json('month_days.0.1'));
        $this->put('/admin/maintenance/'.$february->id, $this->form($input))->assertSessionHasNoErrors();
        $this->travelTo(Carbon::parse('2027-02-28 03:01:00', 'UTC'));
        $this->scheduler();
        $this->assertSame('2027-03-31 03:00', $this->open()->starts_at->format('Y-m-d H:i'));
    }

    public function test_another_rhythm_is_always_for_this_one_and_all_later_windows(): void
    {
        $this->weekly();
        $window = $this->open();
        $this->put('/admin/maintenance/'.$window->id, $this->form(['repeat' => 'week', 'every' => 2, 'scope' => 'one']))->assertSessionHasNoErrors();
        $this->assertSame(2, MaintenanceSeries::sole()->every);

        $this->put('/admin/maintenance/'.$window->id, $this->form(['repeat' => 'no', 'scope' => 'one']))->assertSessionHasNoErrors();
        $this->assertSame(0, MaintenanceSeries::count());
        $this->assertSame('scheduled', $window->fresh()->state());
    }

    public function test_a_window_planned_once_can_start_repeating(): void
    {
        $this->post('/admin/maintenance', $this->form());
        $window = $this->open();
        $this->put('/admin/maintenance/'.$window->id, $this->form(['repeat' => 'month', 'month_day' => 'last', 'starts_at' => '2026-12-30T02:00', 'ends_at' => '2026-12-30T04:00']))->assertSessionHasNoErrors();

        $this->assertSame($window->id, $this->open()->id);
        $this->assertTrue($this->open()->repeats());
        $this->travelTo(Carbon::parse('2026-12-30 03:01:00', 'UTC'));
        $this->scheduler();
        $this->assertSame('2027-01-27', $this->open()->starts_at->format('Y-m-d'));
    }

    public function test_editing_asks_which_windows_and_uses_the_time_zone_of_the_series(): void
    {
        $this->weekly();
        $window = $this->open();
        $colleague = User::factory()->create(['role' => UserRole::Admin, 'timezone' => 'America/New_York']);

        $this->actingAs($colleague)->get('/admin/maintenance/'.$window->id.'/edit')->assertOk()
            ->assertSee('value="2026-12-23T02:00"', false)->assertSee('Times shown in Europe/Madrid')
            ->assertSee('Which windows do you want to change?')->assertSee('Only Wed 23 Dec')
            ->assertSee('30 Dec, 6 Jan and everything after that follow the change.');
        $this->put('/admin/maintenance/'.$window->id, $this->form(['repeat' => 'week', 'every' => 1, 'scope' => 'later', 'title' => 'New name']))->assertSessionHasNoErrors();
        $this->assertSame('Europe/Madrid', MaintenanceSeries::sole()->timezone);
        $this->assertSame('2026-12-23T01:00:00+00:00', $window->fresh()->starts_at->utc()->toIso8601String());
    }

    public function test_the_form_says_what_will_be_planned(): void
    {
        $this->get('/admin/maintenance/create')->assertOk()->assertSee('Does not repeat')->assertSee('Every month');
        $query = fn (array $input) => '/admin/maintenance/windows?'.http_build_query($input + ['starts_at' => '2026-12-23T02:00', 'ends_at' => '2026-12-23T04:00']);

        $this->getJson($query(['repeat' => 'week', 'every' => 1]))->assertOk()->assertJsonPath('windows', [
            ['2026-12-23', 'Wed 23 Dec, 02:00 to 04:00'], ['2026-12-30', 'Wed 30 Dec, 02:00 to 04:00'],
            ['2027-01-06', 'Wed 6 Jan 2027, 02:00 to 04:00'], ['2027-01-13', 'Wed 13 Jan 2027, 02:00 to 04:00'],
        ])->assertJsonPath('month_days', [['day', 'Day 23 of the month'], ['nth', 'The fourth Wednesday']]);
        $month = $this->getJson($query(['repeat' => 'month', 'month_day' => 'day', 'starts_at' => '2026-12-31T02:00', 'ends_at' => '2026-12-31T04:00']))->assertOk();
        $this->assertSame([['day', 'Day 31 of the month'], ['last', 'The last Thursday']], $month->json('month_days'));
        $this->assertStringStartsWith('A month without day 31 uses its last day. ', $month->json('help'));
        $this->getJson($query(['repeat' => 'week', 'every' => 1, 'stop' => 'date', 'until' => '2026-12-22']))->assertOk()->assertJsonPath('windows', []);
        $this->getJson($query(['repeat' => 'day']))->assertUnprocessable();
    }

    public function test_what_cannot_repeat_is_refused(): void
    {
        $this->post('/admin/maintenance', $this->form(['repeat' => 'day']))->assertSessionHasErrors('repeat');
        $this->post('/admin/maintenance', $this->form(['repeat' => 'week', 'every' => 3]))->assertSessionHasErrors('every');
        $this->post('/admin/maintenance', $this->form(['repeat' => 'month', 'month_day' => 'last']))->assertSessionHasErrors('month_day');
        $this->post('/admin/maintenance', $this->form(['repeat' => 'week', 'every' => 1, 'stop' => 'date', 'until' => '2026-12-22']))->assertSessionHasErrors('until');
        $this->post('/admin/maintenance', $this->form(['repeat' => 'week', 'every' => 1, 'stop' => 'date', 'until' => '2026-12-24', 'skip' => ['2026-12-23']]))->assertSessionHasErrors('skip');
        $this->post('/admin/maintenance', $this->form(['repeat' => 'week', 'every' => 1, 'ends_at' => '2026-12-30T03:00']))->assertSessionHasErrors('ends_at');
        $this->assertSame(0, Maintenance::count());
    }

    public function test_viewers_and_other_pages_cannot_touch_a_series(): void
    {
        $this->weekly();
        $window = $this->open();
        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach(StatusPage::defaultId(), ['role' => 'viewer']);
        $this->actingAs($viewer)->get('/admin/maintenance')->assertOk()->assertSee('Every week')->assertDontSee('Stop repeating</button>', false);
        $this->post('/admin/maintenance/'.$window->id.'/stop')->assertForbidden();
        $this->post('/admin/maintenance/'.$window->id.'/put-back', ['date' => '2026-12-23'])->assertForbidden();
        $this->get('/admin/maintenance/windows')->assertForbidden();

        $other = StatusPage::create(['name' => 'Other', 'slug' => 'other']);
        $editor = User::factory()->create(['role' => UserRole::User]);
        $editor->statusPages()->attach($other->id, ['role' => 'editor']);
        $this->actingAs($editor)->post('/admin/pages/'.$other->id.'/maintenance/'.$window->id.'/stop')->assertNotFound();
        $this->post('/admin/pages/'.$other->id.'/maintenance/'.$window->id.'/put-back', ['date' => '2026-12-23'])->assertNotFound();
        $this->getJson('/admin/pages/'.$other->id.'/maintenance/windows?maintenance='.$window->id.'&repeat=week&every=1&starts_at=2026-12-23T02:00&ends_at=2026-12-23T04:00')->assertNotFound();
        $this->assertSame(1, MaintenanceSeries::count());
    }

    /* ---------- what others see ---------- */

    public function test_visitors_the_feed_and_the_api_see_only_the_next_window_and_that_it_repeats(): void
    {
        $this->weekly();
        [, $plain] = ApiToken::issue('API', User::firstOrFail());

        $page = $this->get('/')->assertOk()->assertSee('Repeats every week')->getContent();
        $this->assertSame(1, substr_count($page, 'id="maintenance-'));
        $feed = $this->get('/feed.xml')->assertOk()->getContent();
        $this->assertSame(1, substr_count($feed, '<item>'));
        $this->assertStringContainsString('Repeats every week', $feed);
        $this->withToken($plain)->getJson('/api/v1/maintenance')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.repeat', ['frequency' => 'week', 'every' => 1, 'month_day' => null, 'timezone' => 'Europe/Madrid', 'until' => null, 'label' => 'Every week']);

        $this->travelTo(Carbon::parse('2026-12-23 03:01:00', 'UTC'));
        $this->scheduler();
        $html = $this->get('/')->getContent();
        $this->assertSame(1, substr_count($html, 'Repeats every week'));
    }

    public function test_the_api_keeps_its_answers_and_a_window_removed_there_does_not_come_back(): void
    {
        $this->weekly();
        [, $plain] = ApiToken::issue('API', User::firstOrFail());
        $this->withToken($plain);

        $once = $this->postJson('/api/v1/maintenance', ['title' => 'Once', 'starts_at' => '2026-12-24T10:00:00+01:00', 'ends_at' => '2026-12-24T11:00:00+01:00', 'repeat' => ['frequency' => 'week']])
            ->assertCreated()->assertJsonPath('data.repeat', null)->json('data.id');
        $this->assertSame(1, MaintenanceSeries::count());
        $this->deleteJson('/api/v1/maintenance/'.$once)->assertNoContent();

        $window = $this->open();
        $this->putJson('/api/v1/maintenance/'.$window->id, ['title' => 'Only here'])->assertOk();
        $this->assertSame('Weekly patch round', MaintenanceSeries::sole()->title);
        $this->deleteJson('/api/v1/maintenance/'.$window->id)->assertNoContent();
        $this->scheduler();
        $this->assertSame('2026-12-30', $this->open()->starts_at->format('Y-m-d'));
        $this->get('/admin/maintenance')->assertDontSee('Put it back');
    }

    /* ---------- helpers ---------- */

    /** @param array<string, mixed> $extra */
    private function form(array $extra = []): array
    {
        return $extra + [
            'title' => 'Weekly patch round',
            'message' => 'We install operating system updates.',
            'starts_at' => '2026-12-23T02:00',
            'ends_at' => '2026-12-23T04:00',
            'announce_minutes' => 1440,
            'components' => [$this->web->id],
        ];
    }

    /** @param array<string, mixed> $extra */
    private function weekly(array $extra = []): void
    {
        $this->post('/admin/maintenance', $this->form($extra + ['repeat' => 'week', 'every' => 1]))->assertSessionHasNoErrors()->assertRedirect('/admin/maintenance');
    }

    /** The next window of the page: neither over nor cancelled. */
    private function open(): Maintenance
    {
        return Maintenance::visible()->orderBy('starts_at')->firstOrFail();
    }

    /** @param array<string, mixed> $rule */
    private function rule(array $rule, string $day = '2026-12-23', string $from = '02:00', string $to = '04:00'): MaintenanceSeries
    {
        return new MaintenanceSeries($rule + ['timezone' => 'Europe/Madrid', 'first_start' => $day.' '.$from.':00', 'first_end' => $day.' '.$to.':00']);
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    private function days(array $rule, string $day = '2026-12-23', int $count = 4): array
    {
        return array_column($this->rule($rule, $day)->after(null, $count), 'date');
    }

    /** @return list<string> */
    private function starts(MaintenanceSeries $series): array
    {
        return array_map(fn (array $slot) => $slot['start']->toIso8601String(), $series->after(null, 2));
    }

    /** @return list<string> */
    private function sentEvents(): array
    {
        return WebhookDelivery::orderBy('id')->get()->map(fn (WebhookDelivery $d) => $d->payload['event'])->all();
    }

    private function subscriber(): void
    {
        Subscriber::create(['email' => 'a@example.test', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
    }

    private function scheduler(): void
    {
        app(PageContext::class)->run(StatusPage::defaultId(), fn () => app(MaintenanceScheduler::class)->run());
    }
}
