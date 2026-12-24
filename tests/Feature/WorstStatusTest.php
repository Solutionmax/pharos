<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\ComponentRecovery;
use App\Services\PageOverview;
use App\Services\PageStatus;
use App\Services\SignInStatus;
use App\Services\StatusTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Planned work never hides trouble: maintenance has the highest value (5), not the highest weight. */
class WorstStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_maintenance_weighs_less_than_any_trouble_and_more_than_nothing(): void
    {
        $this->assertSame(ComponentStatus::Operational, ComponentStatus::worst([]));
        $this->assertSame(ComponentStatus::UnderMaintenance, ComponentStatus::worst([ComponentStatus::UnderMaintenance, ComponentStatus::Operational]));
        foreach ([ComponentStatus::PerformanceIssues, ComponentStatus::PartialOutage, ComponentStatus::MajorOutage] as $trouble) {
            $this->assertSame($trouble, ComponentStatus::worst([ComponentStatus::UnderMaintenance, $trouble, ComponentStatus::Operational]));
        }
    }

    public function test_an_outage_beside_planned_work_is_what_every_overall_status_says(): void
    {
        User::factory()->create(['role' => 'admin']);
        $group = ComponentGroup::create(['name' => 'Hosting', 'visible' => true]);
        $work = Component::create(['name' => 'web-03', 'component_group_id' => $group->id, 'status' => ComponentStatus::UnderMaintenance]);
        Component::create(['name' => 'Mail', 'component_group_id' => $group->id, 'status' => ComponentStatus::MajorOutage]);
        Maintenance::create(['title' => 'Disk swap', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'started_at' => now()->subHour()])
            ->components()->attach($work->id);

        $this->getJson('/status.json')->assertJsonPath('status', 'major_outage')->assertJsonPath('groups.0.status', 'major_outage');
        $this->getJson('/widget.json')->assertJsonPath('status', ComponentStatus::MajorOutage->value);
        $this->get('/badges/groups/'.$group->id.'.svg')->assertSee('Hosting: Major outage');
        $this->assertSame(ComponentStatus::MajorOutage, app(PageOverview::class)->build()['worst']);
        $this->assertSame([StatusPage::defaultId() => ComponentStatus::MajorOutage], PageStatus::worstByPage());
        $this->assertSame('b', app(SignInStatus::class)->read(false)['tone'] ?? null);

        // The headline as well: without a reported incident it named the planned work.
        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<section class="now is-b[^>]*>.*?Major outage.*?<\/section>/s', $html);
    }

    public function test_planned_work_alone_is_still_the_headline(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Component::create(['name' => 'web-03', 'status' => ComponentStatus::UnderMaintenance]);
        Maintenance::create(['title' => 'Disk swap', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'started_at' => now()->subHour()]);

        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<section class="now is-m[^>]*>.*?Disk swap.*?<\/section>/s', $html);
        $this->getJson('/status.json')->assertJsonPath('status', 'under_maintenance');
        $this->actingAs($admin)->get('/admin/overview')->assertOk()->assertSee('Under maintenance');
    }

    /** One incident can hold a component under maintenance beside one that is down. */
    public function test_an_incident_carries_its_worst_trouble_and_not_its_maintenance(): void
    {
        [$work, $mail] = [Component::create(['name' => 'web-03']), Component::create(['name' => 'Mail'])];
        $both = $this->incident('Mail is down', [$work->id => 5, $mail->id => 4]);
        $this->assertSame('b', StatusTimeline::tone($both));
        $this->assertSame('b', StatusTimeline::tone($this->incident('Down', [$mail->id => 4])));
        $this->assertSame('m', StatusTimeline::tone($this->incident('Work', [$work->id => 5])));
        $this->assertSame('p', StatusTimeline::tone($this->incident('No component', [])));
    }

    public function test_a_component_goes_back_to_the_worst_that_is_still_open(): void
    {
        $mail = Component::create(['name' => 'Mail', 'status' => ComponentStatus::MajorOutage]);
        $this->incident('Work', [$mail->id => 5]);
        $this->incident('Down', [$mail->id => 4]);
        $solved = $this->incident('Slow', [$mail->id => 2]);

        $this->assertSame(ComponentStatus::MajorOutage, ComponentRecovery::statusAfter($mail, $solved));
    }

    /** @param array<int, int> $statuses component id => status */
    private function incident(string $name, array $statuses): Incident
    {
        $incident = Incident::create(['name' => $name, 'status' => IncidentStatus::Investigating, 'impact' => 'major', 'visibility' => 'public', 'occurred_at' => now()]);
        $incident->components()->attach(array_map(fn (int $status) => ['status' => $status], $statuses));

        return $incident;
    }
}
