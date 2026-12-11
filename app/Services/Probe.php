<?php

namespace App\Services;

use App\Enums\CheckType;
use App\Models\Check;
use App\Models\ServerAgent;
use App\Models\ServerContainer;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Carbon;

/**
 * Performs one check. Kept free of database writes so it can be tested and
 * swapped out (an external probe network would implement the same contract).
 *
 * Targets go through SafeHttp like every other URL an operator types: a check
 * may watch the LAN it belongs to when an installation administrator saved it
 * or page editors are allowed private targets (PrivateTargets), never this
 * machine or the cloud metadata address, and it follows no redirect — the
 * response code is the result.
 */
class Probe
{
    public function __construct(protected ?SafeHttp $safe = null)
    {
        $this->safe ??= new SafeHttp;
    }

    public function run(Check $check): ProbeResult
    {
        return match ($check->type) {
            CheckType::Http => $this->http($check),
            CheckType::Tcp => $this->tcp($check),
            CheckType::Dns => $this->dns($check),
            CheckType::Heartbeat => $this->heartbeat($check),
            CheckType::Agent => $this->agent($check),
            CheckType::Container => $this->container($check),
        };
    }

    protected function http(Check $check): ProbeResult
    {
        try {
            $request = $this->privateAllowed($check) ? $this->safe->toOwn($check->target) : $this->safe->toPublic($check->target);
        } catch (\RuntimeException $e) {
            return new ProbeResult(false, null, $this->refusal($e));
        }

        $start = microtime(true);

        try {
            $expiry = null;
            $realTransfer = false;
            $response = $request->timeout($check->timeout_seconds)
                ->withOptions(TransferLimits::options(1048576, $check->timeout_seconds))
                ->withOptions([
                    'curl' => [CURLOPT_CERTINFO => true],
                    'decode_content' => false,
                    'on_stats' => function (TransferStats $stats) use (&$expiry, &$realTransfer) {
                        $realTransfer = $stats->getHandlerStats() !== [];
                        $cert = $stats->getHandlerStats()['certinfo'][0]['Cert'] ?? null;
                        if ($cert && ($parsed = openssl_x509_parse($cert)) && isset($parsed['validTo_time_t'])) {
                            $expiry = Carbon::createFromTimestampUTC($parsed['validTo_time_t']);
                        }
                    },
                ])
                ->withHeaders(['User-Agent' => 'Pharos/1.0 (status monitor)', 'Accept-Encoding' => 'identity'])
                ->get($check->target);
            $code = $response->status();
            if (strtolower((string) parse_url($check->target, PHP_URL_SCHEME)) === 'https' && $realTransfer && ! $expiry) {
                return new ProbeResult(false, null, 'TLS certificate details unavailable');
            }
            if (strlen($response->body()) > 1048576) {
                return new ProbeResult(false, null, 'Response exceeds 1 MiB');
            }
        } catch (\Throwable $e) {
            return new ProbeResult(false, (int) round((microtime(true) - $start) * 1000), $this->reason($e));
        }

        $ms = (int) round((microtime(true) - $start) * 1000);

        $ok = $code >= 200 && $code < 400;
        if ($ok && $check->expected_keyword !== null && $check->expected_keyword !== '' && ! str_contains($response->body(), $check->expected_keyword)) {
            return new ProbeResult(false, $ms, 'Expected text is missing', $expiry);
        }
        $soon = $expiry && $expiry <= now()->addDays(14);

        return new ProbeResult($ok, $ms, $soon ? 'TLS certificate expires '.$expiry->toDateString() : "HTTP $code", $expiry, $ok && $expiry && $expiry <= now()->addDays(3));
    }

    protected function dns(Check $check): ProbeResult
    {
        $start = microtime(true);
        try {
            $dns = app(DnsResolver::class);
            $records = $dns->records($check->target, $check->dns_type ?? 'A');
            $ok = $dns->matches($check->dns_type ?? 'A', $check->dns_expected ?? '', $records);

            return new ProbeResult($ok, (int) round((microtime(true) - $start) * 1000), $ok ? 'DNS record matches' : 'Expected DNS record is missing');
        } catch (\Throwable $e) {
            return new ProbeResult(false, null, 'DNS lookup failed');
        }
    }

