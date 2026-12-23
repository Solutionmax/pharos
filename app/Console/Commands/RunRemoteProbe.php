<?php

namespace App\Console\Commands;

use App\Models\Check;
use App\Models\ProbeLocation;
use App\Services\CheckRequest;
use App\Services\Ping;
use App\Services\Probe;
use App\Services\SafeHttp;
use App\Services\TransferLimits;
use Illuminate\Console\Command;

class RunRemoteProbe extends Command
{
    protected $signature = 'pharos:probe-remote';

    protected $description = 'Fetch and run checks assigned to this remote location';

    public function handle(SafeHttp $safe, Probe $probe, Ping $ping): int
    {
        $hub = rtrim((string) config('monitoring.probe_hub'), '/');
        $token = (string) config('monitoring.probe_token');
        if ($hub === '' && $token === '') {
            return self::SUCCESS;
        }
        if (! str_starts_with($hub, 'https://') || strlen($token) < 32) {
            $this->error('Configure an HTTPS probe hub and credential in .env.');

            return self::FAILURE;
        }
        try {
            $deadline = microtime(true) + 50;
            // What this release and this server can do; the hub hands out no other checks.
            $features = implode(',', array_filter(ProbeLocation::FEATURES, fn (string $feature) => $feature !== 'ping' || $ping->isAvailable()));
            for ($claimed = 0; $claimed < 20 && $deadline - microtime(true) >= 44; $claimed++) {
                $url = $hub.'/api/v1/probe/jobs';
                $response = $safe->to($url)->withToken($token)->withHeaders(['Accept-Encoding' => 'identity', 'Pharos-Probe-Features' => $features])
                    ->withOptions(TransferLimits::options(262144, 6, $deadline))->get($url);
                if (! $response->successful() || strlen($response->body()) > 262144) {
                    throw new \RuntimeException;
                }
                $jobs = $response->json('jobs');
                if (! is_array($jobs) || count($jobs) > 1) {
                    throw new \RuntimeException;
                }
                if ($jobs === []) {
                    break;
                }
                $data = validator($jobs[0], ['id' => 'required|uuid', 'type' => 'required|in:http,ping,tcp,dns', 'target' => 'required|string|max:255', 'timeout_seconds' => 'required|integer|min:1|max:30', 'expected_keyword' => 'nullable|string|max:1000', 'dns_type' => 'nullable|in:A,AAAA,CNAME,MX,TXT', 'dns_expected' => 'nullable|string|max:1000', 'allow_private' => 'sometimes|boolean', 'request' => 'nullable|array'])->validate();
                try {
                    $request = CheckRequest::fromHub($data['request'] ?? []);
                } catch (\RuntimeException) {
                    // One check it cannot send says nothing about the others. No answer for it: no vote from here.
                    $this->warn("Skipped job {$data['id']}: it asks for a request this release cannot send.");

                    continue;
                }
                $check = new Check(collect($data)->except('id', 'request')->all() + $request);
                // The hub says whether the check may reach a private network. A hub
                // older than 1.2.0 does not say, and private targets were allowed then.
                $check->allow_private = (bool) ($data['allow_private'] ?? true);
                $result = $probe->run($check);
                // Not measured is not an answer: without a vote from here the hub waits or decides without it.
                if ($result->inconclusive) {
                    continue;
                }
                $url = $hub.'/api/v1/probe/results';
                $sent = $safe->to($url)->withToken($token)->withOptions(TransferLimits::options(16384, 6, $deadline))
                    ->post($url, ['job' => $data['id'], 'ok' => $result->ok, 'latency_ms' => $result->latencyMs]);
                if (! $sent->successful()) {
                    throw new \RuntimeException;
                }
            }
            $this->info('Remote probes completed.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Remote probe failed. Verify hub configuration and credential.');

            return self::FAILURE;
        }
    }
}
