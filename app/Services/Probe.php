<?php

namespace App\Services;

use App\Enums\CheckType;
use App\Models\Check;
use App\Models\ServerAgent;
use App\Models\ServerContainer;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Performs one check. Kept free of database writes so it can be tested and
 * swapped out (an external probe network would implement the same contract).
 *
 * Targets go through SafeHttp like every other URL an operator types: a check
 * may watch the LAN it belongs to when an installation administrator saved it
 * or page editors are allowed private targets (PrivateTargets), never this
 * machine or the cloud metadata address.
 *
 * An HTTP check follows up to five redirects itself, one request at a time,
 * and every Location goes through the same SafeHttp check as the target before
 * anything is sent to it. Only a 2xx at the end of the chain is up, or the codes
 * the check was given (CheckRequest): a site that answers nothing but a redirect
 * is judged by where the redirect leads, unless that redirect is what is asked for.
 */
class Probe
{
    /** Redirects an HTTP check follows; the next one makes it down. */
    public const MAX_REDIRECTS = 5;

    /** An answer bigger than this is not read: the check is down. */
    protected const MAX_BODY = 1048576;

    /** The answers whose Location the check follows. */
    protected const REDIRECT_CODES = [301, 302, 303, 307, 308];

    /**
     * A host name in a Location: ASCII labels, the last one starting with a letter
     * like every top level domain. That leaves out the number forms of an address
     * (2130706433, 0x7f000001, 127.1), so the host the address check resolves
     * is the host curl connects to, read the same way.
     */
    protected const HOST_NAME = '/^(?:[a-z0-9_-]+\.)*[a-z][a-z0-9_-]*$/';

    public function __construct(protected ?SafeHttp $safe = null)
    {
        $this->safe ??= new SafeHttp;
    }

    public function run(Check $check): ProbeResult
    {
        return match ($check->type) {
            CheckType::Http => $this->http($check),
            CheckType::Ping => $this->ping($check),
            CheckType::Tcp => $this->tcp($check),
            CheckType::Dns => $this->dns($check),
            CheckType::Heartbeat => $this->heartbeat($check),
            CheckType::Agent => $this->agent($check),
            CheckType::Container => $this->container($check),
        };
    }

    /**
     * Ask the target and follow its redirects, with the method a browser would use for
     * the next hop. The headers and the body of the check stay with the host they were
     * filled in for: past the first hop to another host they are gone for good, also
     * when the chain comes back.
     */
    protected function http(Check $check): ProbeResult
    {
        if (! $check->requestIsReadable()) {
            // Without its headers the answer would be about another request.
            return new ProbeResult(false, null, 'The saved request options cannot be read', inconclusive: true);
        }
        $start = microtime(true);
        // One budget for the whole chain: five redirects may not make a check five times as slow.
        $deadline = $start + $check->timeout_seconds;
        $private = $this->privateAllowed($check);
        $url = $check->target;
        $method = $check->httpMethod();
        $own = true;
        $seen = [$method.' '.$this->canonical($url)];
        $expiry = null;

        for ($redirects = 0; ; $redirects++) {
            try {
                $request = $private ? $this->safe->toOwn($url) : $this->safe->toPublic($url);
            } catch (\RuntimeException $e) {
                return new ProbeResult(false, null, $redirects === 0 ? $this->refusal($e) : $this->redirectRefusal($e));
            }
            $sent = $this->send($request, $method, $url, $check, $own, $start, $deadline);
            if ($sent instanceof ProbeResult) {
                return $sent;
            }
            [$response, $hopExpiry] = $sent;
            // A public site may not send the check into the LAN: only a chain that stayed on a
            // private network may redirect to one (http://nas to https://nas). Judged on the
            // address each request went to, not on a second lookup; once public, always public.
            $origin = $this->addressOf($request, $url);
            $private = $private && filter_var($origin, FILTER_VALIDATE_IP) !== false && ! $this->safe->isPublic($origin);
            // The certificate that runs out first is the one that breaks the check.
            if ($hopExpiry !== null && ($expiry === null || $hopExpiry < $expiry)) {
                $expiry = $hopExpiry;
            }

            $locations = $response->toPsrResponse()->getHeader('Location');
            if (CheckRequest::accepts($check->accepted_codes, $response->status()) || ! in_array($response->status(), self::REDIRECT_CODES, true) || $locations === []) {
                return $this->judge($check, $response, $expiry, $this->elapsed($start), $url, $redirects);
            }
            if ($redirects === self::MAX_REDIRECTS) {
                return new ProbeResult(false, $this->elapsed($start), 'Too many redirects');
            }
            $from = $url;
            $url = count($locations) === 1 ? $this->redirectTarget($url, trim($locations[0])) : null;
            if ($url === null) {
                return new ProbeResult(false, $this->elapsed($start), 'Redirect refused: target is invalid');
            }
            $method = $this->nextMethod($method, $response->status());
            $own = $own && CheckRequest::sameHost($from, $url);
            if (! $own && CheckRequest::hasBody($method) && $check->request_body !== null) {
                return new ProbeResult(false, $this->elapsed($start), 'Redirect refused: the body does not go to another host');
            }
            if (in_array($method.' '.$url, $seen, true)) {
                return new ProbeResult(false, $this->elapsed($start), 'Redirect loop');
            }
            $seen[] = $method.' '.$url;
        }
    }

