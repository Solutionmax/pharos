<?php

namespace Tests\Feature;

use App\Services\AgentScript;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** The agent people pipe into sh: served as it is in the repository, and plain POSIX sh. */
class ServerAgentScriptTest extends TestCase
{
    use RefreshDatabase;

    private function file(): string
    {
        return (string) file_get_contents(base_path(AgentScript::PATH));
    }

    public function test_the_served_agent_is_the_file_in_the_repository_with_only_the_address_filled_in(): void
    {
        config(['app.url' => 'https://status.example.net']);

        $response = $this->get('/agent')->assertOk();

        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertEmpty($response->headers->getCookies());
        $served = explode("\n", (string) $response->getContent());
        $file = explode("\n", $this->file());
        $this->assertCount(count($file), $served);
        $differs = array_keys(array_diff_assoc($served, $file));
        $this->assertCount(1, $differs, 'Only the address line may differ.');
        $this->assertSame("PHAROS_URL='https://status.example.net'", $served[$differs[0]]);
        $this->assertSame("PHAROS_URL=''", $file[$differs[0]]);
    }

    public function test_an_address_with_a_quote_is_never_written_into_the_script(): void
    {
        config(['app.url' => "https://status.example.net/a'b"]);

        $this->get('/agent')->assertStatus(503);
    }

    public function test_the_agent_is_valid_posix_sh(): void
    {
        $syntax = new Process(['sh', '-n', base_path(AgentScript::PATH)]);
        $syntax->run();
        $this->assertTrue($syntax->isSuccessful(), $syntax->getErrorOutput());

        $shellcheck = trim((string) shell_exec('command -v shellcheck'));
        if ($shellcheck === '') {
            $this->markTestSkipped('shellcheck is not installed here.');
        }
        $lint = new Process([$shellcheck, '-s', 'sh', base_path(AgentScript::PATH)]);
        $lint->run();
        $this->assertTrue($lint->isSuccessful(), $lint->getOutput());
    }

    /**
     * Debian and Ubuntu ship mawk 1.3.4 20200120, which printed a sum above 2^31 as
     * 4.16545e+09 and clamped %d at 2147483647: after a few weeks of uptime every CPU
     * reading was 0.0 or 100.0, and a disk above 2 TiB read as full. Busybox awk turns
     * %d above 2^31 negative. So the report is built here from a made up /proc, df and
     * docker that only know numbers above 2^32, under every awk this machine has.
     */
    public function test_numbers_above_two_to_the_32_reach_the_report_exactly_under_every_awk_here(): void
    {
        foreach ($this->awks() as $label => $wrapper) {
            $report = $this->reportFromAMadeUpServer($wrapper);
            $context = "{$label}: ".json_encode($report);

            $this->assertSame(75.0, $report['cpu'] ?? null, $context);
            $this->assertSame(3000000000, $report['uptime'] ?? null, $context);
            $this->assertSame(['total' => 6442450944, 'used' => 5368709120], $report['mem'] ?? null, $context);
            $this->assertSame([['mount' => '/data', 'total' => 9663676416, 'used' => 5368709120]], $report['disks'] ?? null, $context);
            $container = $report['containers'][0] ?? [];
            $this->assertSame(3221225472, $container['mem'] ?? null, $context);
            $this->assertSame(5368709120, $container['mem_limit'] ?? null, $context);
            $this->assertSame(2208988800, $container['started'] ?? null, $context, 'Started on 1 January 2040.');
        }
    }

