<?php

namespace App\Services;

use App\Models\BackupDestination;
use App\Models\BackupRun;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use Psr\Http\Message\RequestInterface;

class RemoteBackup
{
    /** The names BackupArchive gives, encrypted or not: how our backups are told from other files. */
    private const FILE_NAME = '/^pharos-\d{8}-\d{6}-[0-9a-f]{16}\.zip(\.enc)?$/D';

    /** For counting and cleaning up after a backup. */
    private const TIDY_SECONDS = 60;

    /** Hears how many bytes of the current transfer are over the line; only set while a backup runs. */
    private ?\Closure $moved = null;

    public function __construct(private BackupArchive $archive, private SafeHttp $safe, private BackupCrypto $crypto = new BackupCrypto) {}

    public function filesystem(BackupDestination $destination, int $maxReadBytes = 16777216, ?float $deadline = null): Filesystem
    {
        $deadline ??= microtime(true) + 300;
        $c = $destination->configuration;
        $secret = $destination->credentials;
        $allow = (bool) ($c['allow_private'] ?? false);
        if ($destination->driver === 'sftp') {
            if (! SftpFingerprint::valid($c['fingerprint'] ?? null)) {
                throw new BackupFailed(__('A verified SSH host fingerprint is required.'));
            }
            $ip = $allow ? $this->safe->resolveOwn($c['host']) : $this->safe->resolve($c['host']);

            return new Filesystem(new BoundedSftpAdapter(new SftpConnectionProvider(host: $ip, username: $c['username'], password: $secret['password'], port: (int) ($c['port'] ?? 22), timeout: 20, maxTries: 1, hostFingerprint: $c['fingerprint']), $c['root'] ?? '/', $maxReadBytes, $deadline, $this->moved));
        }
        $endpoint = $c['endpoint'] ?? 'https://s3.'.($c['region'] ?? 'us-east-1').'.amazonaws.com';
        $parts = parse_url($endpoint);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []) {
            throw new BackupFailed(__('Storage endpoint must use HTTPS without credentials or query strings.'));
        }
        $sent = 0; // a large archive goes up in several PUTs
        $handler = function (RequestInterface $request, array $options) use ($allow, $maxReadBytes, $deadline, &$sent) {
            $url = (string) $request->getUri();
            if (! str_starts_with($url, 'https://')) {
                throw new \RuntimeException('HTTPS storage required');
            }
            $host = $request->getUri()->getHost();
            $ip = $allow ? $this->safe->resolveOwn($host) : $this->safe->resolve($host);
            $options['allow_redirects'] = false;
            $options['verify'] = true;
            $options = array_replace($options, TransferLimits::options($request->getMethod() === 'GET' ? $maxReadBytes : 262144, 60, $deadline));
            $options['curl'][CURLOPT_RESOLVE] = [$host.':'.($request->getUri()->getPort() ?? 443).':'.$ip];

            $moved = $this->moved;
            $up = $request->getMethod() === 'PUT';
            if ($moved && ($up || $request->getMethod() === 'GET')) {
                $before = $sent;
                $sent += $up ? (int) $request->getBody()->getSize() : 0;
                $options['progress'] = function ($total, $received, $size, $uploaded) use ($moved, $up, $before): void {
                    $moved($up ? $before + (int) $uploaded : (int) $received);
                };
            }

            return (new Client(['handler' => new CurlHandler]))->sendAsync($request, $options);
        };
        $client = new S3Client(['version' => 'latest', 'region' => $c['region'], 'endpoint' => $endpoint, 'use_path_style_endpoint' => true, 'credentials' => ['key' => $secret['key'], 'secret' => $secret['secret']], 'http_handler' => $handler, 'retries' => 0]);

