<?php

namespace App\Services;

use App\Enums\CheckType;
use App\Models\Check;
use App\Models\Component;
use App\Models\ServerAgent;
use App\Models\ServerContainer;
use App\Models\ServerSample;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * One report of a server agent: stored as one sample, the containers brought up to date,
 * and then judged by the check runner, the same path every check takes. A report never
 * makes a container a component; only a person ticking it does.
 */
class ServerReport
{
    /** 2^50 KiB, one exbibyte: far beyond any disk or memory, well inside a JSON number. */
    public const MAX_KIB = 1125899906842624;

    /** The keys a report may have; anything else is refused. */
    public const KEYS = ['v', 'host', 'os', 'cores', 'uptime', 'cpu', 'mem', 'disks', 'temp', 'containers'];

    public const STATES = ['created', 'running', 'paused', 'restarting', 'removing', 'exited', 'dead'];

    public const HEALTH = ['none', 'starting', 'healthy', 'unhealthy'];

    /** Restarts are remembered for a day, and no more than this many. */
    private const MARKS = 100;

    public function __construct(protected CheckRunner $runner, protected ServerLimits $limits) {}

    /** Every field bounded. $cores bounds the CPU of a container: 100% is one core, as docker stats has it. */
    public static function rules(int $cores): array
    {
        $kib = fn (string $min) => ['required', 'integer', 'min:'.$min, 'max:'.self::MAX_KIB];

        return [
            'v' => ['required', 'integer', Rule::in([1])],
            'host' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9][A-Za-z0-9.-]*$/'],
            'os' => ['nullable', 'string', 'max:120', 'regex:/^[\x20-\x7e]*$/'],
            'cores' => ['required', 'integer', 'min:1', 'max:4096'],
            'uptime' => ['nullable', 'integer', 'min:0', 'max:3153600000'],
            'cpu' => ['required', 'numeric', 'min:0', 'max:100'],
            'mem' => ['required', 'array:total,used'],
            'mem.total' => $kib('1'),
            'mem.used' => [...$kib('0'), 'lte:mem.total'],
            'disks' => ['present', 'array', 'max:32'],
            'disks.*' => ['array:mount,total,used'],
            'disks.*.mount' => ['required', 'string', 'max:255', 'regex:/^\/[^\x00-\x1f\x7f]*$/', 'distinct'],
            'disks.*.total' => $kib('1'),
            'disks.*.used' => [...$kib('0'), 'lte:disks.*.total'],
            'temp' => ['nullable', 'numeric', 'min:-50', 'max:150'],
            'containers' => ['sometimes', 'array', 'max:200'],
            'containers.*' => ['array:name,image,state,health,restarts,started,cpu,mem,mem_limit'],
            'containers.*.name' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/', 'distinct'],
            'containers.*.image' => ['required', 'string', 'max:255', 'regex:/^[\x21-\x7e]+$/'],
            'containers.*.state' => ['required', Rule::in(self::STATES)],
            'containers.*.health' => ['required', Rule::in(self::HEALTH)],
            'containers.*.restarts' => ['required', 'integer', 'min:0', 'max:10000000'],
            'containers.*.started' => ['nullable', 'integer', 'min:0', 'max:4102444800'],
            'containers.*.cpu' => ['nullable', 'numeric', 'min:0', 'max:'.(100 * max(1, min(4096, $cores)))],
            'containers.*.mem' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_KIB],
            'containers.*.mem_limit' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_KIB],
        ];
    }

    /** Stores a validated report and lets the runner judge the server and its ticked containers. */
    public function store(ServerAgent $agent, Component $server, array $report): void
    {
        $now = now();
        $disk = $agent->watchedDisk($report['disks']);
        $values = [
            'cpu' => round((float) $report['cpu'], 1),
            'ram' => round($report['mem']['used'] / $report['mem']['total'] * 100, 1),
            'disk' => $disk === null ? null : round($disk['used'] / $disk['total'] * 100, 1),
            'temp' => isset($report['temp']) ? round((float) $report['temp'], 1) : null,
        ];

        DB::transaction(function () use ($agent, $server, $report, $values, $now) {
            $agent->forceFill([
                'reported_at' => $now,
                'last' => $values + [
                    'host' => $report['host'],
                    'os' => $report['os'] ?? null,
                    'cores' => (int) $report['cores'],
                    'uptime' => $report['uptime'] ?? null,
                    'mem_total' => (int) $report['mem']['total'],
                    'mem_used' => (int) $report['mem']['used'],
                    'disks' => array_map(fn (array $d) => ['mount' => $d['mount'], 'total' => (int) $d['total'], 'used' => (int) $d['used']], $report['disks']),
                    'docker' => array_key_exists('containers', $report),
                ],
                'above_since' => $this->limits->track($agent, $values, $now),
            ])->save();

            ServerSample::create([
                'component_id' => $server->id,
                'reported_at' => $now,
            ] + array_map(fn (?float $value) => $value === null ? null : (int) round($value * 10), $values));

            if (array_key_exists('containers', $report)) {
                $this->containers($agent, $report['containers'], $now);
            }

            // Like a heartbeat, the arrival is the fact the runner judges by.
            $this->checks($agent, $server)->each(fn (Check $check) => $check->forceFill(['last_run_at' => $now])->save());
        });

        if (! $server->enabled) {
            return;
        }
        foreach ($this->checks($agent, $server) as $check) {
            if ($check->component?->enabled) {
                $this->runner->runOne($check, $now);
            }
        }
    }

    /**
     * The server's own check first, then the checks of its ticked containers.
     *
     * @return Collection<int, Check>
     */
    private function checks(ServerAgent $agent, Component $server): Collection
    {
        $containers = $agent->containers()->whereNotNull('component_id')->pluck('component_id');

        return Check::with('component')->whereIn('component_id', $containers->push($server->id))
            ->whereIn('type', [CheckType::Agent->value, CheckType::Container->value])
            ->where('enabled', true)->get()
            ->sortBy(fn (Check $check) => $check->component_id === $server->id ? 0 : 1)->values();
    }

    /** @param  list<array<string, mixed>>  $reported */
    private function containers(ServerAgent $agent, array $reported, \DateTimeInterface $now): void
    {
        $known = $agent->containers()->get()->keyBy('name');
        $day = $now->getTimestamp() - 86400;

        foreach ($reported as $item) {
            $row = $known->get($item['name']) ?? new ServerContainer(['server_agent_id' => $agent->id, 'name' => $item['name']]);
            $marks = array_values(array_filter($row->restart_marks ?? [], fn (int $at) => $at > $day));
            $more = $row->exists ? max(0, (int) $item['restarts'] - (int) $row->restarts) : 0;
            $marks = array_slice([...$marks, ...array_fill(0, min($more, self::MARKS), $now->getTimestamp())], -self::MARKS);

            $row->fill([
                'image' => $item['image'],
                'state_since' => $row->exists && $row->state === $item['state'] ? $row->state_since : $now,
                'state' => $item['state'],
                'health' => $item['health'],
                'restarts' => (int) $item['restarts'],
                'restart_marks' => $marks,
                'started_at' => isset($item['started']) && $item['started'] > 0 ? Carbon::createFromTimestampUTC((int) $item['started']) : null,
                'cpu' => isset($item['cpu']) ? (int) round($item['cpu'] * 10) : null,
                'mem_kib' => $item['mem'] ?? null,
                'mem_limit_kib' => $item['mem_limit'] ?? null,
                'seen_at' => $now,
            ])->save();
        }

        // Gone from the server: forgotten, unless someone made it a component. That one
        // stays, and its check finds it missing.
        $names = array_column($reported, 'name');
        $agent->containers()->whereNull('component_id')->whereNotIn('name', $names)->delete();
    }
}
