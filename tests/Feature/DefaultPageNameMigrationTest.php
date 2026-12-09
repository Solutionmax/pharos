<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\StatusPage;
use App\Services\PageContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Installed before the fix, the default page kept the placeholder "Status page"
 * while the name typed in the installer went to the brand only. The feed, the
 * widget, incident pages and reports showed the placeholder.
 */
class DefaultPageNameMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_09_120000_name_the_default_page_after_the_installation.php'))->up();
    }

    public function test_the_placeholder_takes_the_name_from_the_installer(): void
    {
        Setting::put('brand.name', 'QA5 Status');

        $this->migrate();

        $this->assertSame('QA5 Status', StatusPage::default()->name);
    }

    public function test_a_page_someone_named_keeps_its_name(): void
    {
        Setting::put('brand.name', 'QA5 Status');
        StatusPage::default()->update(['name' => 'Customer portal']);

        $this->migrate();

        $this->assertSame('Customer portal', StatusPage::default()->name);
    }

    public function test_without_a_brand_name_nothing_changes(): void
    {
        $this->migrate();

        $this->assertSame(StatusPage::UNNAMED, StatusPage::default()->name);
    }

    public function test_other_pages_are_left_alone(): void
    {
        $other = StatusPage::create(['name' => StatusPage::UNNAMED, 'slug' => 'other']);
        app(PageContext::class)->run($other->id, fn () => Setting::put('brand.name', 'Other brand'));

        $this->migrate();

        $this->assertSame(StatusPage::UNNAMED, $other->fresh()->name);
    }
}