        return new Filesystem(new AwsS3V3Adapter($client, $c['bucket'], $c['prefix'] ?? ''));
    }

    public function run(BackupDestination $destination, bool $nightly = false): bool
    {
        // The callers say "skipped"; this only makes sure nothing slips through.
        if (FallbackCopy::holds($destination)) {
            return false;
        }
        $lock = Cache::lock('pharos:remote-backup', BackupRun::MAX_SECONDS);
        if (! $lock->get()) {
            // Said on the card: otherwise Back up now looks like it did nothing.
            $destination->update(['last_error' => __('Another backup is still running. Try again in a few minutes.')]);

            return false;
        }
        $path = null;
        $plain = null;
        $source = null;
        $returned = null;
        $run = null;
        try {
            $destination->update(['last_attempt_at' => now(), 'last_error' => null]);
            $run = BackupRun::begin($destination, $nightly, BackupPassphrase::isSet());
            try {
                $passphrase = BackupPassphrase::get();
            } catch (\RuntimeException) {
                $error = __('Backup failed: the backup passphrase cannot be read. Set it again.');
                $destination->update(['last_error' => $error]);
                $run->finish($error);

                return false;
            }
            $deadline = microtime(true) + 300;
            // With a passphrase the archive is encrypted and may carry .env; without
            // one it leaves .env (APP_KEY) out, so the bucket alone opens nothing.
            $plain = $this->archive->create(includeEnv: $passphrase !== null);
            $path = $plain;
            if ($passphrase !== null) {
                $run->step('encrypt');
                $path = $plain.BackupCrypto::EXTENSION;
                $this->crypto->encryptFile($plain, $path, $passphrase);
                @unlink($plain);
            }
            $expectedBytes = filesize($path);
            if ($expectedBytes === false) {
                throw new \RuntimeException('Archive size unavailable');
            }
            $this->moved = $run->moved(...);
            $run->step('upload', $expectedBytes);
            $fs = $this->filesystem($destination, $expectedBytes, $deadline);
            $name = basename($path);
            $source = fopen($path, 'rb');
            $fs->writeStream($name, $source, ['visibility' => 'private']);
            $run->step('check', $expectedBytes);
            $returned = $fs->readStream($name);
            $hash = hash_init('sha256');
            hash_update_stream($hash, $returned);
            if (! hash_equals(hash_file('sha256', $path), hash_final($hash))) {
                throw new BackupFailed(__('The copy read back from the destination does not match the archive.'));
            }
            $destination->update(['last_success_at' => now(), 'last_error' => null]);
            $this->moved = null;
            $run->landed($name);
            $this->tidy($destination, $run);
            $run->finish();

            return true;
        } catch (\Throwable $e) {
            // The card gets a reason the operator can act on, the log the whole chain.
            // Exception texts are not ours to trust, so the secrets this run knows go out.
            $secrets = [...self::secrets($destination), $passphrase ?? null];
            Log::warning('Remote backup failed.', ['destination' => $destination->id, 'driver' => $destination->driver, 'error' => BackupFailureReason::details($e, $secrets)]);
            $reason = BackupFailureReason::redact(BackupFailureReason::describe($e), $secrets);
            $destination->update(['last_error' => __('Backup failed. :reason', ['reason' => $reason])]);
            $run?->finish($reason);

            return false;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($returned)) {
                fclose($returned);
            }
            foreach (array_filter([$plain, $path]) as $file) {
                @unlink($file);
            }
            $this->moved = null;
            $lock->release();
        }
    }

    /**
     * After a backup that is in and checked: older ones past their term go, and what is left is
     * counted. Both are read there, not added up here, so backups from before and those cleaned up
     * by hand count as they are. The backup is safe by now: nothing here can turn it into a failure.
     */
    private function tidy(BackupDestination $destination, BackupRun $run): void
    {
        try {
            $until = microtime(true) + self::TIDY_SECONDS;
            $fs = $this->filesystem($destination, deadline: $until);
            $there = self::backups($fs);
            // Somebody may have chosen to keep more while this backup was under way.
            $destination->refresh();
            if ($expired = BackupRetention::expired($destination, array_keys($there))) {
                $tried = $this->remove($fs, $expired, $destination, $until - 10);
                // SFTP does not say whether a file went, so look again.
                $there = self::backups($fs);
                $refused = array_intersect($tried, array_keys($there)) !== [];
                $run->tidied(array_values(array_diff($tried, array_keys($there))), $refused ? count(array_intersect($expired, array_keys($there))) : 0);
            }
            $destination->update(['stored_count' => count($there), 'stored_bytes' => array_sum($there), 'stored_dates' => array_values(array_filter(array_map(BackupRetention::madeAt(...), array_keys($there))))]);
        } catch (\Throwable $e) {
            Log::info('Backups at the destination could not be counted.', ['destination' => $destination->id, 'error' => BackupFailureReason::details($e, self::secrets($destination))]);
            rescue(fn () => $destination->update(['stored_count' => null, 'stored_bytes' => null, 'stored_dates' => null]));
        }
    }

    /** @return array<string, int> name => bytes of the backups there, whoever made them */
    private static function backups(Filesystem $fs): array
    {
        $there = [];
        foreach ($fs->listContents('') as $file) {
            if ($file instanceof FileAttributes && preg_match(self::FILE_NAME, basename($file->path()))) {
                $there[basename($file->path())] = (int) $file->fileSize();
            }
        }

        return $there;
    }

    /**
     * @param  list<string>  $names
     * @return list<string> the ones it got to
     */
    private function remove(Filesystem $fs, array $names, BackupDestination $destination, float $until): array
    {
        $tried = [];
        foreach ($names as $name) {
            if (microtime(true) >= $until) {
                break;
            }
            $tried[] = $name;
            try {
                $fs->delete($name);
            } catch (\Throwable $e) {
                // The next one would get the same answer.
                Log::warning('An old backup could not be removed.', ['destination' => $destination->id, 'error' => BackupFailureReason::details($e, self::secrets($destination))]);
                break;
            }
        }

        return $tried;
    }

    /**
     * Connect, write a 1 KB file, read it back and remove it: what a backup needs from
     * the destination, without making one. The result stays on the destination; the
     * backup status (last success, last error) is left alone.
     */
    public function test(BackupDestination $destination): bool
    {
        $started = microtime(true);
        $name = 'pharos-test-'.bin2hex(random_bytes(6)).'.txt';
        $body = str_pad("Pharos tested this destination. This file is removed at once; if it is still here, it is safe to delete.\n", 1024, '.');
        $fs = null;
        try {
            $fs = $this->filesystem($destination, 4096, $started + 60);
            $fs->write($name, $body, ['visibility' => 'private']);
            $returned = $fs->read($name);
            $fs->delete($name);
            if ($returned !== $body) {
                throw new BackupFailed(__('The test file read back from the destination does not match.'));
            }
            $destination->update(['tested_at' => now(), 'test_ms' => (int) round((microtime(true) - $started) * 1000), 'test_error' => null]);

            return true;
        } catch (\Throwable $e) {
            try {
                $fs?->delete($name);
            } catch (\Throwable) {
                // Nothing was written, or the connection is gone: the reason below says which.
            }
            $secrets = self::secrets($destination);
            Log::warning('Backup destination test failed.', ['destination' => $destination->id, 'driver' => $destination->driver, 'error' => BackupFailureReason::details($e, $secrets)]);
            $destination->update(['tested_at' => now(), 'test_ms' => null, 'test_error' => BackupFailureReason::redact(BackupFailureReason::describe($e), $secrets)]);

            return false;
        }
    }

    /** @return list<string|null> */
    private static function secrets(BackupDestination $destination): array
    {
        $database = config('database.connections.'.config('database.default').'.password');
        try {
            // Reading them decrypts them with APP_KEY, which fails after a key change.
            $credentials = (array) $destination->getAttribute('credentials');
        } catch (\Throwable) {
            // Unreadable credentials are the failure being reported, not a second one.
            $credentials = [];
        }

        return [$credentials['password'] ?? null, $credentials['secret'] ?? null, is_string($database) ? $database : null];
    }
}
