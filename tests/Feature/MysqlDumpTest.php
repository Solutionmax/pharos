<?php

namespace Tests\Feature;

use App\Services\BackupFailed;
use App\Services\MysqlDump;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The MySQL snapshot of a remote backup. A fake mysqldump on PATH stands in for
 * the real one, so the test sees the exact arguments and the defaults file.
 */
class MysqlDumpTest extends TestCase
{
    private const PASSWORD = 'p"q\x$1 s3cret';

    private string $dir;

    private string $path;

    private string|false $originalPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pharos-mysqldump-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/bin', 0700, true);
        $this->path = $this->dir.'/snapshot.sql';
        $this->originalPath = getenv('PATH');
    }

    protected function tearDown(): void
    {
        putenv('PATH='.($this->originalPath === false ? '' : $this->originalPath));
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_a_missing_mysqldump_is_named_as_the_reason(): void
    {
        putenv('PATH='.$this->dir.'/bin');

        try {
            (new MysqlDump)->snapshot($this->path, $this->config());
            $this->fail('A missing mysqldump must stop the backup.');
        } catch (BackupFailed $e) {
            $this->assertSame('mysqldump is not installed on this server, and a MySQL database cannot be backed up without it.', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->path.'.cnf');
    }

    public function test_the_error_of_mysqldump_is_passed_on_without_warnings_or_the_password(): void
    {
        $this->fakeMysqldump(exit: 2, stderr: "mysqldump: [Warning] Using a password on the command line interface can be insecure.\n"
            ."Warning: mysqldump: unknown option '--loose-skip-column-statistics'\n"
            ."mysqldump: Got error: 1045: Access denied for user 'pharos'@'10.0.0.5' (using password: YES) when trying to connect ".self::PASSWORD."\n");

        try {
            (new MysqlDump)->snapshot($this->path, $this->config());
            $this->fail('A failed dump must stop the backup.');
        } catch (BackupFailed $e) {
            $this->assertStringStartsWith("The database snapshot failed. mysqldump said: Got error: 1045: Access denied for user 'pharos'@'10.0.0.5' (using password: YES) when trying to connect", $e->getMessage());
            $this->assertStringNotContainsString(self::PASSWORD, $e->getMessage());
            $this->assertStringNotContainsString('Warning', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->path.'.cnf');
    }

    public function test_a_dump_that_says_nothing_still_gives_its_exit_code(): void
    {
        $this->fakeMysqldump(exit: 3, stderr: '');

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessage('The database snapshot failed. mysqldump stopped with exit code 3.');

        (new MysqlDump)->snapshot($this->path, $this->config());
    }

    public function test_the_flags_suit_both_clients_and_the_password_stays_off_the_command_line(): void
    {
        $this->fakeMysqldump(exit: 0, stderr: '');

        (new MysqlDump)->snapshot($this->path, $this->config());

        $this->assertSame("-- fake dump\n", file_get_contents($this->path));
        $this->assertFileDoesNotExist($this->path.'.cnf');
        $argv = json_decode((string) file_get_contents($this->dir.'/argv.json'), true);
        $this->assertSame([
            '--defaults-extra-file='.$this->path.'.cnf',
            '--single-transaction',
            '--quick',
            '--skip-lock-tables',
            '--no-tablespaces',
            // Oracle's client needs these against MariaDB or for a portable dump;
            // MariaDB's client skips them with a warning thanks to --loose-.
            '--loose-skip-column-statistics',
            '--loose-set-gtid-purged=OFF',
            '--result-file='.$this->path,
            '--',
            'pharos',
        ], $argv);
        $this->assertStringNotContainsString(self::PASSWORD, implode(' ', $argv));
        $this->assertStringContainsString('password="p\\"q\\\\x$1 s3cret"', (string) file_get_contents($this->dir.'/cnf.txt'));
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return ['host' => 'db', 'port' => 3306, 'database' => 'pharos', 'username' => 'pharos', 'password' => self::PASSWORD];
    }

    private function fakeMysqldump(int $exit, string $stderr): void
    {
        $script = $this->dir.'/bin/mysqldump';
        file_put_contents($script, '#!'.PHP_BINARY."\n<?php\n"
            .'$args = array_slice($argv, 1);'."\n"
            .'file_put_contents('.var_export($this->dir.'/argv.json', true).', json_encode($args));'."\n"
            .'$cnf = substr($args[0], strlen("--defaults-extra-file="));'."\n"
            .'file_put_contents('.var_export($this->dir.'/cnf.txt', true).', (string) @file_get_contents($cnf));'."\n"
            .'foreach ($args as $arg) { if (str_starts_with($arg, "--result-file=")) { file_put_contents(substr($arg, 14), "-- fake dump\n"); } }'."\n"
            .'fwrite(STDERR, '.var_export($stderr, true).');'."\n"
            .'exit('.$exit.');'."\n");
        chmod($script, 0700);
        putenv('PATH='.$this->dir.'/bin:'.($this->originalPath ?: '/usr/bin:/bin'));
    }
}