    protected function tcp(Check $check): ProbeResult
    {
        // host:port, with brackets around an IPv6 literal as in a URL.
        if (! preg_match('/^(\[[^\]]+\]|[^:]+):(\d{1,5})$/', $check->target, $m)) {
            return new ProbeResult(false, null, 'Target must be host:port');
        }
        $host = trim($m[1], '[]');
        $port = (int) $m[2];
        // Saved before the form checked the range: fsockopen would answer with a
        // PHP parse error that names the resolved address.
        if ($port < 1 || $port > 65535) {
            return new ProbeResult(false, null, 'Target must be host:port with a port from 1 to 65535');
        }

        try {
            $connectTo = $this->privateAllowed($check) ? $this->safe->resolveOwn($host) : $this->safe->resolvePublic($host);
        } catch (\RuntimeException $e) {
            return new ProbeResult(false, null, $this->refusal($e));
        }
        $connectTo = str_contains($connectTo, ':') ? "[{$connectTo}]" : $connectTo;

        $start = microtime(true);
        $sock = @fsockopen($connectTo, $port, $errno, $errstr, $check->timeout_seconds);
        $ms = (int) round((microtime(true) - $start) * 1000);

        if ($sock === false) {
            return new ProbeResult(false, $ms, $errstr ?: 'Connection refused');
        }
        fclose($sock);

        return new ProbeResult(true, $ms, 'Connected');
    }

    /** Checked on every run: a name can move to a private address after it was saved. */
    protected function privateAllowed(Check $check): bool
    {
        return PrivateTargets::allowed((bool) $check->allow_private);
    }

    /** Why SafeHttp would not let the check through, in the words the admin shows. */
    protected function refusal(\RuntimeException $e): string
    {
        return match (true) {
            str_contains($e->getMessage(), 'never allowed') => 'Target is never allowed',
            str_contains($e->getMessage(), 'private or local network') => 'Target is on a private network, which page editors may not check',
            default => 'Target cannot be resolved or is invalid',
        };
    }

    /** One line a person understands, without the curl error number. */
    protected function reason(\Throwable $e): string
    {
        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'timed out') => 'Timed out',
            str_contains($message, 'Could not resolve') => 'Name does not resolve',
            str_contains($message, 'certificate') => 'TLS certificate problem',
            $message === '' => 'No response',
            default => 'No response',
        };
    }

    /**
     * Inverted check: something out there is expected to call in. Stale means down.
     * ponytail: grace is one full interval; make it configurable if flapping shows up.
     */
    protected function heartbeat(Check $check): ProbeResult
    {
        if ($check->last_run_at === null) {
            return new ProbeResult(false, null, 'Never reported in');
        }

        $late = $check->last_run_at->addSeconds($check->interval_seconds * 2)->isPast();

        return $late
            ? new ProbeResult(false, null, 'No heartbeat since '.$check->last_run_at->diffForHumans())
            : new ProbeResult(true, null, 'Heartbeat received');
    }

    /**
     * A server reports by itself; silence for longer than "No report for" means it, or
     * its agent, has stopped. The limits are judged by the runner, which keeps the incidents.
     */
    protected function agent(Check $check): ProbeResult
    {
        $agent = ServerAgent::where('component_id', $check->component_id)->first();

        return $agent === null || $agent->isSilent()
            ? new ProbeResult(false, null, 'No report from the agent')
            : new ProbeResult(true, null, 'Report received');
    }

    /**
     * What the agent last said about a container that was ticked. Running is healthy;
     * restarting, unhealthy, paused or restarting more often than the server allows is
     * degraded; stopped, gone, on a silent server or with Docker silent as long is down.
     */
    protected function container(Check $check): ProbeResult
    {
        $container = ServerContainer::with('agent')->where('component_id', $check->component_id)->first();
        $agent = $container?->agent;

        return match (true) {
            $container === null || $agent === null || $container->isGone() => new ProbeResult(false, null, 'Container is gone'),
            $agent->isSilent() => new ProbeResult(false, null, 'No report from the server'),
            // A busy Docker leaves the list out of a report; the last known state counts until it is silent as long as a server may be.
            ! $agent->dockerAnswered() && $container->seen_at->addMinutes(max(1, (int) $agent->silent_minutes))->lt(now()) => new ProbeResult(false, null, 'Docker did not answer'),
            in_array($container->state, ServerContainer::STOPPED, true) => new ProbeResult(false, null, 'Container stopped'),
            $container->state === 'restarting' => new ProbeResult(true, null, 'Container is restarting', degraded: true),
            $container->state === 'paused' => new ProbeResult(true, null, 'Container is paused', degraded: true),
            $container->health === 'unhealthy' => new ProbeResult(true, null, 'Container is unhealthy', degraded: true),
            $container->restartsWithin(3600) > (int) $agent->restart_limit => new ProbeResult(true, null, 'Container restarts too often', degraded: true),
            default => new ProbeResult(true, null, 'Container is running'),
        };
    }
}
