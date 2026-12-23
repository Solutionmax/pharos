<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Sends pings with the ping program of the system, because PHP cannot do it without root.
 *
 * The program only ever gets an IP address, the one SafeHttp approved: no name that could
 * point elsewhere by the time ping looks it up, and nothing that could be read as an option.
 * When this server cannot ping at all, that is about this server: the result says that
 * nothing was measured, never that the target is down.
 */
class Ping
{
    public const COUNT = 3;

    public const UNAVAILABLE = 'Ping is not available on this server';

    private const SELF = '127.0.0.1';

    /** Seconds between two pings. Under 0.2 the program refuses it to anyone but root. */
    private const INTERVAL = 0.3;

    /** Set while the last ping check could not run, for the form: on Docker the scheduler is another container. */
    private const FAILED_KEY = 'pharos:ping-unavailable';

    public function __construct(private string $program = 'ping') {}

    public function run(string $ip, int $timeout, int $count = self::COUNT): ProbeResult
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException('Ping takes an IP address only.');
        }
        try {
            // Starting it can already fail: a lot of shared hosting has proc_open switched off.
            // -n: no reverse lookup for each answer. -W: how long to wait after the last ping.
            $process = new Process([$this->program, '-n', '-c', (string) $count, '-i', (string) self::INTERVAL, '-W', (string) max(1, $timeout - 1), $ip], null, ['LC_ALL' => 'C'], null, $timeout + 1);
            $process->run();
        } catch (ProcessTimedOutException) {
            return new ProbeResult(false, null, 'Timed out');
        } catch (ExceptionInterface) {
            return $this->unavailable();
        }

        $says = $process->getOutput();
        $received = preg_match('/\b(\d+) (?:packets )?received\b/', $says, $match) === 1 ? (int) $match[1] : null;
        if ($received > 0) {
            preg_match('~= [\d.]+/([\d.]+)/~', $says, $time);

            return new ProbeResult(true, isset($time[1]) ? (int) max(1, round((float) $time[1])) : null, "{$received} of {$count} answers");
        }
        $error = $process->getErrorOutput();
        if (str_contains($error, 'not permitted')) {
            return $this->unavailable();
        }
        // No route to the target is an outage for this check, like for a TCP check. Any other wording is
        // about the target as well when this server can ping itself; the ping to itself does not ask again.
        $aboutTarget = $received === 0 || str_contains($error, 'unreachable') || ($ip !== self::SELF && $this->isAvailable());

        return $aboutTarget ? new ProbeResult(false, null, 'No response') : $this->unavailable();
    }

    /** Can this process send a ping? Asks this machine itself, so it costs a few milliseconds. */
    public function isAvailable(): bool
    {
        return ! $this->run(self::SELF, 1, 1)->inconclusive;
    }

    /** For the form: can the website ping, and could the scheduler the last time it tried? */
    public function worksForChecks(): bool
    {
        return $this->isAvailable() && ! Cache::has(self::FAILED_KEY);
    }

    /** Remembers whether the last ping check could run, for as long as a next one is to be expected. */
    public function remember(ProbeResult $result, int $interval): void
    {
        $result->inconclusive ? Cache::put(self::FAILED_KEY, true, 2 * $interval + 120) : Cache::forget(self::FAILED_KEY);
    }

    private function unavailable(): ProbeResult
    {
        return new ProbeResult(false, null, self::UNAVAILABLE, inconclusive: true);
    }
}
