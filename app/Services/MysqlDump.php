<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/**
 * The MySQL snapshot in a remote backup, made by the mysqldump the server has.
 * That can be Oracle's client (the Docker image) or MariaDB's (most hosting), and
 * the flags suit both: a client skips a `--loose-` option it does not know.
 */
class MysqlDump
{
    /** What the shell answers when the command does not exist. */
    private const NOT_FOUND = 127;

    private const MAX_ERROR_LENGTH = 300;

    /** @param  array<string, mixed>  $config  a Laravel database connection */
    public function snapshot(string $path, array $config): void
    {
        $cnf = $path.'.cnf';
        $escape = fn ($v) => '"'.str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], (string) $v).'"';
        // The password goes in a private file, never on the command line where `ps` shows it.
        file_put_contents($cnf, "[client]\nuser=".$escape($config['username'])."\npassword=".$escape($config['password'])."\nhost=".$escape($config['host'])."\nport=".(int) ($config['port'] ?? 3306)."\n");
        chmod($cnf, 0600);
        try {
            $process = new Process([
                'mysqldump', '--defaults-extra-file='.$cnf,
                '--single-transaction', '--quick', '--skip-lock-tables',
                // Tablespaces need the PROCESS privilege and are not part of the app's data.
                '--no-tablespaces',
                // Oracle's client asks MariaDB for histogram tables it does not have, and
                // writes GTID state that a restore into another server refuses.
                '--loose-skip-column-statistics', '--loose-set-gtid-purged=OFF',
                '--result-file='.$path, '--', $config['database'],
            ]);
            $process->setTimeout(300);
            $process->run();
            if ($process->getExitCode() === self::NOT_FOUND) {
                throw new BackupFailed(__('mysqldump is not installed on this server, and a MySQL database cannot be backed up without it.'));
            }
            if (! $process->isSuccessful()) {
                $error = self::firstError($process->getErrorOutput(), (string) ($config['password'] ?? ''));
                throw new BackupFailed($error === null
                    ? __('The database snapshot failed. mysqldump stopped with exit code :code.', ['code' => $process->getExitCode()])
                    : __('The database snapshot failed. mysqldump said: :error', ['error' => $error]));
            }
        } finally {
            @unlink($cnf);
        }
    }

    /** The first line that is not a warning, without the program name and the password. */
    private static function firstError(string $stderr, string $password): ?string
    {
        foreach (preg_split('/\R/', $stderr) ?: [] as $line) {
            $line = trim((string) preg_replace('/[^\P{C}\t]/u', '', $line));
            if ($line === '' || stripos($line, 'warning') !== false) {
                continue;
            }
            $line = (string) preg_replace('/^(?:mysqldump|mariadb-dump):\s*/', '', $line);
            if ($password !== '') {
                $line = str_replace($password, '[redacted]', $line);
            }

            return mb_strimwidth($line, 0, self::MAX_ERROR_LENGTH, '…');
        }

        return null;
    }
}
