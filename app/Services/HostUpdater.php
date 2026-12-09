<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Install on a Docker host, through the updater service of compose.yaml.
 *
 * The app cannot pull its own image, and it must not hold the Docker socket: a
 * hole in the web app would then be a hole in the host. So it asks. It checks
 * the signed manifest as for any update, copies the database, and writes one
 * release number into storage/app/ota/update-request.json. The updater
 * (docker/updater.sh) takes that number and nothing else, pulls
 * ghcr.io/solutionmax/pharos:<number>, restarts app and scheduler, and reports
 * how far it is in its own volume, which the app can only read.
 */
class HostUpdater
{
    /** The only shape the updater accepts: x.y.z, no pre-release, no leading zeros. */
    public const VERSION_PATTERN = '/^(0|[1-9]\d{0,5})\.(0|[1-9]\d{0,5})\.(0|[1-9]\d{0,5})$/';

    /**
     * Where an install made from compose.yaml alone gets the current one, with the
     * updater service in it. The file of the newest release, from the public repository.
     */
    public const COMPOSE_URL = 'https://raw.githubusercontent.com/Solutionmax/pharos/main/compose.yaml';

    /** What the updater reports as it goes, in order. */
    public const STEPS = ['check', 'pull', 'restart', 'health', 'rollback', 'done'];

    /** A request the updater has not taken within this many seconds no longer blocks a new one. */
    public const REQUEST_TTL = 300;

    /** A running update that has said nothing for this long has stopped. */
    public const SILENT_AFTER = 900;

    public function __construct(protected Updater $updater, protected SelfUpdater $selfUpdater, protected MysqlDump $mysqldump) {}

    /**
     * Hand the newest verified release to the updater service.
     *
     * @return array{ok:bool,message:string,version?:string,backup?:?string}
     */
    public function request(?array $manifest = null): array
    {
        if (! $this->updater->managed()) {
            return $this->refuse(__('This installation does not run in Docker, so there is no updater service to ask.'));
        }

        if (! $this->updater->hostUpdaterConnected()) {
            return $this->refuse(__('No updater service is connected. Add it once with the new compose.yaml (see the Updates screen), or on the Docker host run docker compose pull && docker compose up -d in the directory containing compose.yaml.'));
        }

        $problem = $this->updater->hostUpdater()['problem'] ?? '';
        if ($problem !== '') {
            return $this->refuse(__('The updater service cannot update this installation: :problem', ['problem' => $problem]));
        }

        $manifest ??= $this->updater->latest(fresh: true);

        if ($manifest === null) {
            return $this->refuse(__('No verified release available.'));
        }

        if (($replay = $this->updater->replayProblem($manifest)) !== null) {
            return $this->refuse($replay);
        }

        $version = (string) $manifest['version'];
        $current = $this->updater->current();

        if (! preg_match(self::VERSION_PATTERN, $version)) {
            return $this->refuse(__('The updater service installs releases such as 1.5.1, not :version.', ['version' => $version]));
        }

        if (version_compare($version, $current, '<=')) {
            // As for a zip install: an older build may not survive the migrations the current one ran.
            return $this->refuse(__('Already on :current; the release server offers :version.', ['current' => $current, 'version' => $version]));
        }

        if ($this->busy()) {
            return $this->refuse(__('An update is already running on the Docker host. Wait for it to finish.'));
        }

        try {
            $backup = $this->backupDatabase();
        } catch (\Throwable $e) {
            return $this->refuse(__('The database could not be copied, so the update was not started: :error', ['error' => $e->getMessage()]));
        }

        // The asked file first: a fast refusal must never carry an earlier second than the ask it answers.
        $this->write($this->askedFile(), json_encode(['version' => $version, 'from' => $current, 'at' => now()->getTimestamp(), 'backup' => $backup]));
        $this->write((string) config('pharos.update.request_file'), json_encode(['version' => $version]));
        Audit::record('update.requested', null, array_filter(['version' => $version, 'from' => $current, 'backup' => $backup]));

        return [
            'ok' => true,
            'message' => __('Asked the updater service to install :version. The app restarts in a minute.', ['version' => $version]),
            'version' => $version,
            'backup' => $backup,
        ];
    }