    /** What a browser sends after this redirect: a 303 turns into a GET, a 301 or 302 only a POST, a 307 or 308 nothing. */
    protected function nextMethod(string $method, int $status): string
    {
        $becomesGet = ($status === 303 && $method !== 'HEAD') || ($method === 'POST' && in_array($status, [301, 302], true));

        return $becomesGet ? 'GET' : $method;
    }

    /**
     * Our own headers with those of the check over them, by name: two User-Agents would both be sent.
     *
     * @return array<string, string>
     */
    protected function headers(Check $check, bool $own): array
    {
        $ours = ['User-Agent' => 'Pharos/1.0 (status monitor)', 'Accept-Encoding' => 'identity'];
        $theirs = $own ? array_column($check->request_headers ?? [], 'value', 'name') : [];
        $names = array_map('strtolower', array_keys($theirs));

        return array_filter($ours, fn (string $name) => ! in_array(strtolower($name), $names, true), ARRAY_FILTER_USE_KEY) + $theirs;
    }

    /** The address a request connects to: the one SafeHttp pinned, or the IP literal in its URL. */
    protected function addressOf(PendingRequest $request, string $url): string
    {
        $pin = $request->getOptions()['curl'][CURLOPT_RESOLVE][0] ?? null;

        // "host:port:address", where an IPv6 address has colons of its own.
        return is_string($pin) ? (explode(':', $pin, 3)[2] ?? '') : trim((string) parse_url($url, PHP_URL_HOST), '[]');
    }

    /**
     * One request of the chain, on what is left of the check's time.
     *
     * @return array{0: Response, 1: Carbon|null}|ProbeResult the answer and its certificate expiry, or the failed result
     */
    protected function send(PendingRequest $request, string $method, string $url, Check $check, bool $own, float $start, float $deadline): array|ProbeResult
    {
        $expiry = null;
        $realTransfer = false;
        try {
            $limits = TransferLimits::options(self::MAX_BODY, $check->timeout_seconds, $deadline);
            if ($method === 'HEAD') {
                // The length in the answer is that of the page it does not send.
                unset($limits['on_headers']);
            }
            if ($own && CheckRequest::hasBody($method) && $check->request_body !== null) {
                $request = $request->withBody($check->request_body, $check->request_content_type ?? CheckRequest::CONTENT_TYPES[0]);
            }
            $response = $request
                ->withOptions($limits)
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
                ->withHeaders($this->headers($check, $own))
                ->send($method, $url);
        } catch (\Throwable $e) {
            return new ProbeResult(false, $this->elapsed($start), $this->reason($e));
        }
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' && $realTransfer && ! $expiry) {
            return new ProbeResult(false, null, 'TLS certificate details unavailable');
        }
        if (strlen($response->body()) > self::MAX_BODY) {
            return new ProbeResult(false, null, 'Response exceeds 1 MiB');
        }

