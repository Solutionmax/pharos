<?php

namespace Tests\Feature;

use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\BackupArchive;
use App\Services\BackupFailed;
use App\Services\BackupOverview;
use App\Services\BackupPassphrase;
use App\Services\RemoteBackup;
use App\Services\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\TestCase;

/**
 * Back up now said nothing until it was over, and nowhere could you see how many backups
 * there are. A run is now followed from its first step, and the card looks back on it.
 */
class BackupProgressTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    /** @var list<array<string, mixed>> what a poll would have got at each moment of the run */
    public array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pharos-progress-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->travelTo('2026-12-24 10:00:00');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function destination(string $name = 'NAS at the office'): BackupDestination
    {
        return BackupDestination::create(['name' => $name, 'driver' => 'sftp', 'configuration' => ['host' => 'backup.example.net'], 'credentials' => ['password' => 'secret-value']]);
    }

    /** Backups go to a local folder; a poll is taken before the archive, the write and the read. */
    private function storage(?\Throwable $archive = null, ?\Throwable $write = null, bool $list = true): void
    {
        $poll = fn () => $this->seen[] = BackupRun::latest('id')->firstOrFail()->progress();
        $this->app->instance(BackupArchive::class, new class($this->dir, $poll, $archive) extends BackupArchive
        {
            public function __construct(private string $dir, private \Closure $poll, private ?\Throwable $failure) {}

            public function create(?string $sqliteSource = null, bool $includeEnv = true): string
            {
                ($this->poll)();
                if ($this->failure) {
                    throw $this->failure;
                }
                file_put_contents($path = $this->dir.'-'.'pharos-20261224-100000-0123456789abcdef.zip', str_repeat('x', 2048));
                rename($path, $path = sys_get_temp_dir().'/pharos-20261224-100000-'.bin2hex(random_bytes(8)).'.zip');

                return $path;
            }
        });
        $this->app->bind(RemoteBackup::class, fn ($app) => new class($app->make(BackupArchive::class), $app->make(SafeHttp::class), $this->dir, $poll, $write, $list) extends RemoteBackup
        {
            public function __construct($archive, $safe, private string $dir, private \Closure $poll, private ?\Throwable $write, private bool $list)
            {
                parent::__construct($archive, $safe);
            }

            public function filesystem(BackupDestination $destination, int $maxReadBytes = 16777216, ?float $deadline = null): Filesystem
            {
                return new Filesystem(new class($this->dir, $this->poll, $this->write, $this->list) extends LocalFilesystemAdapter
                {
                    public function __construct(string $dir, private \Closure $poll, private ?\Throwable $write, private bool $list)
                    {
                        parent::__construct($dir);
                    }

                    public function writeStream(string $path, $contents, Config $config): void
                    {
                        ($this->poll)();
                        if ($this->write) {
                            throw $this->write;
                        }
                        parent::writeStream($path, $contents, $config);
                    }

                    public function readStream(string $path)
                    {
                        ($this->poll)();

                        return parent::readStream($path);
                    }

                    public function listContents(string $path, bool $deep): iterable
                    {
                        if (! $this->list) {
                            throw new \RuntimeException('AccessDenied for secret-value');
                        }

                        return parent::listContents($path, $deep);
                    }
                });
            }
        });
    }

    private function past(BackupDestination $d, string $at, bool $nightly = true, ?string $error = null, array $more = []): BackupRun
    {
        return $d->runs()->create($more + ['nightly' => $nightly, 'step' => $error ? 'upload' : 'check', 'bytes_done' => 43411046, 'bytes_total' => 43411046, 'error' => $error, 'started_at' => $at, 'finished_at' => date('Y-m-d H:i:s', strtotime($at) + 7)]);
    }

    public function test_a_run_reports_every_step_and_the_answer_is_the_finished_card(): void
    {
        $this->storage();
        BackupPassphrase::set('a passphrase for the bucket');
        $d = $this->destination();
        file_put_contents($this->dir.'/pharos-20261101-024500-aaaaaaaaaaaaaaaa.zip', str_repeat('x', 1024));
        file_put_contents($this->dir.'/holiday-photos.zip', str_repeat('x', 5000));

        $html = $this->postJson('/admin/backup-destinations/'.$d->id.'/run')->assertOk()->json('html');

        $this->assertSame([0, 2, 3], array_column($this->seen, 'step'));
        $this->assertSame(['Archive', 'Encrypt', 'Upload', 'Check the copy'], $this->seen[0]['names']);
        $this->assertNull($this->seen[0]['part'], 'nobody can say how far an archive is');
        $this->assertStringStartsWith('Uploading, 0 B of ', $this->seen[1]['title']);
        $this->assertSame(22, $this->seen[1]['percent']);
        $this->assertStringContainsString('Delivered and checked', $html);
        $this->assertStringContainsString('The copy at the destination is the same as the archive.', $html);
        $this->assertStringContainsString('Last backup today at 10:00', $html);

        $d->refresh();
        $this->assertSame(2, $d->stored_count, 'the older backup counts, the photos do not');
        $run = $d->runs()->sole();
        $this->assertTrue($run->arrived());
        $this->assertFalse($run->nightly);
        $this->assertSame(1024 + $run->bytes_total, $d->stored_bytes);
        $this->get('/admin/system-monitoring')->assertOk()->assertDontSee('The copy at the destination is the same as the archive.');
    }

    public function test_without_a_passphrase_there_is_no_encrypt_step(): void
    {
        $this->storage();
        $this->post('/admin/backup-destinations/'.$this->destination()->id.'/run')->assertRedirect()->assertSessionHas('status', 'Backup delivered and verified.');

        $this->assertSame(['Archive', 'Upload', 'Check the copy'], $this->seen[0]['names']);
        $this->assertSame([0, 1, 2], array_column($this->seen, 'step'));
    }

    public function test_a_failure_names_the_step_and_stays_until_the_next_run(): void
    {
        $this->storage(write: new BackupFailed('The disk of secret-value is full.'));
        $d = $this->destination();

        $this->postJson('/admin/backup-destinations/'.$d->id.'/run')->assertOk();

        $page = $this->get('/admin/system-monitoring')->assertOk()->assertSee('The upload did not work')->assertSee('The disk of [redacted] is full.')
            ->assertSee('Last backup failed')->assertSee('Counted with the next backup')->assertSee('Try again')->assertDontSee('secret-value')->getContent();
        $this->assertSame(0, substr_count($page, 'Backup failed. The disk of'), 'said once, in the panel');
        $this->assertNull($d->fresh()->stored_count);
    }

    public function test_a_destination_that_refuses_a_listing_still_has_its_backup(): void
    {
        $this->storage(list: false);
        $d = $this->destination();

        $html = $this->postJson('/admin/backup-destinations/'.$d->id.'/run')->assertOk()->json('html');

        $this->assertNotNull($d->fresh()->last_success_at);
        $this->assertNull($d->fresh()->last_error);
        $this->assertStringContainsString('Could not be counted', $html);
        $this->assertStringContainsString('Delivered and checked', $html);
    }

    public function test_the_progress_follows_a_running_backup_and_then_answers_with_the_card(): void
    {
        $d = $this->destination();
        $run = BackupRun::begin($d, false, false);
        $run->step('upload', 1000);
        $run->moved(400);
        $run->moved(700); // within half a second: not written again
        $this->travel(5)->seconds();

        $this->getJson('/admin/backup-destinations/'.$d->id.'/progress')->assertOk()
            ->assertJson(['running' => true, 'step' => 1, 'part' => 0.4, 'percent' => 41, 'title' => 'Uploading, 400 B of 1000 B', 'seconds' => 5]);
        $this->get('/admin/system-monitoring')->assertOk()->assertSee('Backing up')->assertSee('data-running="{', false);

        $run->finish();
        $this->assertStringContainsString('Delivered and checked', $this->getJson('/admin/backup-destinations/'.$d->id.'/progress')->assertOk()->json('html'));
        $this->get('/admin/system-monitoring')->assertOk()->assertSee('data-running=""', false);
    }

    public function test_a_run_that_was_cut_off_does_not_run_for_ever(): void
    {
        $d = $this->destination();
        BackupRun::begin($d, true, false);
        $this->travel(11)->minutes();

        $this->get('/admin/system-monitoring')->assertOk()->assertSee('data-running=""', false)->assertSee('No result recorded')->assertSee('No result was recorded.')->assertDontSee('The archive could not be made')->assertDontSee('Backing up</button>', false);
    }

    public function test_a_second_destination_says_that_another_backup_runs(): void
    {
        $this->storage();
        $d = $this->destination();
        $this->past($d, '2026-12-24 02:45:00');
        $lock = Cache::lock('pharos:remote-backup', 600);
        $lock->get();
        $html = $this->postJson('/admin/backup-destinations/'.$d->id.'/run')->assertOk()->json('html');
        $lock->release();

        $this->assertStringContainsString('Another backup is still running.', $html);
        $this->assertStringNotContainsString('The copy at the destination is the same', $html);
        $this->assertStringNotContainsString('Last backup failed', $html, 'waiting is not failing');
    }

    public function test_the_busy_message_also_shows_next_to_an_older_failure(): void
    {
        $d = $this->destination();
        $this->past($d, '2026-12-24 02:45:00', error: 'Disk full.');
        $d->update(['last_error' => 'Backup failed. Disk full.']);
        $this->get('/admin/system-monitoring')->assertOk()->assertSee('Disk full.')->assertDontSee('Backup failed. Disk full.');

        $d->update(['last_error' => 'Another backup is still running. Try again in a few minutes.']);
        $this->get('/admin/system-monitoring')->assertOk()->assertSee('Disk full.')->assertSee('Another backup is still running.');
    }

    public function test_a_late_nightly_run_stays_with_its_own_night(): void
    {
        auth()->user()->forceFill(['timezone' => 'America/Sao_Paulo'])->save(); // 02:45 UTC is 23:45 there
        $d = $this->destination();
        $this->past($d, '2026-12-23 03:20:00'); // twenty past midnight: the second destination in line
        $this->past($d, '2026-12-24 03:20:00', error: 'Disk full.');

        $this->get('/admin/system-monitoring')->assertOk()->assertSee('1 of the last 2 nights arrived. Failed: Wed 23 Dec.');
    }

    public function test_the_nights_say_what_arrived_what_failed_and_what_never_ran(): void
    {
        $d = $this->destination();
        $d->update(['last_success_at' => '2026-12-24 02:45:07', 'stored_count' => 31, 'stored_bytes' => 1320702444]);
        for ($i = 0; $i < 30; $i++) {
            $night = now()->subDays($i)->setTime(2, 45);
            if ($i !== 9) {
                $this->past($d, $night->format('Y-m-d H:i:s'), error: $i === 16 ? 'Disk full.' : null);
            }
        }
        $this->past($d, '2026-12-08 09:12:00', nightly: false);

        $o = BackupOverview::of($d->refresh());

        $this->assertCount(30, $o['nights']);
        $this->assertSame('28 of the last 30 nights arrived. Failed: Tue 8 Dec. No result: Tue 15 Dec.', $o['sentence']);
        $this->assertSame('Tue 8 Dec: the nightly backup failed. By hand: 09:12.', $o['nights'][13]['text']);
        $this->assertSame('Thu 24 Dec: nightly backup, 41.4 MB in 7 s.', $o['nights'][29]['text']);
        $this->assertSame(['none', 'bad', 'ok'], [$o['nights'][20]['tone'], $o['nights'][13]['tone'], $o['nights'][29]['tone']]);
        $this->assertSame('Tonight at 02:45', $o['next']);
        $this->get('/admin/system-monitoring')->assertOk()->assertSee('29 delivered, 1 failed')->assertSee('<dd>31</dd>', false)->assertSee('<dd>1.2 GB</dd>', false)->assertSee('Show all 30');
    }

    public function test_the_first_days_count_from_the_first_night(): void
    {
        $d = $this->destination();
        $this->assertStringStartsWith('Nothing has gone to this destination yet.', BackupOverview::of($d)['sentence']);
        $this->assertSame(0, BackupOverview::of($d)['stored']);

        $d->update(['last_success_at' => '2026-12-23 02:45:00']); // from before the update: no rows
        $o = BackupOverview::of($d);
        $this->assertSame('Every night shows up here from now on.', $o['sentence']);
        $this->assertNull($o['stored']);
        $this->assertSame('Last backup yesterday at 02:45', $o['last']['text']);

        $this->past($d, '2026-12-23 02:45:00');
        $this->past($d, '2026-12-24 02:45:00');
        $this->assertSame('Every night arrived since Wed 23 Dec.', BackupOverview::of($d)['sentence']);

        $this->travelTo('2026-12-25 02:50:00'); // due, and allowed to be a little late
        $this->assertSame('Every night arrived since Wed 23 Dec.', BackupOverview::of($d)['sentence']);
        $this->travelTo('2026-12-25 03:30:00');
        $this->assertSame('2 of the last 3 nights arrived. No result: Fri 25 Dec.', BackupOverview::of($d)['sentence']);
    }

    public function test_nights_and_times_are_in_the_zone_of_the_reader(): void
    {
        auth()->user()->forceFill(['timezone' => 'America/New_York'])->save();
        $d = $this->destination();
        $this->past($d, '2026-12-24 02:45:00'); // Wednesday evening in New York
        $d->update(['last_success_at' => '2026-12-24 02:45:07']);

        $this->get('/admin/system-monitoring')->assertOk()->assertSee('Every night arrived since Wed 23 Dec.')->assertSee('Today at 21:45')->assertSee('Last backup yesterday at 21:45');
    }

    public function test_the_command_marks_its_runs_as_nightly_and_old_runs_go(): void
    {
        $this->storage();
        $d = $this->destination();
        $this->past($d, '2026-08-01 02:45:00');

        $this->artisan('pharos:backup-remote')->assertSuccessful();

        $this->assertTrue($d->runs()->sole()->nightly);
        $d->delete();
        $this->assertSame(0, BackupRun::count());
    }

    /** A form cannot hold a form: the button next to Save belongs to the form below it. */
    public function test_removing_the_passphrase_sits_next_to_saving_it_and_only_when_there_is_one(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.system-monitoring'))->assertOk()->assertDontSee('backup-passphrase-remove');

        BackupPassphrase::set('a long test phrase for the backup');
        $page = $this->actingAs($admin)->get(route('admin.system-monitoring'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#Save passphrase</button>\s*<span class="bk-rm"><button class="linkbtn" form="backup-passphrase-remove">#', $page);
        $this->assertMatchesRegularExpression('#<form method="post" id="backup-passphrase-remove" hidden action="[^"]*passphrase"#', $page);
    }

    public function test_only_an_installation_admin_follows_a_backup(): void
    {
        $d = $this->destination();
        $this->actingAs(User::factory()->create(['role' => 'user']))->getJson('/admin/backup-destinations/'.$d->id.'/progress')->assertForbidden();
    }
}
