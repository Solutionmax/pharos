<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Models\Check;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\Subscriber;
use App\Models\UptimeDay;
use App\Models\User;
use App\Services\Localization;
use App\Services\Notes;
use App\Services\PageContext;
use App\Services\PageHealth;
use App\Services\PageOverview;
use App\Services\PageUrls;
use App\Services\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OverviewTest extends TestCase
{
    use RefreshDatabase;

    protected StatusPage $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->other = StatusPage::create(['name' => 'Harbor Logistics', 'slug' => 'harbor', 'is_published' => true]);
    }

    protected function onPage(StatusPage $page, callable $callback): mixed
    {
        return app(PageContext::class)->run($page->id, $callback);
    }

    public function test_overview_is_the_landing_screen_after_sign_in(): void
    {
        User::factory()->create(['email' => 'a@example.com', 'password' => 'correct-horse-battery', 'role' => UserRole::Admin]);

        $this->post('/admin/login', ['email' => 'a@example.com', 'password' => 'correct-horse-battery'])
            ->assertRedirect('/admin/overview');
        $this->get('/admin')->assertRedirect(route('admin.overview'));
    }

    public function test_a_page_without_uptime_still_draws_a_valid_sparkline(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $html = $this->actingAs($admin)->get('/admin/pages/'.$this->other->id.'/overview')->assertOk()->getContent();

        // Every SVG path must open with a moveto, or the browser rejects it.
        preg_match_all('/<path d="([^"]*)"/', $html, $paths);
        foreach ($paths[1] as $d) {
            $this->assertMatchesRegularExpression('/^\s*[Mm]/', $d);
        }
    }

    public function test_a_signed_in_user_opening_the_sign_in_page_lands_on_the_overview(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)->get('/admin/login')->assertRedirect(route('admin.overview'));
    }

    public function test_a_user_of_another_page_lands_on_that_pages_overview(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);
        $user->statusPages()->attach($this->other->id, ['role' => 'viewer']);

        $this->actingAs($user)->get('/admin')->assertRedirect(route('page.admin.overview', ['statusPage' => $this->other->id]));
        $this->get('/admin/overview')->assertNotFound();
        $this->get('/admin/pages/'.$this->other->id.'/overview')->assertOk()->assertSee('Overview');
    }

    public function test_overview_shows_only_the_selected_pages_data(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        Component::create(['name' => 'default-web', 'status' => ComponentStatus::MajorOutage]);
        Incident::create(['name' => 'Default page outage', 'status' => IncidentStatus::Investigating, 'occurred_at' => now()]);
        $this->onPage($this->other, function () {
            Component::create(['name' => 'harbor-api', 'status' => ComponentStatus::Operational]);
        });

        $this->actingAs($admin)->get('/admin/pages/'.$this->other->id.'/overview')
            ->assertOk()
            ->assertSee('harbor-api')
            ->assertSee('All systems operational')
            ->assertDontSee('default-web')
            ->assertDontSee('Default page outage');

        $this->get('/admin/overview')->assertOk()
            ->assertSee('default-web')->assertSee('Major outage')
            ->assertSee('Default page outage')
            ->assertDontSee('harbor-api');
    }

    /**
     * The lamps beside the headline, read back from the page.
     *
     * @return array{figure: string, many: bool, lamps: list<array<string, string>>, groups: list<string>, bad: list<array{tag: string, text: string}>, more: string}
     */
    protected function fleet(string $html): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new \DOMXPath($dom);
        $text = fn (?\DOMNode $node) => trim((string) preg_replace('/\s+/', ' ', $node->textContent ?? ''));
        $lamps = [];
        foreach ($xpath->query('//*[@class="ov-fleet"]//*[@data-tip-title]') as $lamp) {
            $lamps[] = ['tag' => $lamp->nodeName, 'class' => $lamp->getAttribute('class'), 'href' => $lamp->getAttribute('href'),
                'name' => $lamp->getAttribute('data-tip-title'), 'tip' => $lamp->getAttribute('data-tip'), 'label' => $lamp->getAttribute('aria-label')];
        }
        $bad = [];
        foreach ($xpath->query('//*[@class="ov-fl-bad"]/li[not(@class)]/*[1]') as $line) {
            $bad[] = ['tag' => $line->nodeName, 'text' => $text($line)];
        }

        return [
            'figure' => $text($xpath->query('//*[@class="ov-fl-cap"]/b/span[@aria-hidden]')->item(0)),
            'many' => $xpath->query('//*[@class="ov-lamps many"]')->length === 1,
            'lamps' => $lamps,
            'groups' => array_map(fn (\DOMNode $g) => $g->getAttribute('aria-label'), iterator_to_array($xpath->query('//*[@class="ov-fleet"]//*[@role="group"]'))),
            'bad' => $bad,
            'more' => $text($xpath->query('//*[@class="ov-fl-bad"]/li[@class="more"]')->item(0)),
        ];
    }

    public function test_the_hero_has_one_lamp_per_component_in_the_order_of_the_services_card(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $hosting = ComponentGroup::create(['name' => 'Hosting', 'position' => 1]);
        $email = ComponentGroup::create(['name' => 'Email', 'position' => 2]);
        // Positions run against the service order on purpose: the lamps follow the Services card.
        Component::create(['name' => 'loose', 'position' => 0]);
        $queue = Component::create(['name' => 'Outbound <queue>', 'position' => 1, 'component_group_id' => $email->id, 'status' => ComponentStatus::PartialOutage]);
        $web1 = Component::create(['name' => 'web-01', 'position' => 2, 'component_group_id' => $hosting->id]);
        Component::create(['name' => 'web-02', 'position' => 3, 'component_group_id' => $hosting->id]);

        $html = $this->actingAs($admin)->get('/admin/overview')->assertOk()
            ->assertDontSee('ov-ring')
            ->getContent();
        $fleet = $this->fleet($html);

        $this->assertSame('3/4', $fleet['figure']);
        $this->assertFalse($fleet['many']);
        $this->assertSame(['Hosting', 'Email', 'Not in a service'], $fleet['groups']);
        $this->assertSame(['web-01', 'web-02', 'Outbound <queue>', 'loose'], array_column($fleet['lamps'], 'name'));
        $this->assertSame(['a'], array_values(array_unique(array_column($fleet['lamps'], 'tag'))));
        $this->assertSame(
            ['tag' => 'a', 'class' => 's-ok', 'href' => PageUrls::route('admin.components.edit', $web1), 'name' => 'web-01', 'tip' => 'Hosting · Operational', 'label' => 'web-01, Operational'],
            $fleet['lamps'][0],
        );
        $this->assertSame(
            ['tag' => 'a', 'class' => 's-p bad', 'href' => PageUrls::route('admin.components.edit', $queue), 'name' => 'Outbound <queue>', 'tip' => 'Email · Partial outage', 'label' => 'Outbound <queue>, Partial outage'],
            $fleet['lamps'][2],
        );
        // Not colour alone: the one that is not well is named, with its status in words.
        $this->assertSame([['tag' => 'a', 'text' => 'Outbound <queue> Partial outage']], $fleet['bad']);
        $this->assertSame('', $fleet['more']);
        $this->assertStringContainsString('<a href="'.PageUrls::route('admin.components.edit', $queue).'"><i class="s-p"', $html);
    }

    public function test_the_lamps_are_not_links_for_someone_who_cannot_edit(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach($this->other->id, ['role' => 'viewer']);
        $this->onPage($this->other, function () {
            Component::create(['name' => 'harbor-api']);
            Component::create(['name' => 'harbor-db', 'status' => ComponentStatus::MajorOutage]);
        });

        $html = $this->actingAs($viewer)->get('/admin/pages/'.$this->other->id.'/overview')->assertOk()->getContent();
        $fleet = $this->fleet($html);

        $this->assertSame('1/2', $fleet['figure']);
        $this->assertSame([
            ['tag' => 'span', 'class' => 's-ok', 'href' => '', 'name' => 'harbor-api', 'tip' => 'Not in a service · Operational', 'label' => 'harbor-api, Operational'],
            ['tag' => 'span', 'class' => 's-b bad', 'href' => '', 'name' => 'harbor-db', 'tip' => 'Not in a service · Major outage', 'label' => 'harbor-db, Major outage'],
        ], $fleet['lamps']);
        $this->assertSame([['tag' => 'span', 'text' => 'harbor-db Major outage']], $fleet['bad']);
        $this->assertStringNotContainsString('/components/', (string) strstr(strstr($html, 'class="ov-fleet"'), 'class="ov-kpis"', true));
    }

    public function test_the_lamps_name_three_affected_components_and_count_the_rest(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        Component::create(['name' => 'fine', 'position' => 0]);
        Component::create(['name' => 'slow', 'position' => 1, 'status' => ComponentStatus::PerformanceIssues]);
        Component::create(['name' => 'half', 'position' => 2, 'status' => ComponentStatus::PartialOutage]);
        Component::create(['name' => 'down', 'position' => 3, 'status' => ComponentStatus::MajorOutage]);
        Component::create(['name' => 'works', 'position' => 4, 'status' => ComponentStatus::UnderMaintenance]);
        Component::create(['name' => 'gone', 'position' => 5, 'status' => ComponentStatus::MajorOutage]);

        $fleet = $this->fleet($this->actingAs($admin)->get('/admin/overview')->assertOk()->getContent());

        $this->assertSame('1/6', $fleet['figure']);
        $this->assertSame(['s-ok', 's-w bad', 's-p bad', 's-b bad', 's-m bad', 's-b bad'], array_column($fleet['lamps'], 'class'));
        $this->assertSame(['slow Degraded performance', 'half Partial outage', 'down Major outage'], array_column($fleet['bad'], 'text'));
        $this->assertSame('and 2 more', $fleet['more']);
    }

    public function test_many_components_get_the_smaller_lamps(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        foreach (range(1, 30) as $i) {
            Component::create(['name' => 'node-'.$i, 'position' => $i]);
        }

        $this->assertFalse($this->fleet($this->actingAs($admin)->get('/admin/overview')->getContent())['many']);

        Component::create(['name' => 'node-31', 'position' => 31]);
        $fleet = $this->fleet($this->get('/admin/overview')->getContent());

        $this->assertTrue($fleet['many']);
        $this->assertCount(31, $fleet['lamps']);
        $this->assertSame('31/31', $fleet['figure']);
    }

    public function test_a_page_without_components_has_no_lamps(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)->get('/admin/overview')->assertOk()
            ->assertSee('No components yet')
            ->assertDontSee('ov-fleet')
            ->assertDontSee('ov-ring');
    }

    public function test_the_all_fine_sentence_leaves_the_count_to_the_lamps(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $web = Component::create(['name' => 'web']);
        Component::create(['name' => 'db']);

        $html = $this->actingAs($admin)->get('/admin/overview')->assertOk()
            ->assertSee('Visitors see a green page.')
            ->assertDontSee('Every component is up')
            ->getContent();
        $this->assertSame('2/2', $this->fleet($html)['figure']);
        $this->assertSame([], $this->fleet($html)['bad']);
        $this->assertStringNotContainsString('ov-fl-bad', $html);

        // With something down the sentence still carries the names and the count.
        $web->update(['status' => ComponentStatus::MajorOutage]);
        $this->get('/admin/overview')->assertOk()
            ->assertSee('1 of 2 components are fully operational.')
            ->assertDontSee('Visitors see a green page.');
    }

    public function test_the_new_sentence_is_translated(): void
    {
        foreach (array_keys(Localization::LANGUAGES) as $locale) {
            $lines = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey('Visitors see a green page.', $lines, "missing in $locale.json");
        }
    }

    /** One hover tip per element: where the admin tip answers ([data-tips]), the sliver tip keeps out. */
    public function test_the_sliver_tip_leaves_the_overview_to_the_admin_tip(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        Component::create(['name' => 'web']);

        $this->actingAs($admin)->get('/admin/overview')->assertOk()
            ->assertSee('<div id="ov" class="ov" data-tips>', false)
            ->assertSee('class="daytip" role="tooltip"', false)
            ->assertSee("closest('[data-tips]')", false);
    }

    public function test_overview_numbers(): void
    {
        Carbon::setTestNow('2026-09-23 12:00:00');
        $web = Component::create(['name' => 'web', 'status' => ComponentStatus::PartialOutage]);
        Component::create(['name' => 'db', 'status' => ComponentStatus::Operational]);
        Component::create(['name' => 'hidden', 'status' => ComponentStatus::MajorOutage, 'enabled' => false]);
        UptimeDay::create(['component_id' => $web->id, 'day' => '2026-09-22', 'up_seconds' => 43200, 'down_seconds' => 43200, 'worst_status' => 3]);
        Incident::create(['name' => 'Old', 'status' => IncidentStatus::Resolved, 'occurred_at' => now()->subDays(3), 'resolved_at' => now()->subDays(3)->addMinutes(30)]);
        Incident::create(['name' => 'Older', 'status' => IncidentStatus::Resolved, 'occurred_at' => now()->subDays(5), 'resolved_at' => now()->subDays(5)->addMinutes(90)]);
        Incident::create(['name' => 'Ancient', 'status' => IncidentStatus::Resolved, 'occurred_at' => now()->subDays(40), 'resolved_at' => now()->subDays(39)]);
        Incident::create(['name' => 'Now', 'status' => IncidentStatus::Identified, 'occurred_at' => now()->subHour()]);
        Subscriber::create(['email' => 'a@example.net', 'token' => Subscriber::freshToken(), 'verified_at' => now()]);
        Subscriber::create(['email' => 'b@example.net', 'token' => Subscriber::freshToken()]);
        $this->onPage($this->other, fn () => Incident::create(['name' => 'Elsewhere', 'status' => IncidentStatus::Investigating, 'occurred_at' => now()]));

        $data = app(PageOverview::class)->build();

        $this->assertSame(ComponentStatus::PartialOutage, $data['worst']);
        $this->assertCount(2, $data['components']);
        $this->assertSame(1, $data['operational']);
        $this->assertSame(['Now'], $data['open']->pluck('name')->all());
        $this->assertSame('Old', $data['lastResolved']->name);
        $this->assertSame(3, $data['incidents30']);
        $this->assertSame(60, $data['mttr']);
        $this->assertSame('1h', PageOverview::duration($data['mttr']));
        $this->assertSame(1, $data['subscribers']);
        $this->assertSame(50.0, $data['uptime']);
        $this->assertCount(90, $data['days']);
        $this->assertSame('b', $data['days'][88]['tone']);
        $this->assertCount(30, $data['services'][0]['rows'][0]['days']);
    }

    public function test_duration_is_short(): void
    {
        $this->assertSame('No data', PageOverview::duration(null));
        $this->assertSame('34m', PageOverview::duration(34));
        $this->assertSame('5h 10m', PageOverview::duration(310));
        $this->assertSame('2d 3h', PageOverview::duration(2 * 1440 + 180));
    }

    public function test_health_links_follow_the_users_rights(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach($this->other->id, ['role' => 'viewer']);
        $pageAdmin = User::factory()->create(['role' => UserRole::User]);
        $pageAdmin->statusPages()->attach($this->other->id, ['role' => 'admin']);

        $viewerChecks = collect($this->onPage($this->other, fn () => app(PageHealth::class)->checks($viewer, $this->other)))->keyBy('key');
        $adminChecks = collect($this->onPage($this->other, fn () => app(PageHealth::class)->checks($pageAdmin, $this->other)))->keyBy('key');

        $this->assertNull($viewerChecks['delivery']['url']);
        $this->assertNull($viewerChecks['brand']['url']);
        $this->assertNull($viewerChecks['domain']['url']);
        $this->assertStringContainsString('/admin/pages/'.$this->other->id.'/mail', (string) $adminChecks['delivery']['url']);
        // Publishing and domains stay with installation administrators.
        $this->assertNull($adminChecks['domain']['url']);
        $this->assertSame('good', $adminChecks['published']['state']);
    }

    public function test_checks_coverage_counts_components_without_automation(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $a = Component::create(['name' => 'a', 'source' => 'check']);
        Check::create(['component_id' => $a->id, 'type' => 'http', 'target' => 'https://example.test/', 'enabled' => true]);
        Component::create(['name' => 'b', 'source' => 'manual']);
        Component::create(['name' => 'c', 'source' => 'manual']);

        $checks = collect(app(PageHealth::class)->checks($admin))->keyBy('key');

        $this->assertSame('warn', $checks['checks']['state']);
        $this->assertSame('1 of 3 components; 2 rely on someone noticing', $checks['checks']['detail']);
    }

    public function test_a_new_page_shows_the_ready_steps_and_a_ready_page_does_not(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $draft = StatusPage::create(['name' => 'Draft page', 'slug' => 'draft']);

        $this->actingAs($admin)->get('/admin/pages/'.$draft->id.'/overview')
            ->assertOk()->assertSee('Get this page ready')->assertSee('Publish the page')
            ->assertSee('No components yet');

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.net', 'mail.from.address' => 'status@example.net']);
        $this->onPage($this->other, fn () => Component::create(['name' => 'harbor-api']));

        $this->get('/admin/pages/'.$this->other->id.'/overview')->assertOk()->assertDontSee('Get this page ready');
        $this->assertSame([], $this->onPage($this->other, fn () => app(PageHealth::class)->readiness($admin, $this->other)));
    }

    public function test_the_ready_steps_can_be_closed_and_stay_closed_for_that_person_on_that_page(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $colleague = User::factory()->create(['role' => UserRole::Admin]);
        $draft = StatusPage::create(['name' => 'Draft page', 'slug' => 'draft']);
        $second = StatusPage::create(['name' => 'Second draft', 'slug' => 'second']);
        $overview = '/admin/pages/'.$draft->id.'/overview';

        $this->actingAs($admin)->get($overview)->assertOk()
            ->assertSee('Get this page ready')
            ->assertSee(route('admin.notes.dismiss', 'overview.ready.'.$draft->id), false)
            ->assertSee('Hide this checklist');

        $this->postJson(route('admin.notes.dismiss', 'overview.ready.'.$draft->id))->assertNoContent();

        // Gone after a reload, and after signing out and in again: it is stored with the account.
        $this->get($overview)->assertOk()->assertDontSee('Get this page ready');
        $this->post('/admin/logout');
        $this->actingAs($admin->fresh())->get($overview)->assertOk()->assertDontSee('Get this page ready');

        // Another page keeps its own checklist, and so does a colleague on this one.
        $this->get('/admin/pages/'.$second->id.'/overview')->assertOk()->assertSee('Get this page ready');
        $this->actingAs($colleague)->get($overview)->assertOk()->assertSee('Get this page ready');

        // The profile names it, and brings it back.
        $this->actingAs($admin->fresh())->get(route('admin.profile'))->assertOk()
            ->assertSee('Get this page ready')->assertDontSee('overview.ready.'.$draft->id.'</span>', false);
        $this->post(route('admin.notes.restore-one', 'overview.ready.'.$draft->id));
        $this->get($overview)->assertOk()->assertSee('Get this page ready');
    }

    public function test_a_hidden_update_notice_reads_as_words_on_the_profile(): void
    {
        $groups = Notes::hiddenByPage(['update.available.1.4.3', 'something.unknown']);

        $this->assertSame('Update notice', $groups['Updates']['notes'][0]['title']);
        $this->assertSame('something.unknown', $groups['Elsewhere']['notes'][0]['title']);
    }

    public function test_health_points_at_service_names_visitors_would_not_use(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        Component::create(['name' => 'Website']);
        $checks = collect(app(PageHealth::class)->checks($admin))->keyBy('key');
        $this->assertArrayNotHasKey('names', $checks->all());

        Component::create(['name' => 'pharos-install.php']);
        Component::create(['name' => 'status.example.com']);
        $hidden = ComponentGroup::create(['name' => 'Back office', 'visible' => false]);
        Component::create(['name' => 'https://intranet.example', 'component_group_id' => $hidden->id]);

        $names = collect(app(PageHealth::class)->checks($admin))->keyBy('key')['names'];
        $this->assertSame('warn', $names['state']);
        $this->assertSame('Some service names look technical (pharos-install.php, status.example.com). Name services the way visitors know them.', $names['detail']);
        $this->assertStringEndsWith('/admin/components', (string) $names['url']);

        foreach (['api/v2', 'HTTP check', '192.0.2.10', 'db01:5432', 'backup.sh'] as $technical) {
            $this->assertTrue(PageHealth::looksTechnical($technical), $technical);
        }
        foreach (['Website', 'Customer portal', 'Mail (EU)', 'API v2.1'] as $plain) {
            $this->assertFalse(PageHealth::looksTechnical($plain), $plain);
        }
    }

    public function test_health_says_why_visitors_cannot_subscribe(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $line = fn () => collect(app(PageHealth::class)->checks($admin))->keyBy('key')['subscriptions'];

        // The suite sends mail to an array, which reaches nobody.
        $this->assertSame('Visitors cannot get notified by email: mail is not set up.', $line()['detail']);
        $this->assertSame('warn', $line()['state']);

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.net', 'mail.from.address' => 'status@example.net']);
        $this->assertSame('good', $line()['state']);

        Subscriptions::set(false);
        $this->assertSame('Visitors cannot get notified by email: subscribing is switched off.', $line()['detail']);
        $this->assertSame('off', $line()['state']);

        Subscriptions::set(true);
        Setting::put('page.show_subscribe', '0');
        $this->assertSame('Visitors cannot get notified by email: subscribing is switched off.', $line()['detail']);
        $this->assertStringEndsWith('/admin/status-page', (string) $line()['url']);
    }

    public function test_status_pages_manage_opens_the_overview(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)->get('/admin/pages')->assertOk()
            ->assertSee('href="'.route('page.admin.overview', ['statusPage' => $this->other->id]).'"', false);
    }

    /** Review U2: the admin strip uses the public page's tones and words. */
    public function test_the_availability_legend_matches_the_public_page(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $component = Component::create(['name' => 'Docs']);
        UptimeDay::create(['component_id' => $component->id, 'day' => Carbon::today()->subDay(), 'up_seconds' => 86340, 'down_seconds' => 60]);

        $this->actingAs($admin)->get('/admin/overview')->assertOk()
            ->assertSeeInOrder(['Fully up', 'Brief blip (under 5 min)', 'Slow', 'Disruption', 'Outage', 'Not measured'])
            ->assertDontSee('Below 99.99%')
            ->assertSee('class="s-t"', false);
    }
}
