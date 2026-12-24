<?php

namespace Tests\Feature;

use App\Models\BackupDestination;
use App\Models\User;
use App\Services\BackupArchive;
use App\Services\BackupFailed;
use App\Services\RemoteBackup;
use App\Services\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\TestCase;

/**
 * A new destination could only be tried with a full backup: minutes of work, and a
 * failure that read like the backup itself had broken. Test connects, writes a small
 * file, reads it back and removes it.
 */
class BackupDestinationTestTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pharos-dest-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function destination(): BackupDestination
    {
        return BackupDestination::create(['name' => 'NAS at the office', 'driver' => 'sftp', 'enabled' => true,
            'configuration' => ['host' => 'backup.example.net', 'username' => 'pharos', 'fingerprint' => 'SHA256:'.str_repeat('A', 43)],
            'credentials' => ['password' => 'secret-value'], 'last_error' => 'Backup failed. Disk full.']);
    }

    /** The destination is a local folder, or the connection fails with $failure. */
    private function storage(?\Throwable $failure = null): void
    {
        $dir = $this->dir;
        $this->app->bind(RemoteBackup::class, fn ($app) => new class($app->make(BackupArchive::class), $app->make(SafeHttp::class), $dir, $failure) extends RemoteBackup
        {
            public function __construct($archive, $safe, private string $dir, private ?\Throwable $failure)
            {
                parent::__construct($archive, $safe);
            }

            public function filesystem(BackupDestination $destination, int $maxReadBytes = 16777216, ?float $deadline = null): Filesystem
            {
                if ($this->failure) {
                    throw $this->failure;
                }

                return new Filesystem(new LocalFilesystemAdapter($this->dir));
            }
        });
    }

    public function test_a_passing_test_writes_reads_and_removes_a_small_file(): void
    {
        $this->storage();
        $d = $this->destination();

        $this->post('/admin/backup-destinations/'.$d->id.'/test')->assertRedirect()
            ->assertSessionHas('status', 'Test passed: Pharos can write to NAS at the office.');

        $this->assertSame([], array_values(array_diff(scandir($this->dir), ['.', '..'])), 'the test file is removed');
        $d->refresh();
        $this->assertNotNull($d->tested_at);
        $this->assertNull($d->test_error);
        $this->assertSame('Backup failed. Disk full.', $d->last_error, 'a test leaves the backup status alone');
        $this->get('/admin/system-monitoring')->assertOk()
            ->assertSee('Test passed, '.$d->tested_at->format('H:i').'.', false)
            ->assertSee('Connected, wrote and removed a 1 KB test file in', false);
    }

    public function test_a_failing_test_names_its_reason_and_keeps_secrets_out(): void
    {
        $this->storage(new BackupFailed('The SFTP server refused the login for pharos with secret-value.'));
        $d = $this->destination();

        $this->post('/admin/backup-destinations/'.$d->id.'/test')->assertRedirect()
            ->assertSessionHasErrors(['destination' => 'Test failed. The reason is on the destination.']);

        $d->refresh();
        $this->assertSame('The SFTP server refused the login for pharos with [redacted].', $d->test_error);
        $this->get('/admin/system-monitoring')->assertOk()
            ->assertSee('Test failed, '.$d->tested_at->format('H:i').'.', false)
            ->assertSee('refused the login for pharos')
            ->assertDontSee('secret-value');
    }

    public function test_only_an_installation_admin_can_test(): void
    {
        $d = $this->destination();
        $this->actingAs(User::factory()->create(['role' => 'user']))
            ->post('/admin/backup-destinations/'.$d->id.'/test')->assertForbidden();
    }

    public function test_every_destination_has_a_test_button(): void
    {
        $d = $this->destination();
        $this->get('/admin/system-monitoring')->assertOk()
            ->assertSee('action="'.route('admin.backup-destinations.test', $d).'"', false);
    }
}
