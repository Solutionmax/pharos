<?php

namespace App\Services;

use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToWriteFile;

/**
 * Turns a failed remote backup into one sentence for the destination card, and a
 * line with the whole exception chain for the server log. The card used to say the
 * same thing for every cause, which sent people after their credentials when the
 * server simply had no mysqldump.
 */
class BackupFailureReason
{
    public static function describe(\Throwable $e): string
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $reason = self::known($cause);
            if ($reason !== null) {
                return $reason;
            }
        }
        // Last, because these wrap the causes above: the server let us in and then refused the file.
        if ($e instanceof UnableToCreateDirectory || $e instanceof UnableToWriteFile) {
            return __('The server would not write in that folder. Check that it exists and that this user may write to it.');
        }

        return __('Verify destination, credentials and server access. The server log has the details.');
    }

    /**
     * Every exception in the chain as `Class: message`, with the given secrets taken out.
     *
     * @param  list<string|null>  $secrets
     */
    public static function details(\Throwable $e, array $secrets): string
    {
        $parts = [];
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $parts[] = $cause::class.': '.$cause->getMessage();
        }

        return self::redact(implode(' <- ', $parts), $secrets);
    }

    /** @param  list<string|null>  $secrets */
    public static function redact(string $text, array $secrets): string
    {
        $secrets = array_values(array_filter($secrets, fn ($secret) => is_string($secret) && $secret !== ''));

        return $secrets === [] ? $text : str_replace($secrets, '[redacted]', $text);
    }

    private static function known(\Throwable $cause): ?string
    {
        return match (true) {
            $cause instanceof BackupFailed => $cause->getMessage(),
            $cause instanceof UnableToAuthenticate => __('The SFTP server refused the username or password.'),
            $cause instanceof UnableToEstablishAuthenticityOfHost => __("The SFTP server's host key does not match the fingerprint. Pharos compares the server's ED25519 key when it has one, then ECDSA, then RSA: use the fingerprint of that key."),
            $cause instanceof UnableToConnectToSftpHost => __('The SFTP server could not be reached.'),
            $cause instanceof S3Exception && self::code($cause) !== null => __('The storage refused the request: :code.', ['code' => self::code($cause)]),
            self::unanswered($cause) && self::curlError($cause) !== null => __('The storage could not be reached: :error.', ['error' => self::curlError($cause)]),
            default => null,
        };
    }

    /** S3 error codes are plain words such as SignatureDoesNotMatch or NoSuchBucket. */
    private static function code(S3Exception $e): ?string
    {
        $code = (string) $e->getAwsErrorCode();

        return preg_match('/^[A-Za-z0-9.]{1,64}$/', $code) ? $code : null;
    }

    /** No answer at all: refused, timed out, unknown host or a certificate that is not trusted. */
    private static function unanswered(\Throwable $e): bool
    {
        return $e instanceof ConnectException || ($e instanceof RequestException && ! $e->hasResponse());
    }

    /** "cURL error 60: SSL certificate problem: … (see https://…) for https://…" keeps the middle. */
    private static function curlError(\Throwable $e): ?string
    {
        if (! preg_match('/cURL error \d+: (.+?)(?: \(see [^)]*\))?(?: for \S+)?$/s', $e->getMessage(), $m)) {
            return null;
        }

        return mb_strimwidth(rtrim(trim($m[1]), '.'), 0, 200, '…');
    }
}
