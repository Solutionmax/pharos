<?php

namespace Tests\Feature;

use App\Models\BackupDestination;
use App\Models\User;
use App\Services\BackupArchive;
use App\Services\BackupFailed;
use App\Services\MysqlDump;
use App\Services\RemoteBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class RemoteBackupTest extends TestCase
{
    use RefreshDatabase;

    public function test_credentials_are_encrypted_and_never_serialized(): void
    {
        $d = BackupDestination::create(['name' => 'Private', 'driver' => 'sftp', 'configuration' => ['host' => 'backup.example.net'], 'credentials' => ['password' => 'secret-value']]);
        $this->assertStringNotContainsString('secret-value', $d->getRawOriginal('credentials'));
        $this->assertSame('secret-value', $d->credentials['password']);
        $this->assertArrayNotHasKey('credentials', $d->toArray());
    }

    public function test_global_authority_and_secret_validation_do_not_echo_credentials(): void
    {
        $reader = User::factory()->create(['role' => 'user']);
        $this->actingAs($reader)->get('/admin/system-monitoring')->assertForbidden();
        $this->actingAs($reader)->post('/admin/backup-destinations', ['name' => 'X', 'driver' => 'sftp'])->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/backup-destinations', ['name' => 'X', 'driver' => 'sftp', 'host' => '127.0.0.1', 'username' => 'a', 'password' => 'never-flash', 'fingerprint' => 'ab'])->assertSessionHasErrors();
        $this->assertStringNotContainsString('never-flash', json_encode(session()->getOldInput()));
    }

    /** "The endpoint field must be a valid URL." for http://s3.lan:8333, which is one. */
    public function test_an_http_s3_endpoint_is_refused_for_what_it_is(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/backup-destinations', ['name' => 'MinIO', 'driver' => 's3', 'endpoint' => 'http://s3.example.net:8333',
            'region' => 'us-east-1', 'bucket' => 'backups', 'key' => 'k', 'secret' => 's'])
            ->assertSessionHasErrors(['endpoint' => 'Use an HTTPS endpoint, starting with https://.']);
    }

    /** A second backup while one runs (or a lock a restore brought back) did nothing, without a word. */
    public function test_a_backup_that_cannot_start_says_another_one_runs(): void
    {
        $d = BackupDestination::create(['name' => 'S3', 'driver' => 's3', 'configuration' => ['bucket' => 'b', 'region' => 'us-east-1'], 'credentials' => ['key' => 'k', 'secret' => 's']]);
        $lock = Cache::lock('pharos:remote-backup', 600);
        $this->assertTrue($lock->get());
        try {
            $this->assertFalse(app(RemoteBackup::class)->run($d));
        } finally {
            $lock->release();
        }
        $this->assertSame('Another backup is still running. Try again in a few minutes.', $d->fresh()->last_error);
    }

    public function test_consistent_sqlite_snapshot_and_private_files_are_in_archive(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'backup-source');
        $db = new \SQLite3($source);
        $db->exec('PRAGMA journal_mode=WAL; CREATE TABLE evidence(value TEXT); INSERT INTO evidence VALUES ("retained");');
        $archive = app(BackupArchive::class)->create($source);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($archive) === true);
        $snapshot = tempnam(sys_get_temp_dir(), 'snapshot');
        file_put_contents($snapshot, $zip->getFromName('database/database.sqlite'));
        $copy = new \SQLite3($snapshot);
        $this->assertSame('retained', $copy->querySingle('SELECT value FROM evidence'));
        $this->assertSame('ok', $copy->querySingle('PRAGMA integrity_check'));
        $this->assertNotFalse($zip->getFromName('composer.json'));
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $this->assertFalse(str_starts_with($name, 'storage/app/private/'), $name);
            $this->assertFalse(str_starts_with($name, 'vendor/'), $name);
            $this->assertFalse(str_starts_with($name, '.git/'), $name);
        }$zip->close();
        $copy->close();
        $db->close();
        unlink($source);
        unlink($snapshot);
        unlink($archive);
    }

    /** The web installer writes mysql for both; whoever fills in .env by hand can choose mariadb. */
    public function test_a_mariadb_connection_is_backed_up_like_mysql(): void
    {
        $dump = new class extends MysqlDump
        {
            public function snapshot(string $path, array $config): void
            {
                file_put_contents($path, '-- dump of '.$config['database']."\n");
            }
        };
        $default = config('database.default');
        config(['database.connections.maria' => ['driver' => 'mariadb', 'database' => 'pharos', 'prefix' => ''], 'database.default' => 'maria']);
        try {
            $archive = (new BackupArchive($dump))->create(includeEnv: false);
        } finally {
            config(['database.default' => $default]);
        }
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($archive) === true);
        $sql = (string) $zip->getFromName('database/database.sql');
        $zip->close();
        unlink($archive);

        $this->assertStringStartsWith('-- dump of pharos', $sql);
        $this->assertStringContainsString('DELETE FROM `cache_locks`;', $sql);
    }

    /** A backup is made while its own lock is held: restored, that lock blocked every backup for ten minutes. */
    public function test_the_snapshot_carries_no_cache_locks(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'backup-source');
        $db = new \SQLite3($source);
        $db->exec('CREATE TABLE cache_locks("key" TEXT PRIMARY KEY, owner TEXT, expiration INTEGER); INSERT INTO cache_locks VALUES ("pharos:remote-backup", "x", 9999999999);');
        $archive = app(BackupArchive::class)->create($source);
        $zip = new \ZipArchive;
        $zip->open($archive);
        $snapshot = tempnam(sys_get_temp_dir(), 'snapshot');
        file_put_contents($snapshot, $zip->getFromName('database/database.sqlite'));
        $zip->close();
        $copy = new \SQLite3($snapshot);

        try {
            $this->assertSame(0, $copy->querySingle('SELECT count(*) FROM cache_locks'));
            $this->assertSame(1, $db->querySingle('SELECT count(*) FROM cache_locks'), 'the running installation keeps its lock');
        } finally {
            $copy->close();
            $db->close();
            unlink($source);
            unlink($snapshot);
            unlink($archive);
        }
    }

    /** SQLite makes and removes this file with every write: packed by name, it was gone before the archive closed. */
    public function test_the_journal_of_a_write_under_way_stays_out_of_the_archive(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'pharos-backup');
        (new \SQLite3($source))->exec('CREATE TABLE evidence(value TEXT)');
        file_put_contents($journal = database_path('backup-test.sqlite-journal'), 'a write under way');
        $archive = null;

        try {
            $archive = app(BackupArchive::class)->create($source);
            $zip = new \ZipArchive;
            $zip->open($archive);
            $this->assertFalse($zip->locateName('database/backup-test.sqlite-journal'));
            $this->assertNotFalse($zip->locateName('database/database.sqlite'));
            $zip->close();
        } finally {
            array_map('unlink', array_filter([$source, $journal, $archive]));
        }
    }

    public function test_the_reason_an_archive_failed_is_not_lost_while_cleaning_up(): void
    {
        try {
            app(BackupArchive::class)->create('/nowhere/at/all.sqlite');
            $this->fail('There is no such database.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('Unable to open database', $e->getMessage());
        }
        $this->assertSame([], glob(storage_path('app/private/remote-backups/*')) ?: []);
    }

    public function test_a_failed_backup_names_its_reason_on_the_card_and_in_the_log(): void
    {
        Log::spy();
        $this->archiveFails(new BackupFailed('mysqldump is not installed on this server, and a MySQL database cannot be backed up without it.'));
        $destination = $this->destination();

        $this->assertFalse(app(RemoteBackup::class)->run($destination));

        $this->assertSame('Backup failed. mysqldump is not installed on this server, and a MySQL database cannot be backed up without it.', $destination->fresh()->last_error);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'Remote backup failed.'
            && $context['destination'] === $destination->id
            && str_contains($context['error'], BackupFailed::class));
    }

    public function test_an_unexpected_failure_points_at_the_log_and_the_log_keeps_secrets_out(): void
    {
        Log::spy();
        $this->archiveFails(new \RuntimeException('could not log in with secret-value'));
        $destination = $this->destination();

        $this->assertFalse(app(RemoteBackup::class)->run($destination));

        $this->assertSame('Backup failed. Verify destination, credentials and server access. The server log has the details.', $destination->fresh()->last_error);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($context['error'], 'could not log in with [redacted]')
            && ! str_contains(json_encode($context), 'secret-value'));
    }

    public function test_credentials_that_no_longer_decrypt_are_reported_not_thrown(): void
    {
        Log::spy();
        $archive = tempnam(sys_get_temp_dir(), 'pharos-archive');
        file_put_contents($archive, 'archive');
        $this->app->instance(BackupArchive::class, new class($archive) extends BackupArchive
        {
            public function __construct(private string $archive) {}

            public function create(?string $sqliteSource = null, bool $includeEnv = true): string
            {
                return $this->archive;
            }
        });
        $destination = $this->destination();
        DB::table('backup_destinations')->where('id', $destination->id)->update(['credentials' => 'written-with-another-app-key']);

        $this->assertFalse(app(RemoteBackup::class)->run($destination->fresh()));

        $this->assertSame('Backup failed. Verify destination, credentials and server access. The server log has the details.', $destination->fresh()->last_error);
        $this->assertFileDoesNotExist($archive);
    }

    public function test_the_command_prints_why_a_destination_failed(): void
    {
        $this->archiveFails(new BackupFailed('The database snapshot failed. mysqldump said: Got error: 2005: Unknown MySQL server host'));
        $this->destination();

        $this->artisan('pharos:backup-remote')
            ->expectsOutputToContain('Offsite: Backup failed. The database snapshot failed. mysqldump said: Got error: 2005: Unknown MySQL server host')
            ->assertFailed();
    }

    public function test_the_command_says_when_another_backup_holds_the_lock(): void
    {
        $this->destination()->update(['last_error' => 'Backup failed. Something from yesterday.']);
        $lock = Cache::lock('pharos:remote-backup', 600);
        $this->assertTrue($lock->get());

        $this->artisan('pharos:backup-remote')
            ->expectsOutputToContain('Offsite: Skipped, another backup is still running.')
            ->assertFailed();
        $lock->release();
    }

    private function destination(): BackupDestination
    {
        return BackupDestination::create(['name' => 'Offsite', 'driver' => 'sftp', 'enabled' => true, 'configuration' => ['host' => 'backup.example.net', 'username' => 'pharos', 'fingerprint' => 'SHA256:'.str_repeat('A', 43)], 'credentials' => ['password' => 'secret-value']]);
    }

    private function archiveFails(\Throwable $e): void
    {
        $this->app->instance(BackupArchive::class, new class($e) extends BackupArchive
        {
            public function __construct(private \Throwable $failure) {}

            public function create(?string $sqliteSource = null, bool $includeEnv = true): string
            {
                throw $this->failure;
            }
        });
    }
}
