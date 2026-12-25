<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class BackupArchive
{
    public function __construct(private MysqlDump $mysqldump = new MysqlDump) {}

    /**
     * @param  bool  $includeEnv  .env holds APP_KEY, which opens every encrypted
     *                            field in the database next to it. RemoteBackup
     *                            only asks for it when the archive gets encrypted.
     */
    public function create(?string $sqliteSource = null, bool $includeEnv = true): string
    {
        $dir = storage_path('app/private/remote-backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $path = $dir.'/pharos-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(8)).'.zip';
        $snapshot = $path.'.database';
        $zip = new \ZipArchive;
        try {
            $connection = DB::connection();
            $driver = $sqliteSource ? 'sqlite' : $connection->getDriverName();
            // The backup holds its own lock while it runs: restored, that lock would block backups.
            $locks = $connection->getTablePrefix().(config('cache.stores.database.lock_table') ?: 'cache_locks');
            if ($driver === 'sqlite') {
                $source = new \SQLite3($sqliteSource ?? $connection->getConfig('database'), SQLITE3_OPEN_READONLY);
                // Someone else writes now and then, the screen that follows this backup included.
                $source->busyTimeout(5000);
                $copy = new \SQLite3($snapshot);
                if (! $source->backup($copy)) {
                    throw new \RuntimeException('Snapshot failed');
                }
                if ($copy->querySingle('PRAGMA integrity_check') !== 'ok') {
                    throw new \RuntimeException('Snapshot invalid');
                }
                if ($copy->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '".\SQLite3::escapeString($locks)."'")) {
                    $copy->exec('DELETE FROM "'.str_replace('"', '""', $locks).'"');
                }
                $source->close();
                $copy->close();
                $databaseName = 'database/database.sqlite';
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                $this->mysqldump->snapshot($snapshot, $connection->getConfig());
                file_put_contents($snapshot, "\n-- Cache locks belong to the server that made this dump.\nDELETE FROM `".str_replace('`', '``', $locks)."`;\n", FILE_APPEND);
                $databaseName = 'database/database.sql';
            } else {
                throw new \RuntimeException('Unsupported backup database');
            }
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new \RuntimeException('Archive failed');
            }
            $zip->addFile($snapshot, $databaseName);
            $root = base_path();
            $publicRoot = realpath(public_path());
            if ($publicRoot === false || ! is_dir($publicRoot)) {
                throw new \RuntimeException('Configured public directory is unavailable');
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), function ($file) use ($root, $publicRoot) {
                $relative = substr($file->getPathname(), strlen($root) + 1);
                if ($file->isLink() || $file->getPathname() === $publicRoot || $relative === 'public' || str_starts_with($relative, 'public/')) {
                    return false;
                }
                if (preg_match('#^(?:\.git|vendor|node_modules|bootstrap/cache)(?:/|$)#', $relative)) {
                    return false;
                }
                if (str_starts_with($relative, 'storage/')) {
                    return in_array($relative, ['storage/app', 'storage/app/public'], true) || str_starts_with($relative, 'storage/app/public/');
                }
                if (preg_match('#^database/.*\.sqlite(?:-wal|-shm|-journal)?$#', $relative)) {
                    return false;
                }

                return true;
            }));
            foreach ($iterator as $file) {
                if (! $file->isFile()) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root) + 1);
                if (! str_starts_with(basename($relative), '.env')) {
                    $zip->addFile($file->getPathname(), $relative);
                }
            }
            // By its own path and not from the walk above: that skips links, and a deploy tool links .env.
            $env = app()->environmentPath().'/.env';
            $envFile = is_file($env);
            if ($includeEnv && $envFile) {
                $zip->addFile($env, '.env');
            }
            // A Docker install has no .env inside the container: without this its archive would
            // promise APP_KEY and not hold it, and the encrypted fields would be lost with the server.
            if ($includeEnv && ! $envFile) {
                $previous = implode(',', array_filter((array) config('app.previous_keys')));
                $zip->addFromString('.env', 'APP_KEY='.config('app.key')."\n".($previous === '' ? '' : 'APP_PREVIOUS_KEYS='.$previous."\n"));
            }
            // One authoritative public tree, independent of a split-hosting application layout.
            $publicFiles = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($publicRoot, \FilesystemIterator::SKIP_DOTS), function ($file) {
                return ! $file->isLink() && ! str_starts_with($file->getFilename(), '.env') && ! in_array($file->getFilename(), ['.git', 'vendor', 'node_modules'], true);
            }));
            foreach ($publicFiles as $file) {
                if ($file->isFile()) {
                    $zip->addFile($file->getPathname(), 'public/'.substr($file->getPathname(), strlen($publicRoot) + 1));
                }
            }
            $zip->addFromString('BACKUP-LAYOUT.json', json_encode(['public_prefix' => 'public/', 'public_source' => $publicRoot, 'application_source' => $root], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $zip->addFromString('BACKUP-README.txt', match (true) {
                $includeEnv && $envFile => 'Pharos backup. Restore application files and .env (preserves APP_KEY), ',
                $includeEnv => 'Pharos backup of an install without an .env file, such as Docker. The .env in here holds only APP_KEY: put it in the environment of the new container (the .env next to compose.yaml) before the first start. Your compose file and its other settings are not in this archive. Restore application files, ',
                default => 'Pharos backup WITHOUT .env: it was not encrypted, so .env and its APP_KEY were left out. Restore .env with the original APP_KEY from your own copy; without it the encrypted fields in the database cannot be read. Restore application files, ',
            }."uploaded storage/app/public; restore the public/ archive prefix into the CURRENT configured document root (see BACKUP-LAYOUT.json), then restore database/database.sqlite or import database/database.sql. Install Composer dependencies from composer.lock. Keep this archive private: it contains credentials and account data.\n");
            if (! $zip->close()) {
                throw new \RuntimeException('Archive failed');
            }chmod($path, 0600);

            return $path;
        } catch (\Throwable $e) {
            try {
                @$zip->close();
            } catch (\ValueError) {
                // Never opened, or closing is what failed. The reason is in $e, and that is the one to report.
            }
            @unlink($path);
            throw $e;
        } finally {
            @unlink($snapshot);
        }
    }
}