        return [$response, $expiry];
    }

    /** The last answer of the chain decides: up only for an accepted code with the expected text. */
    protected function judge(Check $check, Response $response, ?Carbon $expiry, int $ms, string $url, int $redirects): ProbeResult
    {
        $code = $response->status();
        $ok = CheckRequest::accepts($check->accepted_codes, $code);
        // Where the chain ended, so the check history shows a site that moved.
        $where = $redirects === 0 ? '' : ', '.$this->redirectedTo($url, $redirects);
        if ($ok && $check->expected_keyword !== null && $check->expected_keyword !== '' && ! str_contains($response->body(), $check->expected_keyword)) {
            return new ProbeResult(false, $ms, 'Expected text is missing'.$where, $expiry, httpStatus: $code);
        }
        $message = match (true) {
            $expiry !== null && $expiry <= now()->addDays(14) => 'TLS certificate expires '.$expiry->toDateString(),
            $ok && $redirects > 0 => ucfirst($this->redirectedTo($url, $redirects)),
            default => "HTTP $code".$where,
        };

        return new ProbeResult($ok, $ms, $message, $expiry, $ok && $expiry && $expiry <= now()->addDays(3), httpStatus: $code);
    }

    /**
     * The absolute URL a Location points at, or null when the check may not go
     * there: not HTTP(S), a port out of range, a host that is neither a plain IP
     * literal nor a plain name, or credentials the target did not already carry
     * to that same host. Rebuilt without fragment, and only returned when PHP
     * reads the same host from it as the HTTP client does, so the address
     * SafeHttp vets is the address the request goes to.
     */
    protected function redirectTarget(string $from, string $location): ?string
    {
        try {
            $base = new Uri($from);
            $uri = UriResolver::resolve($base, new Uri($location))->withFragment('');
        } catch (\InvalidArgumentException) {
            return null;
        }
        $host = $uri->getHost();
        $port = $uri->getPort();
        $literal = preg_match('/^\[([0-9a-f:.]+)\]$/', $host, $v6) === 1
            ? filter_var($v6[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            : filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $url = (string) $uri;

        return in_array($uri->getScheme(), ['http', 'https'], true)
            // A relative Location keeps the user:password of a target on the same host, and never
            // sends it in plain text after https.
            && ($uri->getUserInfo() === '' || ($uri->getAuthority() === $base->getAuthority()
                && ! ($base->getScheme() === 'https' && $uri->getScheme() === 'http')))
            && ($port === null || ($port >= 1 && $port <= 65535))
            && ($literal || preg_match(self::HOST_NAME, $host) === 1)
            && parse_url($url, PHP_URL_HOST) === $host
            ? $url : null;
    }

    /** The target as redirectTarget() would write it, so a redirect back to it is seen as a loop. */
    protected function canonical(string $url): string
    {
        try {
            return (string) (new Uri($url))->withFragment('');
        } catch (\InvalidArgumentException) {
            return $url;
        }
    }

    /**
     * "redirected to https://example.org/ (2 redirects)", for a URL from
     * redirectTarget(): without a password or query string, which may carry a token.
     */
    protected function redirectedTo(string $url, int $redirects): string
    {
        $shown = Str::limit((string) (new Uri($url))->withUserInfo('')->withQuery(''), 80);

        return "redirected to {$shown} ({$redirects} ".($redirects === 1 ? 'redirect' : 'redirects').')';
    }

    /** Why SafeHttp would not let a redirect through, without naming who may check what. */
    protected function redirectRefusal(\RuntimeException $e): string
    {
        return 'Redirect refused: '.match (true) {
            str_contains($e->getMessage(), 'never allowed') => 'target is never allowed',
            str_contains($e->getMessage(), 'private or local network') => 'target is on a private network',
            default => 'target cannot be resolved',
        };
    }

    protected function elapsed(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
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

    /** Resolved and approved here, so ping goes to the address that was approved and not to a second answer. */
    protected function ping(Check $check): ProbeResult
    {
        $host = PrivateTargets::host('ping', $check->target);
        if ($host === null) {
            return new ProbeResult(false, null, 'Target must be a host name or an IP address');
        }
        try {
            $address = $this->privateAllowed($check) ? $this->safe->resolveOwn($host) : $this->safe->resolvePublic($host);
        } catch (\RuntimeException $e) {
            return new ProbeResult(false, null, $this->refusal($e));
        }

        return app(Ping::class)->run($address, $check->timeout_seconds);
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
            // TransferLimits says this when a redirect chain used up the check's time.
            str_contains($message, 'timed out') || str_contains($message, 'budget expired') => 'Timed out',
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

        $grace = $check->interval_seconds * 2;
        if (! $check->last_run_at->addSeconds($grace)->isPast()) {
            return new ProbeResult(true, null, 'Heartbeat received');
        }

        return $this->silent('No heartbeat since '.$check->last_run_at->diffForHumans(), $grace);
    }

    /** Down because nothing was heard, unless Pharos itself was away: then nobody could have been heard. */
    protected function silent(string $message, int $seconds): ProbeResult
    {
        return new ProbeResult(false, null, $message, inconclusive: app(OwnDowntime::class)->excuses($seconds));
    }

    /**
     * A server reports by itself; silence for longer than "No report for" means it, or
     * its agent, has stopped. The limits are judged by the runner, which keeps the incidents.
     */
    protected function agent(Check $check): ProbeResult
    {
        $agent = ServerAgent::where('component_id', $check->component_id)->first();

        return match (true) {
            $agent === null => new ProbeResult(false, null, 'No report from the agent'),
            $agent->isSilent() => $this->silent('No report from the agent', $agent->silentSeconds()),
            default => new ProbeResult(true, null, 'Report received'),
        };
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
            $agent->isSilent() => $this->silent('No report from the server', $agent->silentSeconds()),
            // A busy Docker leaves the list out of a report; the last known state counts until it is silent as long as a server may be.
            ! $agent->dockerAnswered() && $container->seen_at->addSeconds($agent->silentSeconds())->lt(now()) => $this->silent('Docker did not answer', $agent->silentSeconds()),
            in_array($container->state, ServerContainer::STOPPED, true) => new ProbeResult(false, null, 'Container stopped'),
            $container->state === 'restarting' => new ProbeResult(true, null, 'Container is restarting', degraded: true),
            $container->state === 'paused' => new ProbeResult(true, null, 'Container is paused', degraded: true),
            $container->health === 'unhealthy' => new ProbeResult(true, null, 'Container is unhealthy', degraded: true),
            $container->restartsWithin(3600) > (int) $agent->restart_limit => new ProbeResult(true, null, 'Container restarts too often', degraded: true),
            default => new ProbeResult(true, null, 'Container is running'),
        };
    }
}
