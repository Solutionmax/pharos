<?php

namespace App\Services;

use App\Models\BackupDestination;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use Psr\Http\Message\RequestInterface;

class RemoteBackup
{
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

            return new Filesystem(new BoundedSftpAdapter(new SftpConnectionProvider(host: $ip, username: $c['username'], password: $secret['password'], port: (int) ($c['port'] ?? 22), timeout: 20, maxTries: 1, hostFingerprint: $c['fingerprint']), $c['root'] ?? '/', $maxReadBytes, $deadline));
        }
        $endpoint = $c['endpoint'] ?? 'https://s3.'.($c['region'] ?? 'us-east-1').'.amazonaws.com';
        $parts = parse_url($endpoint);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []) {
            throw new BackupFailed(__('Storage endpoint must use HTTPS without credentials or query strings.'));
        }
        $handler = function (RequestInterface $request, array $options) use ($allow, $maxReadBytes, $deadline) {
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

            return (new Client(['handler' => new CurlHandler]))->sendAsync($request, $options);
        };
        $client = new S3Client(['version' => 'latest', 'region' => $c['region'], 'endpoint' => $endpoint, 'use_path_style_endpoint' => true, 'credentials' => ['key' => $secret['key'], 'secret' => $secret['secret']], 'http_handler' => $handler, 'retries' => 0]);

        return new Filesystem(new AwsS3V3Adapter($client, $c['bucket'], $c['prefix'] ?? ''));
    }

    public function run(BackupDestination $destination): bool
    {
        // The callers say "skipped"; this only makes sure nothing slips through.
        if (FallbackCopy::holds($destination)) {
            return false;
        }
        $lock = Cache::lock('pharos:remote-backup', 600);
        if (! $lock->get()) {
            // Said on the card: otherwise Back up now looks like it did nothing.
            $destination->update(['last_error' => __('Another backup is still running. Try again in a few minutes.')]);

            return false;
        }
        $path = null;
        $plain = null;
        $source = null;
        $returned = null;
        try {
            $destination->update(['last_attempt_at' => now(), 'last_error' => null]);
            try {
                $passphrase = BackupPassphrase::get();
            } catch (\RuntimeException) {
                $destination->update(['last_error' => __('Backup failed: the backup passphrase cannot be read. Set it again.')]);

                return false;
            }
            $deadline = microtime(true) + 300;
            // With a passphrase the archive is encrypted and may carry .env; without
            // one it leaves .env (APP_KEY) out, so the bucket alone opens nothing.
            $plain = $this->archive->create(includeEnv: $passphrase !== null);
            $path = $plain;
            if ($passphrase !== null) {
                $path = $plain.BackupCrypto::EXTENSION;
                $this->crypto->encryptFile($plain, $path, $passphrase);
                @unlink($plain);
            }
            $expectedBytes = filesize($path);
            if ($expectedBytes === false) {
                throw new \RuntimeException('Archive size unavailable');
            }
            $fs = $this->filesystem($destination, $expectedBytes, $deadline);
            $name = basename($path);
            $source = fopen($path, 'rb');
            $fs->writeStream($name, $source, ['visibility' => 'private']);
            $returned = $fs->readStream($name);
            $hash = hash_init('sha256');
            hash_update_stream($hash, $returned);
            if (! hash_equals(hash_file('sha256', $path), hash_final($hash))) {
                throw new BackupFailed(__('The copy read back from the destination does not match the archive.'));
            }
            $destination->update(['last_success_at' => now(), 'last_error' => null]);

            return true;
        } catch (\Throwable $e) {
            // The card gets a reason the operator can act on, the log the whole chain.
            // Exception texts are not ours to trust, so the secrets this run knows go out.
            $secrets = [...self::secrets($destination), $passphrase ?? null];
            Log::warning('Remote backup failed.', ['destination' => $destination->id, 'driver' => $destination->driver, 'error' => BackupFailureReason::details($e, $secrets)]);
            $destination->update(['last_error' => BackupFailureReason::redact(__('Backup failed. :reason', ['reason' => BackupFailureReason::describe($e)]), $secrets)]);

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
            $lock->release();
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
