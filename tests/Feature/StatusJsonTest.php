<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\PageContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** /status.json: the whole status page for a machine, and nothing a visitor cannot see. */
class StatusJsonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 10:00:00');
        Setting::put('app.timezone', 'Europe/Madrid');
    }

    private function incident(array $attributes = [], string $message = 'We are looking into it.'): Incident
    {
        $incident = Incident::create($attributes + ['name' => 'Mail is slow', 'status' => 2, 'occurred_at' => now()->subHour(), 'visibility' => 'public']);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 2, 'message' => $message]);

        return $incident;
    }

    public function test_it_says_what_the_page_says_in_fixed_words_and_utc(): void
    {
        $mail = ComponentGroup::create(['name' => 'Mail', 'position' => 1]);
        $web = ComponentGroup::create(['name' => 'Web', 'position' => 0]);
        $smtp = Component::create(['name' => 'SMTP', 'component_group_id' => $mail->id]);
        $shop = Component::create(['name' => 'Shop', 'component_group_id' => $web->id]);
        $dns = Component::create(['name' => 'DNS']);
        Carbon::setTestNow('2026-12-22 10:30:00');
        $smtp->update(['status' => 3]);
        $incident = $this->incident();
        $incident->components()->attach($smtp->id, ['status' => 3]);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 3, 'message' => 'The queue is **draining**.']);
        $running = Maintenance::create(['title' => 'Disk swap', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $running->components()->attach($shop->id);
        Maintenance::create(['title' => 'Later still', 'starts_at' => now()->addDays(9), 'ends_at' => now()->addDays(9)->addHour()]);
        $next = Maintenance::create(['title' => 'Kernel update', 'message' => 'One restart.', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);

        $this->get('/status.json')->assertOk()->assertExactJson([
            'page' => ['name' => StatusPage::default()->name, 'url' => 'http://localhost'],
            'status' => 'partial_outage',
            'label' => 'Partial outage',
            'components' => [['id' => $dns->id, 'name' => 'DNS', 'status' => 'operational', 'changed_at' => '2026-12-22T10:00:00+00:00']],
            'groups' => [
                ['id' => $web->id, 'name' => 'Web', 'status' => 'operational', 'components' => [
                    ['id' => $shop->id, 'name' => 'Shop', 'status' => 'operational', 'changed_at' => '2026-12-22T10:00:00+00:00'],
                ]],
                ['id' => $mail->id, 'name' => 'Mail', 'status' => 'partial_outage', 'components' => [
                    ['id' => $smtp->id, 'name' => 'SMTP', 'status' => 'partial_outage', 'changed_at' => '2026-12-22T10:30:00+00:00'],
                ]],
            ],
            'incidents' => [[
                'id' => $incident->id,
                'name' => 'Mail is slow',
                'status' => 'identified',
                'url' => 'http://localhost/incidents/'.$incident->id,
                'started_at' => '2026-12-22T09:30:00+00:00',
                'components' => [['id' => $smtp->id, 'name' => 'SMTP']],
                'latest_update' => ['status' => 'monitoring', 'message' => 'The queue is **draining**.', 'created_at' => '2026-12-22T10:30:00+00:00'],
            ]],
            'maintenance' => [
                'running' => [[
                    'id' => $running->id, 'title' => 'Disk swap', 'message' => null,
                    'starts_at' => '2026-12-22T09:30:00+00:00', 'ends_at' => '2026-12-22T11:30:00+00:00',
                    'components' => [['id' => $shop->id, 'name' => 'Shop']],
                ]],
                'next' => [
                    'id' => $next->id, 'title' => 'Kernel update', 'message' => 'One restart.',
                    'starts_at' => '2026-12-23T10:30:00+00:00', 'ends_at' => '2026-12-23T11:30:00+00:00',
                    'components' => [],
                ],
            ],
            'generated_at' => '2026-12-22T10:30:00+00:00',
        ]);
    }

    public function test_an_empty_page_has_the_same_shape(): void
    {
        $this->get('/status.json')->assertOk()
            ->assertJsonPath('status', 'operational')->assertJsonPath('components', [])->assertJsonPath('groups', [])
            ->assertJsonPath('incidents', [])->assertJsonPath('maintenance', ['running' => [], 'next' => null]);
    }

    public function test_what_a_visitor_cannot_see_is_not_in_it(): void
    {
        $hidden = ComponentGroup::create(['name' => 'SECRET group', 'visible' => false]);
        $secret = Component::create(['name' => 'SECRET member', 'component_group_id' => $hidden->id, 'status' => 4]);
        $off = Component::create(['name' => 'SECRET switched off', 'enabled' => false, 'status' => 4]);
        ComponentGroup::create(['name' => 'SECRET without components']);
        $this->incident(['name' => 'SECRET internal', 'visibility' => 'internal'], 'SECRET message');
        $this->incident(['name' => 'SECRET over', 'status' => 4, 'resolved_at' => now()]);
        $this->incident(['name' => 'Seen'])->components()->attach([$secret->id => ['status' => 4], $off->id => ['status' => 4]]);
        Maintenance::create(['title' => 'SECRET cancelled', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2), 'cancelled_at' => now()]);
        Maintenance::create(['title' => 'SECRET done', 'starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
        Maintenance::create(['title' => 'Planned', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)])->components()->attach($secret->id);
        $other = StatusPage::create(['name' => 'Other', 'slug' => 'other', 'is_published' => true]);
        app(PageContext::class)->run($other->id, fn () => Component::create(['name' => 'SECRET of another page', 'status' => 4]));

        $this->get('/status.json')->assertOk()->assertDontSee('SECRET')
            ->assertJsonPath('status', 'operational')->assertJsonPath('groups', [])
            ->assertJsonPath('incidents.0.name', 'Seen')->assertJsonPath('incidents.0.components', [])
            ->assertJsonPath('maintenance.next.title', 'Planned')->assertJsonPath('maintenance.next.components', []);
        $this->get('/status/other/status.json')->assertOk()->assertJsonPath('page.name', 'Other')->assertJsonPath('status', 'major_outage');
    }

    public function test_a_list_that_is_switched_off_on_the_page_is_empty_here_too(): void
    {
        $component = Component::create(['name' => 'Shop', 'status' => 2]);
        $this->incident()->components()->attach($component->id, ['status' => 2]);

        Setting::put('page.show_incidents', '0');
        $this->get('/status.json')->assertJsonPath('incidents', [])->assertJsonPath('components.0.name', 'Shop');

        Setting::put('page.show_incidents', '1');
        Setting::put('page.show_services', '0');
        $this->get('/status.json')->assertJsonPath('components', [])->assertJsonPath('incidents.0.name', 'Mail is slow')
            ->assertJsonPath('status', 'degraded_performance');
    }

    public function test_the_label_follows_the_language_of_the_page_and_the_words_do_not(): void
    {
        Setting::put('page.locale', 'nl');
        Component::create(['name' => 'Shop', 'status' => 4]);

        $this->get('/status.json')->assertJsonPath('status', 'major_outage')->assertJsonPath('label', 'Grote storing');
    }

    public function test_any_website_may_read_it_and_a_proxy_may_keep_it_for_half_a_minute(): void
    {
        $response = $this->get('/status.json')->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Cache-Control', 'max-age=30, public')->assertHeader('Content-Type', 'application/json');
        $this->assertSame([], $response->headers->getCookies());

        StatusPage::default()->update(['is_published' => false]);
        $this->get('/status.json')->assertNotFound();
    }

    public function test_an_archived_page_and_a_page_on_its_own_domain_answer_like_the_widget(): void
    {
        $page = StatusPage::create(['name' => 'Other', 'slug' => 'other', 'is_published' => true, 'domain' => 'status.example.net']);
        $this->get('https://status.example.net/status.json')->assertOk()->assertJsonPath('page', ['name' => 'Other', 'url' => 'https://status.example.net/']);
        $page->update(['archived_at' => now()]);
        $this->get('/status/other/status.json')->assertNotFound();
        $this->get('https://status.example.net/status.json')->assertNotFound();
    }

    public function test_a_busy_page_takes_the_same_number_of_queries_and_stays_bounded(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/status.json')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $fill = function (int $times): void {
            for ($i = 0; $i < $times; $i++) {
                $group = ComponentGroup::create(['name' => 'Group '.$i]);
                $component = Component::create(['name' => 'Component '.$i, 'component_group_id' => $group->id]);
                $this->incident(message: str_repeat('x', 6000))->components()->attach($component->id, ['status' => 2]);
                Maintenance::create(['title' => 'Work '.$i, 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()])->components()->attach($component->id);
            }
        };
        $fill(1);
        $count();
        $one = $count();
        $fill(59);

        $this->assertSame($one, $count());
        $data = $this->get('/status.json')->json();
        $this->assertCount(50, $data['incidents']);
        $this->assertCount(50, $data['maintenance']['running']);
        $this->assertSame(5000, mb_strlen($data['incidents'][0]['latest_update']['message']));
    }

    public function test_the_time_of_a_change_moves_with_the_status_and_with_nothing_else(): void
    {
        $component = Component::create(['name' => 'Shop']);
        $changed = fn () => $component->refresh()->status_changed_at?->utc()->format('H:i');
        $this->assertSame('10:00', $changed());

        Carbon::setTestNow('2026-12-22 11:00:00');
        $component->update(['name' => 'Web shop', 'reported_at' => now(), 'status' => 1]);
        $this->assertSame('10:00', $changed());

        $component->update(['status' => 4]);
        $this->assertSame('11:00', $changed());

        // Known from the first change on; an install that was updated does not guess.
        DB::table('components')->update(['status_changed_at' => null]);
        $this->get('/status.json')->assertOk()->assertJsonPath('components.0.changed_at', null);
    }

    public function test_an_incident_from_the_admin_form_moves_the_time_as_well(): void
    {
        $component = Component::create(['name' => 'Shop']);
        $same = Component::create(['name' => 'DNS', 'status' => 3]);
        Carbon::setTestNow('2026-12-22 11:00:00');

        $this->actingAs(User::factory()->create(['role' => 'admin']))->post('/admin/incidents', [
            'name' => 'Shop is down', 'status' => 1, 'message' => 'We are on it.', 'visibility' => 'public', 'impact' => 'major',
            'components' => [$component->id => 3, $same->id => 3],
        ])->assertSessionHasNoErrors();

        $this->assertSame(3, $component->refresh()->status->value);
        $this->assertSame('11:00', $component->status_changed_at?->utc()->format('H:i'));
        $this->assertSame('10:00', $same->refresh()->status_changed_at?->utc()->format('H:i'));
    }
}
