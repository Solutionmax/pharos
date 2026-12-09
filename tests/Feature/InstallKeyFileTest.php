<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InitialSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * QA of 1.5.0-beta.1: `docker exec ... php artisan` as root made the key file
 * root's, and the installer answered 500 from then on. The tests run as root,
 * so a folder in the place of the file stands in for one the website cannot open.
 */
class InstallKeyFileTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('pharos.setup_key', null);
        $this->dir = storage_path('framework/testing/setup-key-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function keyAt(string $path): void
    {
        $this->app->instance(InitialSetup::class, new class($path) extends InitialSetup
        {
            public function __construct(private string $at) {}

            public function path(): string
            {
                return $this->at;
            }
        });
    }

    private function form(): array
    {
        return [
            'setup_key' => 'anything',
            'site' => 'Acme Hosting',
            'name' => 'Raymon',
            'email' => 'raymon@example.net',
            'password' => 'correct-horse-battery-staple',
            'password_confirmation' => 'correct-horse-battery-staple',
        ];
    }

    public function test_the_key_is_made_once_and_read_back(): void
    {
        $this->keyAt($this->dir.'/private/setup-key');

        $key = app(InitialSetup::class)->key();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        $this->assertSame($key, app(InitialSetup::class)->key());
        $this->assertSame($key, file_get_contents($this->dir.'/private/setup-key'));
    }

    public function test_a_key_file_the_website_cannot_open_says_what_to_do_instead_of_a_500(): void
    {
        $path = $this->dir.'/setup-key';
        mkdir($path);
        $this->keyAt($path);

        $this->get('/admin/install')->assertOk()
            ->assertSee('Pharos cannot open its installation key file')
            ->assertSee($path)
            ->assertSee('In Docker, restarting the containers fixes this.');
    }

    public function test_sending_the_form_then_returns_to_it_with_that_message(): void
    {
        $path = $this->dir.'/setup-key';
        mkdir($path);
        $this->keyAt($path);

        $this->from('/admin/install')->post('/admin/install', $this->form())
            ->assertRedirect('/admin/install')
            ->assertSessionHasErrors('setup_key')
            ->assertSessionHasInput('site', 'Acme Hosting');

        $this->assertSame(0, User::count());
    }

    public function test_a_folder_that_cannot_be_made_is_no_500_either(): void
    {
        // A file where the folder should be: mkdir fails, as it does in a storage folder root owns.
        file_put_contents($this->dir.'/private', '');
        $this->keyAt($this->dir.'/private/setup-key');

        $this->get('/admin/install')->assertOk()
            ->assertSee('Pharos cannot open its installation key file');
    }
}
