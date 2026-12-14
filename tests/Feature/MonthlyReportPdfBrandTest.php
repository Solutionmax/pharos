<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Component;
use App\Models\Incident;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\UptimeDay;
use App\Models\User;
use App\Services\Branding;
use App\Services\Localization;
use App\Services\MonthlyUptimeReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\Support\GrantsBrandPack;
use Tests\Support\ReadsPdfImages;
use Tests\TestCase;

/**
 * The monthly report PDF in the style of the Reports screen: with the Brand pack
 * the uploaded logo heads every page, without it the page name does; and the
 * figures are the admin's, with only public incidents counted for a visitor.
 */
class MonthlyReportPdfBrandTest extends TestCase
{
    use GrantsBrandPack, ReadsPdfImages, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        StatusPage::default()->update(['name' => 'Northwind Hosting']);
        // Enough services for a second page, so the header is seen to repeat.
        for ($i = 1; $i <= 9; $i++) {
            $component = Component::create(['name' => 'web-0'.$i, 'position' => $i]);
            UptimeDay::create(['component_id' => $component->id, 'day' => '2026-09-01', 'up_seconds' => 86400, 'down_seconds' => 0]);
        }
    }

    public function test_with_the_brand_pack_the_logo_heads_every_page(): void
    {
        $this->grantBrandPack();
        $this->upload('brand/pages/1/logo.png', $this->logoPng(120, 30));

        [$data, $pdf] = $this->download('/reports.pdf?month=2026-09');

        $this->assertSame(Storage::disk('public')->path('brand/pages/1/logo.png'), $data['logo']);
        $html = view('public.report-pdf', $data)->render();
        $this->assertStringContainsString('<img src="file://'.$data['logo'].'"', $html);
        $images = $this->pdfImages($pdf);
        $this->assertGreaterThan(1, count($images), 'a report of two pages draws the logo twice');
        $this->assertSame(range(1, count($images)), array_column($images, 'page'));
        $this->assertSame([[120, 30]], array_values(array_unique(array_map(fn ($image) => [$image['width'], $image['height']], $images), SORT_REGULAR)));
    }

    public function test_without_a_key_the_page_name_heads_the_pdf_and_no_picture(): void
    {
        // The upload stays on disk when a key goes; it is not shown.
        $this->upload('brand/pages/1/logo.png', $this->logoPng(120, 30));

        [$data, $pdf] = $this->download('/reports.pdf?month=2026-09');

        $this->assertNull($data['logo']);
        $html = view('public.report-pdf', $data)->render();
        $this->assertStringContainsString('<div class="brand">Northwind Hosting</div>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertSame([], $this->pdfImages($pdf));
    }

    public function test_a_logo_path_is_only_given_with_the_key_and_a_file(): void
    {
        $branding = app(Branding::class);
        $this->assertNull($branding->logoPath(), 'nothing uploaded');

        $this->upload('brand/pages/1/logo.png', $this->logoPng(120, 30));
        $this->assertNull($branding->logoPath(), 'no key');

        $this->grantBrandPack();
        $this->assertSame(Storage::disk('public')->path('brand/pages/1/logo.png'), $branding->logoPath());

        Storage::disk('public')->delete('brand/pages/1/logo.png');
        $this->assertNull($branding->logoPath(), 'the file is gone');
    }

    public function test_a_webp_logo_is_drawn_where_php_can_read_webp(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD without WebP: no WebP to upload.');
        }
        $this->grantBrandPack();
        $image = imagecreatetruecolor(90, 30);
        ob_start();
        imagewebp($image);
        $this->upload('brand/pages/1/logo.webp', (string) ob_get_clean());

        [$data, $pdf] = $this->download('/reports.pdf?month=2026-09');

        // Dompdf turns a WebP into a PNG through GD; without imagecreatefromwebp() the name stands in.
        $drawn = function_exists('imagecreatefromwebp');
        $this->assertSame($drawn ? Storage::disk('public')->path('brand/pages/1/logo.webp') : null, $data['logo']);
        $this->assertSame($drawn, $this->pdfImages($pdf) !== []);
    }

    public function test_a_file_that_is_no_picture_falls_back_to_the_page_name(): void
    {
        $this->grantBrandPack();
        $this->upload('brand/pages/1/logo.png', 'not a picture');

        [$data, $pdf] = $this->download('/reports.pdf?month=2026-09');

        $this->assertNull($data['logo']);
        $this->assertSame([], $this->pdfImages($pdf));
    }

    public function test_the_public_pdf_counts_public_incidents_and_the_admin_pdf_all_of_them(): void
    {
        foreach ([['2026-09-05 10:00:00', 'public'], ['2026-09-07 10:00:00', 'public'], ['2026-09-08 10:00:00', 'internal'], ['2026-08-30 10:00:00', 'public']] as [$at, $visibility]) {
            Incident::create(['name' => 'Down', 'status' => 4, 'occurred_at' => $at, 'resolved_at' => $at, 'visibility' => $visibility]);
        }

        [$public] = $this->download('/reports.pdf?month=2026-09');
        $this->assertSame(2, $public['notes']['incidents']);

        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        [$admin] = $this->download('/admin/reports.pdf?month=2026-09');
        $this->assertSame(3, $admin['notes']['incidents']);

        $reports = app(MonthlyUptimeReport::class);
        $report = $reports->build('2026-09');
        $this->assertSame(3, $reports->adminNotes($report)['incidents']);
        $this->assertSame(2, $reports->adminNotes($report, publicIncidents: true)['incidents']);
    }

    public function test_the_pdf_shows_the_admin_figures_with_time_written_as_time(): void
    {
        [$data] = $this->download('/reports.pdf?month=2026-09');

        $this->assertSame(100.0, $data['notes']['uptime']);
        $this->assertSame(9, $data['notes']['with_data']);
        $this->assertCount(30, $data['notes']['days'][Component::first()->id]);
        $html = view('public.report-pdf', $data)->render();
        $this->assertStringContainsString('September 2026', $html);
        $this->assertStringContainsString('<td class="">1 d</td>', $html);
        $this->assertStringContainsString('<td class="">29 d</td>', $html);
        $this->assertStringNotContainsString('86,400', $html);
        $this->assertStringContainsString('the CSV has the exact seconds', $html);
    }

    public function test_the_new_sentence_is_translated(): void
    {
        $key = 'Per day has one cell for every day of the month, coloured by the time lost that day. Up, Down, Maintenance and Not measured are rounded to the minute; the CSV has the exact seconds.';
        foreach (array_keys(Localization::LANGUAGES) as $locale) {
            $lines = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey($key, $lines, "missing in $locale.json");
        }
    }

    private function upload(string $path, string $contents): void
    {
        Storage::disk('public')->put($path, $contents);
        Setting::put('brand.logo_path', $path);
    }

    /** @return array{0: array<string, mixed>, 1: string} what the PDF view was given, and the PDF */
    private function download(string $url): array
    {
        $data = [];
        View::composer('public.report-pdf', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $pdf = (string) $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();

        return [$data, $pdf];
    }
}
