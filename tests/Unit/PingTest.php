<?php

namespace Tests\Unit;

use App\Enums\CheckType;
use App\Models\Check;
use App\Services\Ping;
use App\Services\Probe;
use App\Services\ProbeResult;
use App\Services\SafeHttp;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** The system's ping program: what it is given, and what its answers mean. */
class PingTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/pharos-ping-'.bin2hex(random_bytes(6));
        mkdir($this->folder, 0700);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->folder.'/*') ?: []);
        rmdir($this->folder);
        parent::tearDown();
    }

    /** A stand in for ping: says this, on standard output or standard error, and writes down how it was called. */
    private function program(string $says, int $exit = 0, string $error = ''): Ping
    {
        $path = $this->folder.'/ping';
        file_put_contents($this->folder.'/out', $says);
        file_put_contents($this->folder.'/err', $error);
        file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' \"\$LC_ALL\" \"\$@\" > {$this->folder}/called\ncat {$this->folder}/out\ncat {$this->folder}/err >&2\nexit $exit\n");
        chmod($path, 0700);

        return new Ping($path);
    }

    private function stats(int $received, string $extra = ''): string
    {
        return "PING 203.0.113.12 (203.0.113.12) 56(84) bytes of data.\n\n--- 203.0.113.12 ping statistics ---\n3 packets transmitted, $received received, {$extra}0% packet loss, time 402ms\n"
            .($received > 0 ? "rtt min/avg/max/mdev = 11.200/12.400/13.800/0.900 ms\n" : "\n");
    }

    /** @return list<string> */
    private function called(): array
    {
        return file($this->folder.'/called', FILE_IGNORE_NEW_LINES) ?: [];
    }

    private function probe(string $target, Ping $ping, bool $private = false): ProbeResult
    {
        $this->app->instance(Ping::class, $ping);
        $safe = new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (['db-01.example.net' => ['203.0.113.12'], 'nas.lan.test' => ['192.168.1.20'], 'self.example.net' => ['127.0.0.1'], 'v6.example.net' => ['2606:4700::1111']][$host] ?? []);
            }
        };

        return (new Probe($safe))->run((new Check)->forceFill(['type' => CheckType::Ping, 'target' => $target, 'timeout_seconds' => 5, 'allow_private' => $private]));
    }

    public function test_one_answer_is_enough_and_the_time_is_the_average(): void
    {
        $result = $this->probe('db-01.example.net', $this->program($this->stats(3)));
        $this->assertTrue($result->ok);
        $this->assertSame(12, $result->latencyMs);
        $this->assertSame('3 of 3 answers', $result->message);

        $result = $this->probe('db-01.example.net', $this->program($this->stats(1)));
        $this->assertTrue($result->ok);
        $this->assertSame('1 of 3 answers', $result->message);
    }

    public function test_it_reads_the_smaller_ping_of_alpine_as_well(): void
    {
        $result = $this->probe('db-01.example.net', $this->program("3 packets transmitted, 2 packets received, 33% packet loss\nround-trip min/avg/max = 0.050/7.600/9.070 ms\n"));

        $this->assertSame([true, 8, '2 of 3 answers'], [$result->ok, $result->latencyMs, $result->message]);
    }

    public function test_the_program_gets_the_resolved_address_and_no_name(): void
    {
        $this->probe('db-01.example.net', $this->program($this->stats(3)));
        $called = $this->called();
        $this->assertSame('C', $called[0], 'the answer is read in one language');
        $this->assertSame('203.0.113.12', end($called));
        $this->assertStringNotContainsString('db-01', implode(' ', $called));

        $this->probe('v6.example.net', $this->program($this->stats(3)));
        $called = $this->called();
        $this->assertSame('2606:4700::1111', end($called));
    }

    public function test_no_answer_is_down(): void
    {
        foreach ([$this->program($this->stats(0), 1), $this->program($this->stats(0, '+3 errors, '), 1), $this->program('', 2, "ping: connect: Network is unreachable\n")] as $ping) {
            $result = $this->probe('db-01.example.net', $ping);
            $this->assertFalse($result->ok);
            $this->assertFalse($result->inconclusive);
            $this->assertSame('No response', $result->message);
        }
    }

    /** "No route to host" and every other wording: a server that can ping itself can ping, so it is about the target. */
    public function test_a_failure_it_does_not_know_is_down_when_this_server_can_ping(): void
    {
        $path = $this->folder.'/ping';
        file_put_contents($this->folder.'/self', $this->stats(1));
        file_put_contents($path, "#!/bin/sh\nfor last; do :; done\nif [ \"\$last\" = 127.0.0.1 ]; then cat {$this->folder}/self; exit 0; fi\necho 'ping: sendmsg: No route to host' >&2\nexit 2\n");
        chmod($path, 0700);
        $result = $this->probe('db-01.example.net', new Ping($path));

        $this->assertSame([false, false, 'No response'], [$result->ok, $result->inconclusive, $result->message]);
    }

    /** About this server, so it says nothing about the one that is watched. */
    public function test_a_server_that_cannot_ping_says_nothing_about_the_target(): void
    {
        $this->assertTrue($this->probe('db-01.example.net', new Ping($this->folder.'/not-there'))->inconclusive, 'missing');
        foreach (['no socket' => ['', 2, 'ping: socket: Operation not permitted'], 'may not run' => ['', 126, 'Permission denied'], 'firewall' => [$this->stats(0), 1, 'ping: sendmsg: Operation not permitted'], 'another ping' => ['', 1, "ping: invalid option -- 'n'"]] as $name => $case) {
            $result = $this->probe('db-01.example.net', $this->program(...$case));
            $this->assertTrue($result->inconclusive, $name);
            $this->assertFalse($result->ok, $name);
            $this->assertSame(Ping::UNAVAILABLE, $result->message, $name);
        }
        $this->assertFalse((new Ping($this->folder.'/not-there'))->isAvailable());
        $this->assertTrue($this->program($this->stats(1))->isAvailable());
    }

    public function test_hosting_that_may_not_start_programs_cannot_ping_and_does_not_break(): void
    {
        $code = 'require "vendor/autoload.php"; $ping = new App\\Services\\Ping; echo json_encode([$ping->isAvailable(), $ping->run("203.0.113.12", 1)->message]);';
        $process = new Process([PHP_BINARY, '-d', 'disable_functions=proc_open', '-r', $code], base_path());
        $process->run();

        $this->assertSame(json_encode([false, Ping::UNAVAILABLE]), $process->getOutput());
    }

    public function test_nothing_but_an_address_ever_reaches_the_program(): void
    {
        $ping = $this->program($this->stats(3));
        foreach (['-f', '--help', '-I eth0', 'db-01.example.net; id', '$(id)', "203.0.113.12\n-f", '203.0.113.12:22', 'https://example.net/', '[2606:4700::1111]', 'fe80::1%eth0', ''] as $target) {
            $result = $this->probe($target, $ping, private: true);
            $this->assertFalse($result->ok, $target);
            $this->assertFileDoesNotExist($this->folder.'/called', $target);
        }
        $this->expectException(\InvalidArgumentException::class);
        $ping->run('db-01.example.net', 5);
    }

    public function test_private_addresses_need_the_approval_every_check_needs(): void
    {
        $ping = $this->program($this->stats(3));
        foreach (['nas.lan.test', '192.168.1.20', 'fd00::1'] as $target) {
            $this->assertSame('Target is on a private network, which page editors may not check', $this->probe($target, $ping)->message);
        }
        foreach (['self.example.net', '127.0.0.1', '::1', '169.254.169.254'] as $target) {
            $this->assertSame('Target is never allowed', $this->probe($target, $ping, private: true)->message);
        }
        $this->assertFileDoesNotExist($this->folder.'/called');
        $this->assertTrue($this->probe('nas.lan.test', $ping, private: true)->ok);
    }

    public function test_a_program_that_hangs_is_stopped(): void
    {
        file_put_contents($this->folder.'/ping', "#!/bin/sh\nexec sleep 20\n");
        chmod($this->folder.'/ping', 0700);
        $start = microtime(true);
        $result = (new Ping($this->folder.'/ping'))->run('203.0.113.12', 1);

        $this->assertLessThan(5, microtime(true) - $start);
        $this->assertFalse($result->ok);
        $this->assertSame('Timed out', $result->message);
    }
}
