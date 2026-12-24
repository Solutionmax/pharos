<?php

namespace Tests\Feature;

use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\BackupArchive;
use App\Services\BackupRetention;
use App\Services\RemoteBackup;
use App\Services\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use Tests\TestCase;

/** How long backups stay at a destination: what goes, what never goes, and what the screen says about it. */
class BackupRetentionTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    /** What the destination does with a delete: 'yes', 'throw' (S3) or 'ignore' (SFTP says nothing). */
    private string $delete = 'yes';

    private int $asked = 0;

    /** Runs while the archive is made, so while the backup is under way. */
    private ?\Closure $meanwhile = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 10:00:00');
        File::makeDirectory($this->dir = sys_get_temp_dir().'/pharos-keep-'.bin2hex(random_bytes(6)));
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function destination(array $more = []): BackupDestination
    {
        return BackupDestination::create($more + ['name' => 'NAS', 'driver' => 'sftp', 'configuration' => ['host' => 'backup.example.net'], 'credentials' => ['password' => 'secret-value']]);
    }

    private function fileName(int $daysAgo): string
    {
        return 'pharos-'.now()->subDays($daysAgo)->format('Ymd-His').'-'.bin2hex(random_bytes(8)).'.zip';
    }

    /** A backup at the destination; with a destination it is on record as ours. */
    private function lay(int $daysAgo, ?BackupDestination $ours = null): string
    {
        file_put_contents($this->dir.'/'.($name = $this->fileName($daysAgo)), 'old');
        $ours?->runs()->create(['nightly' => true, 'step' => 'check', 'bytes_total' => 3, 'started_at' => now()->subDays($daysAgo), 'finished_at' => now()->subDays($daysAgo), 'file' => $name]);

        return $name;
    }

    private function backUp(BackupDestination $destination): bool
    {
        $archive = new class($this->meanwhile) extends BackupArchive
        {
            public function __construct(private ?\Closure $meanwhile) {}

            public function create(?string $sqliteSource = null, bool $includeEnv = true): string
            {
                if ($this->meanwhile) {
                    ($this->meanwhile)();
                }
                file_put_contents($path = sys_get_temp_dir().'/pharos-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(8)).'.zip', 'new');

                return $path;
            }
        };
        $delete = function (): string {
            $this->asked++;

            return $this->delete;
        };

        return (new class($archive, app(SafeHttp::class), $this->dir, $delete) extends RemoteBackup
        {
            public function __construct($archive, $safe, private string $dir, private \Closure $delete)
            {
                parent::__construct($archive, $safe);
            }

            public function filesystem(BackupDestination $destination, int $maxReadBytes = 16777216, ?float $deadline = null): Filesystem
            {
                return new Filesystem(new class($this->dir, $this->delete) extends LocalFilesystemAdapter
                {
                    public function __construct(string $dir, private \Closure $answer)
                    {
                        parent::__construct($dir);
                    }

                    public function delete(string $path): void
                    {
                        match (($this->answer)()) {
                            'throw' => throw UnableToDeleteFile::atLocation($path, 'AccessDenied for secret-value'),
                            'yes' => parent::delete($path),
                            default => null,
                        };
                    }
                });
            }
        })->run($destination->refresh());
    }

    /** @return list<string> */
    private function there(): array
    {
        return array_values(array_map('basename', glob($this->dir.'/*') ?: []));
    }

    private function keep(BackupDestination $destination, int $days, bool $older = false): void
    {
        $this->put('/admin/backup-destinations/'.$destination->id.'/keep', ['keep_days' => $days] + ($older ? ['older' => '1'] : []))->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_without_a_choice_nothing_ever_goes(): void
    {
        $destination = $this->destination();
        foreach (range(100, 120) as $days) {
            $this->lay($days, $destination);
        }

        $this->assertTrue($this->backUp($destination));
        $this->assertCount(22, $this->there());
        $this->assertSame(0, $this->asked);
        $this->get('/admin/system-monitoring')->assertSee('Everything')->assertSee('Pharos removes nothing here.');
    }

    public function test_what_was_there_already_goes_only_when_somebody_says_so(): void
    {
        $destination = $this->destination();
        foreach (range(1, 19) as $days) {
            $this->lay($days);
        }
        file_put_contents($this->dir.'/invoice.pdf', 'not ours');
        file_put_contents($this->dir.'/pharos-test-0123456789ab.txt', 'not a backup');

        $this->keep($destination, 7);
        $this->backUp($destination);
        $this->assertCount(22, $this->there(), 'nobody said that the older ones may go');

        $this->keep($destination, 7, true);
        $this->assertCount(22, $this->there(), 'nothing goes before a new backup is in');
        Carbon::setTestNow(now()->addMinute());
        $this->backUp($destination);

        // Younger than 7 days: 1 to 6 days old, and the two new ones. The other files are none of our business.
        $this->assertCount(8 + 2, $this->there());
        $this->assertContains('invoice.pdf', $this->there());
        $this->assertContains('pharos-test-0123456789ab.txt', $this->there());
        $run = BackupRun::latest('id')->first();
        $this->assertSame([13, 0, null], [$run->removed, $run->not_removed, $run->error]);
        $this->assertSame([8, 8], [$destination->refresh()->stored_count, count($destination->stored_files)]);
    }

    public function test_from_the_choice_on_only_backups_on_record_go_and_the_newest_stay(): void
    {
        $destination = $this->destination(['keep_days' => 7, 'keep_since' => now()->subDays(60)]);
        $before = $this->lay(61, $destination);
        $neighbour = $this->lay(40);
        foreach (range(30, 38) as $days) {
            $ours[$days] = $this->lay($days, $destination);
        }

        $this->backUp($destination);

        // The new one and the six youngest of ours: past the term, but the newest there are.
        $left = $this->there();
        $this->assertCount(2 + 7, $left);
        foreach ([$before, $neighbour, $ours[30], $ours[35]] as $stays) {
            $this->assertContains($stays, $left);
        }
        foreach ([36, 37, 38] as $days) {
            $this->assertNotContains($ours[$days], $left);
        }
        $this->get('/admin/system-monitoring')->assertSee('Removed after 38 days')->assertDontSee('Removed after 35 days');
    }

    public function test_a_choice_made_while_a_backup_runs_counts_for_that_backup(): void
    {
        $destination = $this->destination(['keep_days' => 7, 'keep_since' => now()->subDays(60)]);
        foreach (range(20, 40) as $days) {
            $this->lay($days, $destination);
        }
        $this->meanwhile = fn () => $this->keep($destination->fresh(), 0);

        $this->assertTrue($this->backUp($destination));
        $this->assertCount(22, $this->there());
        $this->assertSame(0, $this->asked);
    }

    /** Two destinations of this Pharos can point at one folder; each looks after its own. */
    public function test_older_backups_on_record_with_another_destination_stay(): void
    {
        $destination = $this->destination();
        $other = $this->destination(['name' => 'Same folder, keeps everything']);
        $theirs = array_map(fn (int $days) => $this->lay($days, $other), range(60, 65));
        foreach (range(20, 40) as $days) {
            $this->lay($days);
        }
        $this->keep($destination, 7, true);
        Carbon::setTestNow(now()->addMinute());

        $this->backUp($destination);
        $this->assertCount(6 + 7, $this->there());
        $this->assertSame([], array_diff($theirs, $this->there()));
    }

    public function test_a_failed_backup_removes_nothing(): void
    {
        $destination = $this->destination(['keep_days' => 7, 'keep_since' => now()->subDays(60)]);
        foreach (range(20, 40) as $days) {
            $this->lay($days, $destination);
        }
        chmod($this->dir, 0500);
        if (is_writable($this->dir)) { // root does not care about the mode
            File::deleteDirectory($this->dir);
            file_put_contents($this->dir, 'a file where the folder was');
        }

        $this->assertFalse($this->backUp($destination));
        $this->assertSame(0, $this->asked);
        is_file($this->dir) ? unlink($this->dir) : chmod($this->dir, 0700);
    }

    /** S3 refuses out loud, SFTP does not say a thing: both show on the card, and the backup still counts. */
    public function test_a_destination_that_does_not_let_go_is_said_and_the_backup_still_counts(): void
    {
        $destination = $this->destination(['keep_days' => 7, 'keep_since' => now()->subDays(60)]);
        foreach (range(20, 30) as $days) {
            $this->lay($days, $destination);
        }
        foreach (['throw' => 1, 'ignore' => 5] as $answer => $asked) {
            Carbon::setTestNow(now()->addMinute());
            $this->delete = $answer;
            $this->asked = 0;
            $this->assertTrue($this->backUp($destination), $answer);
            $run = BackupRun::latest('id')->first();
            $this->assertSame([0, null], [$run->removed, $run->error], $answer);
            $this->assertSame($run->not_removed, $answer === 'throw' ? 5 : 6);
            $this->assertGreaterThanOrEqual($asked, $this->asked);
            $this->get('/admin/system-monitoring')->assertSee('did not let Pharos remove old backups ('.$run->not_removed.')')->assertDontSee('secret-value');
        }

        Carbon::setTestNow(now()->addMinute());
        $this->delete = 'yes';
        $this->backUp($destination);
        $this->get('/admin/system-monitoring')->assertDontSee('did not let Pharos remove');
    }

    public function test_the_choice_is_kept_and_another_term_does_not_start_over(): void
    {
        $destination = $this->destination();
        $this->keep($destination, 30);
        $since = $destination->refresh()->keep_since;
        $this->assertSame([30, false], [$destination->keep_days, $destination->keep_older]);

        Carbon::setTestNow(now()->addDays(20));
        $this->keep($destination, 14);
        $this->assertTrue($since->equalTo($destination->refresh()->keep_since));
        $this->keep($destination, 14, true);
        $this->assertTrue($destination->refresh()->keep_older && $destination->keep_since->equalTo(now()));

        // Still ticked: what another Pharos put there since then does not become ours by saving again.
        $since = $destination->keep_since;
        Carbon::setTestNow(now()->addDays(50));
        $this->keep($destination, 90, true);
        $this->assertTrue($since->equalTo($destination->refresh()->keep_since) && $destination->keep_older);

        $this->keep($destination, 0, true);
        $this->assertSame([null, null, false], [$destination->refresh()->keep_days, $destination->keep_since, $destination->keep_older]);

        foreach (['1', '-7', 'x', ''] as $wrong) {
            $this->put('/admin/backup-destinations/'.$destination->id.'/keep', ['keep_days' => $wrong])->assertSessionHasErrors('keep_days');
        }
        $this->actingAs(User::factory()->create(['role' => 'user']))->put('/admin/backup-destinations/'.$destination->id.'/keep', ['keep_days' => 7])->assertForbidden();
        $this->assertNull($destination->refresh()->keep_days);
    }

    public function test_the_screen_shows_every_choice_and_what_it_would_do(): void
    {
        $destination = $this->destination(['stored_count' => 19, 'stored_files' => $this->files(range(0, 18))]);

        $page = $this->get('/admin/system-monitoring')->assertOk()->assertSee('Older than 7 days now: 11 of the 19 there.')
            ->assertSee('Older than 14 days now: 4 of the 19 there.')->assertSee('None of the 19 there is older than 30 days yet.')->getContent();
        $card = substr($page, (int) strpos($page, 'id="bk-'.$destination->id.'"'), 12000);
        foreach (BackupRetention::DAYS as $days) {
            $this->assertStringContainsString('name="keep_days" value="'.$days.'"', $card);
        }
        // It opens on what is set now: Save without another choice changes nothing.
        $this->assertMatchesRegularExpression('#value="0"\s+checked#', $card);
        $this->assertDoesNotMatchRegularExpression('#value="30"\s+checked#', $card);
        $destination->update(['keep_days' => 14, 'keep_since' => now()]);
        $this->assertMatchesRegularExpression('#value="14"\s+checked#', substr($this->get('/admin/system-monitoring')->getContent(), (int) strpos($page, 'id="bk-'.$destination->id.'"'), 12000));
        // The next backup takes one of the seven places that always stay, so it counts in what is said.
        $this->assertSame(4, BackupRetention::count(array_fill(0, 10, now()->subDays(50)->getTimestamp()), 30));
        $this->assertStringContainsString('aria-labelledby="bk-'.$destination->id.'-k bk-'.$destination->id.'-kv"', $card);
        $this->assertSame(2, substr_count($page, 'Keep backups for'), 'and with a new S3 or SFTP destination');
    }

    /** @param list<int> $daysAgo @return array<string, int> what is counted at the destination: name => bytes */
    private function files(array $daysAgo): array
    {
        return array_combine(array_map($this->fileName(...), $daysAgo), array_map(fn (int $days) => 8000000 + $days, $daysAgo));
    }

    private function plan(BackupDestination $destination): string
    {
        return strip_tags((string) BackupRetention::plan($destination->refresh()));
    }

    public function test_the_card_says_what_goes_and_when(): void
    {
        $files = $this->files(range(0, 19));
        $destination = $this->destination(['stored_count' => 20, 'stored_files' => $files]);
        $this->assertSame('Pharos removes nothing here.', $this->plan($destination));

        // The 24th less 19 days, and 30 days on.
        Carbon::setTestNow(now()->addMinute());
        $this->keep($destination, 30, true);
        $this->assertSame('Nothing to remove yet. The oldest is from Sat 5 Dec and goes after Mon 4 Jan.', $this->plan($destination));
        $this->keep($destination, 7, true);
        $this->assertSame('13 of the 20 are older than 7 days and go after the next backup.', $this->plan($destination));
        $this->get('/admin/system-monitoring')->assertSee('<b>13</b> of the 20 are older than 7 days', false);

        $this->keep($destination, 30);
        $this->assertSame('The 20 backups that were there already stay. Newer ones go after 30 days.', $this->plan($destination));

        // One of ours since the choice, and a day later.
        $ours = $this->lay(0, $destination);
        $destination->update(['stored_files' => $files + [$ours => 5]]);
        Carbon::setTestNow(now()->addDay());
        $this->assertSame('The 20 backups that were there already stay. Newer ones go after 30 days, the first after Sat 23 Jan at the earliest.', $this->plan($destination));

        // Past the term, but among the seven that always stay.
        Carbon::setTestNow(now()->addDays(60));
        $this->assertSame('The 20 backups that were there already stay. Newer ones go after 30 days.', $this->plan($destination));
        $destination->update(['stored_files' => [$ours => 5]]);
        $this->assertSame('Nothing to remove yet. The 7 newest always stay, however old they are.', $this->plan($destination));

        $destination->update(['stored_files' => null]);
        $this->assertSame('Backups older than 30 days go after the next backup.', $this->plan($destination), 'not counted yet, or it could not be');
    }

    /** What the card announces is what the next backup does. */
    public function test_the_next_backup_removes_what_the_card_said(): void
    {
        $destination = $this->destination(['keep_days' => 14, 'keep_since' => now()->subDays(60)]);
        foreach (range(1, 25) as $days) {
            $this->lay($days, $destination);
        }
        $this->backUp($destination);
        $destination->refresh()->update(['keep_days' => 7]);
        Carbon::setTestNow(now()->addDay());
        $said = $this->plan($destination);

        $this->backUp($destination);
        $removed = BackupRun::latest('id')->first()->removed;
        $this->assertGreaterThan(0, $removed);
        $this->assertStringStartsWith($removed.' of the '.(count($this->there()) + $removed - 1).' are older than 7 days', $said);
    }

    public function test_the_history_shows_every_backup_that_is_there(): void
    {
        $destination = $this->destination();
        foreach (range(2, 19) as $days) {
            $this->lay($days);
        }
        $this->backUp($destination);
        $page = $this->get('/admin/system-monitoring')->assertSee('19 there')->assertSee('Show all 19')
            ->assertSee('Pharos keeps a record since Thu 24 Dec. Of the 18 backups from before that it only knows the date and the size.');
        $this->assertSame(18, substr_count($page->getContent(), 'At the destination'));
        $this->assertSame(1, substr_count($page->getContent(), 'Delivered and checked'));
        $page->assertSeeInOrder(['Thu 24 Dec, 10:00', 'Tue 22 Dec, 10:00', 'Sat 5 Dec, 10:00']);
        auth()->user()->forceFill(['locale' => 'nl'])->save(); // "dec." ends with a dot of its own
        $this->get('/admin/system-monitoring')->assertSee('sinds do. 24 dec. Van de 18');
        auth()->user()->forceFill(['locale' => 'en'])->save();

        // A run that failed after the upload has no name on record, but its file lies there: one backup, one line.
        Carbon::setTestNow(now()->addHour());
        $destination->runs()->create(['nightly' => false, 'step' => 'check', 'started_at' => now()->subSeconds(5), 'finished_at' => now()->addSeconds(5), 'error' => 'The copy does not match.']);
        $destination->refresh()->update(['stored_count' => 20, 'stored_files' => $destination->stored_files + $this->files([0])]);
        $page = $this->get('/admin/system-monitoring')->assertSee('20 there, 1 failed');
        $this->assertSame(18, substr_count($page->getContent(), 'At the destination'));

        // Another Pharos in the same folder: from after the first run, so "before that" would be wrong.
        Carbon::setTestNow(now()->addHours(2));
        $destination->update(['stored_files' => $destination->stored_files + $this->files([0])]);
        $this->get('/admin/system-monitoring')->assertDontSee('Pharos keeps a record since')
            ->assertSee('Of some backups Pharos only knows the date and the size: another Pharos made them, or they are older than its record.');

        // A run that never got to the upload left nothing there, so the file of that other Pharos keeps its line.
        $lines = substr_count($this->get('/admin/system-monitoring')->getContent(), 'At the destination');
        $destination->runs()->create(['nightly' => true, 'step' => 'archive', 'started_at' => now()->subSeconds(5), 'finished_at' => now()->addSeconds(5), 'error' => 'No archive.']);
        $this->assertSame($lines, substr_count($this->get('/admin/system-monitoring')->getContent(), 'At the destination'));
        $destination->runs()->where('step', 'archive')->delete();

        // Not counted: only what is on record.
        $destination->update(['stored_count' => null, 'stored_bytes' => null, 'stored_files' => null]);
        $this->get('/admin/system-monitoring')->assertDontSee('At the destination')->assertSee('1 delivered, 1 failed');
    }

    public function test_a_long_history_names_the_year_and_no_wrong_start_of_the_record(): void
    {
        $destination = $this->destination();
        $this->lay(100, $destination);
        $this->lay(80, $destination);
        $this->lay(365);
        $this->backUp($destination);

        // The list goes back 90 days, the record further: "since" the first line would be wrong.
        $this->get('/admin/system-monitoring')->assertSee('4 there')->assertDontSee('Pharos keeps a record since')->assertSee('Of some backups Pharos only knows')
            ->assertSee('Wed 24 Dec 2025, 10:00')->assertSee('Tue 15 Sep, 10:00')->assertDontSee('15 Sep 2026');
    }

    public function test_more_than_go_at_once_is_said(): void
    {
        $destination = $this->destination(['stored_files' => $this->files(range(1, 300))]);
        $this->keep($destination, 30, true);
        $this->assertSame('270 of the 300 are older than 30 days and go after the next backup. At most 200 go at a time, the rest with the backups after that.', $this->plan($destination));
    }

    public function test_a_new_destination_starts_with_the_term_on_the_form(): void
    {
        $new = ['driver' => 'sftp', 'name' => 'New', 'host' => '203.0.113.9', 'username' => 'pharos', 'password' => 'secret-value', 'fingerprint' => 'SHA256:'.rtrim(base64_encode(str_repeat('a', 32)), '='), 'root' => '/backups'];
        $this->post('/admin/backup-destinations', $new + ['keep_days' => '30'])->assertSessionHasNoErrors();
        $destination = BackupDestination::firstOrFail();
        $this->assertSame([30, false], [$destination->keep_days, $destination->keep_older]);
        $this->assertTrue($destination->keep_since->equalTo(now()));
        $this->assertArrayNotHasKey('keep_days', $destination->configuration);

        $this->post('/admin/backup-destinations', ['name' => 'Without'] + $new)->assertSessionHasNoErrors();
        $this->assertNull(BackupDestination::where('name', 'Without')->firstOrFail()->keep_days);
    }
}
