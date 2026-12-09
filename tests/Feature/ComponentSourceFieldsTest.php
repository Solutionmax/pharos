<?php

namespace Tests\Feature;

use App\Enums\CheckType;
use App\Enums\UserRole;
use App\Models\Check;
use App\Models\Component;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The component form showed every check field for every source: Kuma and API components
 * offered a target and limits that did nothing, and no address to call.
 */
class ComponentSourceFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    }

    private function form(Component $component): string
    {
        return (string) $this->get('/admin/components/'.$component->id.'/edit')->assertOk()->getContent();
    }

    /** A field is hidden when it, or any element around it, carries the hidden attribute. */
    private function assertFieldHidden(string $html, string $id, bool $hidden = true): void
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $node = $dom->getElementById($id);
        $this->assertNotNull($node, $id);
        $isHidden = false;
        for (; $node instanceof \DOMElement; $node = $node->parentNode) {
            $isHidden = $isHidden || $node->hasAttribute('hidden');
        }
        $this->assertSame($hidden, $isHidden, $id.($hidden ? ' should be hidden' : ' should show'));
    }

    public function test_a_kuma_component_shows_its_address_and_no_check_fields(): void
    {
        $kuma = Component::create(['name' => 'Checkout', 'source' => 'kuma']);
        $html = $this->form($kuma);

        $this->assertStringContainsString('Address for Uptime Kuma', $html);
        $this->assertStringContainsString('/api/v1/integrations/kuma/'.$kuma->id.'</code>', $html);
        foreach (['check_type', 'check_interval', 'check_target', 'slow_ms'] as $field) {
            $this->assertFieldHidden($html, $field);
        }
    }

    public function test_an_api_component_shows_the_call_that_sets_it(): void
    {
        $api = Component::create(['name' => 'Batch', 'source' => 'webhook']);
        $html = $this->form($api);

        $this->assertStringContainsString('Address for the API', $html);
        $this->assertStringContainsString('/api/v1/components/'.$api->id.'</code>', $html);
        $this->assertFieldHidden($html, 'check_target');
    }

    public function test_an_http_check_hides_the_dns_fields_and_a_tcp_check_the_expected_text(): void
    {
        $web = Component::create(['name' => 'Website', 'source' => 'check']);
        Check::create(['component_id' => $web->id, 'type' => CheckType::Http, 'target' => 'https://example.net', 'interval_seconds' => 60]);
        $html = $this->form($web);
        $this->assertFieldHidden($html, 'check_target', false);
        $this->assertFieldHidden($html, 'expected_keyword', false);
        $this->assertFieldHidden($html, 'dns_expected');

        $web->check->update(['type' => CheckType::Tcp, 'target' => 'mail.example.net:993']);
        $html = $this->form($web->fresh());
        $this->assertFieldHidden($html, 'expected_keyword');
        $this->assertFieldHidden($html, 'dns_expected');
        $this->assertFieldHidden($html, 'slow_ms', false);
    }

    public function test_a_heartbeat_keeps_its_interval_and_address_but_no_target(): void
    {
        $job = Component::create(['name' => 'Nightly job', 'source' => 'heartbeat']);
        Check::create(['component_id' => $job->id, 'type' => CheckType::Heartbeat, 'target' => 'hb_abc', 'interval_seconds' => 3600]);
        $html = $this->form($job);

        $this->assertFieldHidden($html, 'check_interval', false);
        $this->assertFieldHidden($html, 'check_target');
        $this->assertStringContainsString('heartbeat/hb_abc', $html);
    }

    public function test_a_new_component_says_where_its_address_appears(): void
    {
        $this->get('/admin/components/create')->assertOk()
            ->assertSee('Save the component first: its address appears here.');
    }
}