    /**
     * How far the update on the host is, for the screen to poll.
     *
     * @return array{state:string,stage:string,message:string,target:string,from:string,at:int,backup:?string}
     */
    public function progress(): array
    {
        $asked = $this->asked();
        $idle = ['state' => 'idle', 'stage' => '', 'message' => '', 'target' => '', 'from' => '', 'at' => 0, 'backup' => null];

        if ($asked === null) {
            return $idle;
        }

        $base = [...$idle, 'target' => $asked['version'], 'from' => $asked['from'], 'at' => $asked['at'], 'backup' => $asked['backup']];
        $report = $this->report();

        // Not taken yet, or what is in the file is about an earlier request.
        if (is_file((string) config('pharos.update.request_file')) || $report === null || $report['at'] < $asked['at']) {
            return now()->getTimestamp() - $asked['at'] < self::REQUEST_TTL
                ? [...$base, 'state' => 'waiting', 'stage' => 'request', 'message' => __('Waiting for the updater service to take the request.')]
                : [...$base, 'state' => 'failed', 'stage' => 'request', 'message' => __('The updater service did not take the request. On the Docker host, docker compose logs updater says why.')];
        }

        if ($report['state'] === 'running' && now()->getTimestamp() - $report['at'] > self::SILENT_AFTER) {
            return [...$base, 'state' => 'failed', 'stage' => $report['step'], 'message' => __('The updater service stopped reporting during the update. On the Docker host, docker compose logs updater says why.')];
        }

        return [...$base, 'state' => $report['state'], 'stage' => $report['step'], 'message' => $report['message'], 'at' => $report['at']];
    }

    /** A request waits for the updater, or an update it took is still going. */
    public function busy(): bool
    {
        $request = (string) config('pharos.update.request_file');

        if (is_file($request) && now()->getTimestamp() - (int) filemtime($request) < self::REQUEST_TTL) {
            return true;
        }

        return $this->progress()['state'] === 'running';
    }

    /**
     * What the updater wrote last, every field checked: the file is the updater's,
     * but a value that is not what it writes is treated as no report at all.
     *
     * @return array{state:string,step:string,message:string,at:int}|null
     */
    protected function report(): ?array
    {
        $raw = @file_get_contents(rtrim((string) config('pharos.update.updater_dir'), '/').'/update-progress.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($data) || ! in_array($data['state'] ?? null, ['running', 'done', 'failed'], true)
            || ! in_array($data['step'] ?? null, self::STEPS, true) || ! is_int($data['at'] ?? null)) {
            return null;
        }

        return [
            'state' => $data['state'],
            'step' => $data['step'],
            'message' => is_string($data['message'] ?? null) ? Str::limit($data['message'], 400) : '',
            'at' => $data['at'],
        ];
    }

    /** @return array{version:string,from:string,at:int,backup:?string}|null */
    protected function asked(): ?array
    {
        $raw = @file_get_contents($this->askedFile());
        $data = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($data) || ! is_string($data['version'] ?? null) || ! is_int($data['at'] ?? null)) {
            return null;
        }

        return [
            'version' => $data['version'],
            'from' => is_string($data['from'] ?? null) ? $data['from'] : '',
            'at' => $data['at'],
            'backup' => is_string($data['backup'] ?? null) ? $data['backup'] : null,
        ];
    }

    /** The app's own note of what it asked for, next to the request; the updater never reads it. */
    protected function askedFile(): string
    {
        return dirname((string) config('pharos.update.request_file')).'/update-asked.json';
    }

    /**
     * A copy of the database in storage/app/backups/<version>-<Ymd-His>/database, the
     * same folders and the same retention as the backups of a zip install. SQLite with
     * VACUUM INTO, MySQL with mysqldump; another database is the operator's to dump.
     * The name of the folder, or null when nothing was copied.
     */
    protected function backupDatabase(): ?string
    {
        $driver = DB::getDriverName();
        $name = $this->updater->current().'-'.now()->format('Ymd-His');
        $folder = $this->selfUpdater->backupsDir().'/'.$name;

        if ($driver === 'sqlite') {
            if (! is_file((string) DB::getDatabaseName())) {
                return null;
            }
            File::ensureDirectoryExists($folder);
            $this->selfUpdater->backupDatabase($folder);
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            File::ensureDirectoryExists($folder.'/database');
            $this->mysqldump->snapshot($folder.'/database/database.sql', DB::connection()->getConfig());
        } else {
            return null;
        }

        $this->selfUpdater->prune([$name]);

        return $name;
    }

    /** Whole or not at all: the updater may look at the moment it is written. */
    protected function write(string $path, string|false $content): void
    {
        File::ensureDirectoryExists(dirname($path));
        $tmp = $path.'.'.Str::random(8).'.tmp';
        file_put_contents($tmp, (string) $content);
        rename($tmp, $path);
    }

    /** @return array{ok:false,message:string} */
    protected function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
