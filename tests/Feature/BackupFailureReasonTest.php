<?php

namespace Tests\Feature;

use App\Services\BackupFailed;
use App\Services\BackupFailureReason;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToWriteFile;
use Tests\TestCase;

/**
 * What the destination card says when a remote backup fails: the reason the
 * operator can act on, never one sentence for every cause.
 */
class BackupFailureReasonTest extends TestCase
{
    private const GENERIC = 'Verify destination, credentials and server access. The server log has the details.';

    public function test_a_reason_of_our_own_is_shown_as_it_is(): void
    {
        $this->assertSame('Only this.', BackupFailureReason::describe(new BackupFailed('Only this.')));
    }

    public function test_sftp_failures_say_which_step_failed_even_when_wrapped(): void
    {
        $this->assertSame('The SFTP server refused the username or password.', BackupFailureReason::describe(
            UnableToWriteFile::atLocation('x.zip', 'auth', UnableToAuthenticate::withPassword('Permission denied'))
        ));
        $this->assertSame("The SFTP server's host key does not match the fingerprint. Pharos compares the server's ED25519 key when it has one, then ECDSA, then RSA: use the fingerprint of that key.", BackupFailureReason::describe(
            UnableToEstablishAuthenticityOfHost::becauseTheAuthenticityCantBeEstablished('sftp.example.net')
        ));
        $this->assertSame('The SFTP server could not be reached.', BackupFailureReason::describe(
            UnableToConnectToSftpHost::atHostname('sftp.example.net')
        ));
    }

    public function test_storage_errors_name_the_code_the_storage_answered(): void
    {
        $refused = new S3Exception('Error executing "PutObject"; AWS HTTP error: 403 SignatureDoesNotMatch', new Command('PutObject'), ['code' => 'SignatureDoesNotMatch']);

        $this->assertSame('The storage refused the request: SignatureDoesNotMatch.', BackupFailureReason::describe(
            UnableToWriteFile::atLocation('x.zip', 'refused', $refused)
        ));
    }

    public function test_connection_and_certificate_errors_keep_only_the_curl_sentence(): void
    {
        $request = new Request('PUT', 'https://s3.example.net/bucket/pharos.zip');
        $refused = new ConnectException("cURL error 7: Failed to connect to s3.example.net port 443 after 2 ms: Couldn't connect to server (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://s3.example.net/bucket/pharos.zip", $request);
        $untrusted = new RequestException('cURL error 60: SSL certificate problem: self-signed certificate (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://s3.example.net/bucket/pharos.zip', $request);

        $this->assertSame("The storage could not be reached: Failed to connect to s3.example.net port 443 after 2 ms: Couldn't connect to server.", BackupFailureReason::describe(
            new AwsException('Error executing "PutObject"', new Command('PutObject'), ['connection_error' => true], $refused)
        ));
        $this->assertSame('The storage could not be reached: SSL certificate problem: self-signed certificate.', BackupFailureReason::describe(
            new AwsException('Error executing "PutObject"', new Command('PutObject'), [], $untrusted)
        ));
    }

    public function test_anything_else_points_at_the_log(): void
    {
        $this->assertSame(self::GENERIC, BackupFailureReason::describe(new \RuntimeException('Archive failed')));
    }

    public function test_the_log_line_follows_the_whole_chain_without_secrets(): void
    {
        $e = UnableToWriteFile::atLocation('x.zip', 'write failed for hunter2-secret', UnableToAuthenticate::withPassword());

        $line = BackupFailureReason::details($e, ['hunter2-secret', '']);

        $this->assertStringContainsString(UnableToWriteFile::class, $line);
        $this->assertStringContainsString(UnableToAuthenticate::class, $line);
        $this->assertStringContainsString('[redacted]', $line);
        $this->assertStringNotContainsString('hunter2-secret', $line);
    }

    public function test_a_folder_the_server_refuses_is_named_as_the_folder(): void
    {
        $reason = 'The server would not write in that folder. Check that it exists and that this user may write to it.';

        $this->assertSame($reason, BackupFailureReason::describe(UnableToCreateDirectory::atLocation('backups', 'Permission denied')));
        $this->assertSame($reason, BackupFailureReason::describe(UnableToWriteFile::atLocation('x.zip', 'not able to write the file')));
    }
}