    /**
     * The awk implementations on this machine, each as a wrapper script; null is
     * the plain `awk` on the PATH.
     *
     * @return array<string, string|null>
     */
    private function awks(): array
    {
        $awks = ['awk' => null];
        foreach (['mawk' => 'mawk', 'gawk' => 'gawk', 'original-awk' => 'original-awk', 'busybox awk' => 'busybox awk'] as $label => $command) {
            $binary = strtok($command, ' ');
            if (trim((string) shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null')) === '') {
                continue;
            }
            if (shell_exec($command." 'BEGIN{print \"ok\"}' 2>/dev/null") !== "ok\n") {
                continue;
            }
            $awks[$label] = "#!/bin/sh\nexec {$command} \"\$@\"\n";
        }

        return $awks;
    }

    /**
     * Runs the agent's build_report() against a made up server: /proc, /sys, df and
     * docker are replaced, everything else is the script as it is served.
     *
     * @return array<string, mixed>
     */
    private function reportFromAMadeUpServer(?string $awk): array
    {
        $root = sys_get_temp_dir().'/pharos-agent-'.bin2hex(random_bytes(6));
        try {
            foreach (['proc/sys/kernel', 'sys/class', 'bin', 'tmp'] as $dir) {
                mkdir("{$root}/{$dir}", 0700, true);
            }
            $files = [
                // Two readings a second apart: 1000 jiffies more, 250 of them idle.
                'proc/stat' => "cpu  2000000000 1000 1500000000 4000000000 200000000 0 1000000 0 0 0\ncpu0 1 1 1 1 1 0 0 0 0 0\n",
                'proc/stat.next' => "cpu  2000000750 1000 1500000000 4000000250 200000000 0 1000000 0 0 0\ncpu0 1 1 1 1 1 0 0 0 0 0\n",
                'proc/meminfo' => "MemTotal:       6442450944 kB\nMemFree:        1000000000 kB\nMemAvailable:   1073741824 kB\nBuffers:        1000 kB\nCached:         1000 kB\n",
                'proc/mounts' => "proc /proc proc rw 0 0\n/dev/sdb1 /data ext4 rw,relatime 0 0\n",
                'proc/uptime' => "3000000000.42 1000.00\n",
                'proc/cpuinfo' => "processor\t: 0\n",
                'proc/sys/kernel/hostname' => "fake-host\n",
                'bin/sleep' => "#!/bin/sh\nmv '{$root}/proc/stat.next' '{$root}/proc/stat'\n",
                'bin/df' => "#!/bin/sh\nprintf 'Filesystem 1024-blocks Used Available Capacity Mounted on\\n/dev/sdb1 9663676416 5368709120 4294967296 56%% /data\\n'\n",
                'bin/docker' => "#!/bin/sh\ncase \$1 in\n"
                    ."  ps) echo c0ffee ;;\n"
                    ."  inspect) printf 'c0ffee\\t/web\\tnginx:1\\trunning\\t3\\t2040-01-01T00:00:00.000000000Z\\t5497558138880\\t{\"Status\":\"running\"}\\n' ;;\n"
                    ."  stats) printf 'c0ffee\\t12.5%%\\t3TiB / 5TiB\\n' ;;\n"
                    ."esac\n",
            ];
            if ($awk !== null) {
                $files['bin/awk'] = $awk;
            }
            foreach ($files as $path => $content) {
                file_put_contents("{$root}/{$path}", $content);
                if (str_starts_with($path, 'bin/')) {
                    chmod("{$root}/{$path}", 0700);
                }
            }

            // Everything before install and uninstall: the readers and build_report(), nothing that runs.
            $script = $this->file();
            $readers = substr($script, 0, (int) strpos($script, '# ---- install and uninstall'));
            $this->assertStringContainsString('build_report()', $readers);
            file_put_contents("{$root}/readers.sh", strtr($readers, ['/proc/' => "{$root}/proc/", '/sys/' => "{$root}/sys/"]));
            file_put_contents("{$root}/run.sh", ". '{$root}/readers.sh'\nwork=\$(mktemp -d)\nbuild_report\n");

            $run = new Process(['sh', "{$root}/run.sh"], null, [
                'PATH' => "{$root}/bin:".getenv('PATH'),
                'TMPDIR' => "{$root}/tmp",
                'DOCKER_HOST' => 'unix:///nonexistent.sock',
            ]);
            $run->run();
            $this->assertTrue($run->isSuccessful(), $run->getErrorOutput());
            $report = json_decode(trim($run->getOutput()), true);
            $this->assertIsArray($report, $run->getOutput());

            return $report;
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_the_first_report_of_an_install_is_sent_before_the_timer_starts(): void
    {
        $script = $this->file();

        // Together they met in Pharos, which stores one report of a server at a time: the other run failed.
        $first = strpos($script, 'report once || true');
        $this->assertNotFalse($first);
        $this->assertLessThan(strpos($script, 'systemctl enable --now pharos-agent.timer'), $first);
    }

    public function test_the_agent_only_reads_from_docker(): void
    {
        $script = $this->file();

        $this->assertDoesNotMatchRegularExpression('/docker\s+(?:container\s+)?(?:start|stop|restart|rm|kill|exec|run|pull|update|pause|unpause|create|rename|system|volume|network|image|compose)\b/', $script);
        $this->assertDoesNotMatchRegularExpression('/\b(?:nc|ncat|socat)\s+-l/', $script, 'The agent opens no port.');
        $this->assertStringContainsString('uninstall', $script);
        $this->assertStringContainsString('once', $script);
    }
}
