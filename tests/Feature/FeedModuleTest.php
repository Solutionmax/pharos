<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Component;
use App\Models\Setting;
use App\Models\User;
use App\Services\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeedModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->create(['role' => UserRole::Admin]);
        Component::create(['name' => 'Web']);
    }

    public function test_the_feed_is_public_by_default(): void
    {
        $this->assertTrue(app(Branding::class)->module('page.show_feed'));
        $this->get('/')->assertOk()->assertSee('/feed.xml"', false);
        $this->get('/feed.xml')->assertOk();
    }

    public function test_switched_off_the_link_is_gone_and_the_address_is_closed(): void
    {
        Setting::put('page.show_feed', '0');

        $this->get('/')->assertOk()->assertDontSee('/feed.xml"', false)->assertSee('Monthly reports');
        $this->get('/feed.xml')->assertNotFound();
    }

    public function test_the_switch_is_on_the_sections_screen(): void
    {
        $this->actingAs(User::first())->get('/admin/status-page')->assertOk()->assertSee('modules[page.show_feed]', false);
    }
}
