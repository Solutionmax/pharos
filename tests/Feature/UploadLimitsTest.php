<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\Admin\BrandingController;
use App\Models\User;
use App\Services\CachetImporter;
use App\Support\UploadLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * QA of 1.5.0-beta.1: the Cachet import promised 4 MB where PHP in the image took
 * 2 MB, and a 20 MB logo was dropped by PHP with the rest of the form, without a
 * word. The image now takes what the app promises, and whatever PHP still drops
 * (a zip install on a host with lower limits) is said out loud.
 */
class UploadLimitsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
    }

    /** An upload PHP refused for its size, as PHP hands it to the app: no file, only the error. */
    private function droppedBySize(string $name): UploadedFile
    {
        return new UploadedFile('/nonexistent/'.$name, $name, null, UPLOAD_ERR_INI_SIZE, true);
    }

    private function megabytes(string $ini): int
    {
        preg_match('/^(\d+)M$/', $ini, $match);

        return (int) ($match[1] ?? 0) * 1024 * 1024;
    }

    public function test_php_in_the_docker_image_takes_every_upload_the_app_promises(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
        $this->assertMatchesRegularExpression('/upload_max_filesize=(\d+M)/', $dockerfile);
        $this->assertMatchesRegularExpression('/post_max_size=(\d+M)/', $dockerfile);
        preg_match('/upload_max_filesize=(\d+M)/', $dockerfile, $file);
        preg_match('/post_max_size=(\d+M)/', $dockerfile, $post);
        // Shown, PHP's warning about a form over the limit went out before any header, as a 200.
        $this->assertStringContainsString('display_errors=Off', $dockerfile);

        $file = $this->megabytes($file[1]);
        $post = $this->megabytes($post[1]);
        $branding = array_sum(array_map(fn (array $spec) => $spec['max_kb'] * 1024, BrandingController::UPLOADS));

        // Above the largest promise, so a file just over it meets the app's own message.
        $this->assertGreaterThan(CachetImporter::MAX_BYTES, $file);
        foreach (BrandingController::UPLOADS as $spec) {
            $this->assertGreaterThan($spec['max_kb'] * 1024, $file);
        }
        // The whole form around the largest file, and all three pictures of Branding at once.
        $this->assertGreaterThan($file, $post);
        $this->assertGreaterThan($branding, $post);
    }

    public function test_sizes_read_the_way_people_write_them(): void
    {
        $this->assertSame('4 MB', UploadLimit::human(4 * 1024 * 1024));
        $this->assertSame('2 MB', UploadLimit::human(2 * 1024 * 1024));
        $this->assertSame('1.5 MB', UploadLimit::human(1536 * 1024));
        $this->assertSame('512 KB', UploadLimit::human(512 * 1024));
        $this->assertSame(UploadLimit::server(), UploadLimit::for(PHP_INT_MAX));
        $this->assertSame(1024, UploadLimit::for(1024));
    }

    public function test_the_cachet_import_names_the_limit_this_server_really_has(): void
    {
        $limit = UploadLimit::human(UploadLimit::for(CachetImporter::MAX_BYTES));

        $this->actingAs($this->admin)->get('/admin/integrations/cachet')->assertOk()
            ->assertSee("Cachet JSON export (maximum {$limit})");
    }

    public function test_an_export_php_dropped_for_its_size_says_so_with_the_limit(): void
    {
        $limit = UploadLimit::human(UploadLimit::for(CachetImporter::MAX_BYTES));

        $this->actingAs($this->admin)->from('/admin/integrations/cachet')
            ->post('/admin/integrations/cachet/preview', ['export' => $this->droppedBySize('cachet.json')])
            ->assertRedirect('/admin/integrations/cachet')
            ->assertSessionHasErrors(['export' => "This file is too large. The limit is {$limit}."]);
    }

    public function test_a_logo_php_dropped_for_its_size_says_so_with_the_limit(): void
    {
        $this->actingAs($this->admin)->from('/admin/branding')
            ->put('/admin/branding', ['name' => 'Northwind', 'accent' => '#b8532f', 'logo' => $this->droppedBySize('logo.png')])
            ->assertRedirect('/admin/branding')
            ->assertSessionHasErrors(['logo' => 'This file is too large. The limit is '.UploadLimit::human(UploadLimit::for(512 * 1024)).'.'])
            ->assertSessionHasInput('name', 'Northwind');
    }

    public function test_a_form_over_the_post_limit_gets_a_page_that_says_what_happened(): void
    {
        // PHP empties a body above post_max_size before Pharos sees it; the framework
        // recognises it by its length. It used to answer with a bare "413" page.
        $this->actingAs($this->admin)
            ->call('PUT', '/admin/branding', [], [], [], [
                'CONTENT_LENGTH' => (string) (64 * 1024 * 1024),
                'HTTP_REFERER' => url('/admin/branding'),
            ])
            ->assertStatus(413)
            ->assertSee('Error 413')
            ->assertSee('That upload is too large')
            ->assertSee(UploadLimit::human(UploadLimit::server()))
            ->assertSee('href="'.url('/admin/branding').'"', false)
            ->assertSee('Go back');
    }

    public function test_the_back_link_never_leads_to_another_site(): void
    {
        $this->call('POST', '/admin/install', [], [], [], [
            'CONTENT_LENGTH' => (string) (64 * 1024 * 1024),
            'HTTP_REFERER' => 'https://elsewhere.example/form',
        ])
            ->assertStatus(413)
            ->assertDontSee('elsewhere.example');
    }
}
