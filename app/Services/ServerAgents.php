<?php

namespace App\Services;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Models\Check;
use App\Models\Component;
use App\Models\ServerAgent;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * A server as a component: its agent row, its key and the check the runner judges it by.
 * The key is shown again on the edit screen (the install line), so it is kept encrypted
 * with APP_KEY like the webhook signing secret, and found by its sha256 like an API token.
 */
class ServerAgents
{
    /** Form fields of the agent settings, with the bounds the form and the database share. */
    public static function rules(): array
    {
        $percent = ['nullable', 'integer', 'min:1', 'max:100'];
        $degrees = ['nullable', 'integer', 'min:1', 'max:150'];

        return [
            'cpu_degraded' => $percent, 'cpu_outage' => $percent,
            'ram_degraded' => $percent, 'ram_outage' => $percent,
            'disk_degraded' => $percent, 'disk_outage' => $percent,
            'temp_degraded' => $degrees, 'temp_outage' => $degrees,
            'too_high_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'too_high_incident' => ['sometimes', 'boolean'],
            'silent_minutes' => ['sometimes', 'integer', 'min:2', 'max:1440'],
            'show_numbers' => ['sometimes', 'boolean'],
            'disk_mount' => ['nullable', 'string', 'max:255', 'regex:/^\/[^\x00-\x1f]*$/'],
        ];
    }

    /** Creates or updates the agent of a server component from the validated form. */
    public function sync(Component $component, array $data): ServerAgent
    {
        $settings = array_intersect_key($data, self::rules());
        // A checkbox that is not ticked is not sent at all.
        $settings['show_numbers'] = (bool) ($data['show_numbers'] ?? false);

        $agent = $component->serverAgent ?? $this->issue($component);
        $agent->update($settings);
        $this->syncCheck($component, $agent);
        // Its containers fall silent with it: the same "No report for".
        Check::whereIn('component_id', $agent->containers()->whereNotNull('component_id')->pluck('component_id'))
            ->update(['interval_seconds' => max(2, (int) $agent->silent_minutes) * 60]);

        return $agent;
    }

    /** A new key; the old one stops working on the next report. */
    public function renew(ServerAgent $agent): void
    {
        [$hash, $encrypted] = self::newKey();
        $agent->forceFill(['key_hash' => $hash, 'key_encrypted' => $encrypted])->save();
        Audit::record('server_agent.key_renewed', $agent->component);
    }

    /**
     * The server leaves: its containers' components go the normal way (their own incidents
     * closed), then the agent row with its key, samples and container list.
     */
    public function forget(Component $component): void
    {
        $agent = $component->serverAgent;
        if ($agent === null) {
            return;
        }
        foreach ($agent->containers()->whereNotNull('component_id')->with('component')->get() as $container) {
            if ($container->component !== null) {
                AutoIncidents::close($container->component);
                $container->component->delete();
            }
        }
        $agent->delete();
        $component->unsetRelation('serverAgent');
    }

    /** The runner's view of a server: a pushed check whose interval is the silence it allows. */
    public function syncCheck(Component $component, ServerAgent $agent): void
    {
        Check::updateOrCreate(['component_id' => $component->id], [
            'type' => CheckType::Agent,
            'target' => 'agent',
            'interval_seconds' => max(2, (int) $agent->silent_minutes) * 60,
            // "No report for" already is the grace: the first late evaluation is the verdict.
            'retries' => 1,
            'slow_ms' => null,
            'enabled' => true,
        ]);
    }

    /** A container that was ticked: a check that reads what the agent last said about it. */
    public static function containerCheck(Component $component, ServerAgent $agent, string $name): Check
    {
        return Check::updateOrCreate(['component_id' => $component->id], [
            'type' => CheckType::Container,
            'target' => $name,
            'interval_seconds' => max(2, (int) $agent->silent_minutes) * 60,
            'retries' => 2,
            'slow_ms' => null,
            'enabled' => true,
            // Counts as reported now, so the silence rule starts from the tick.
            'last_run_at' => now(),
        ]);
    }

    /** What a stopped container shows: the server's choice, Major outage unless set. */
    public static function stoppedStatus(?ServerAgent $agent): ComponentStatus
    {
        return $agent?->stopped_status === ComponentStatus::PartialOutage ? ComponentStatus::PartialOutage : ComponentStatus::MajorOutage;
    }

    private function issue(Component $component): ServerAgent
    {
        [$hash, $encrypted] = self::newKey();

        return ServerAgent::create(['component_id' => $component->id, 'key_hash' => $hash, 'key_encrypted' => $encrypted]);
    }

    /** @return array{0: string, 1: string} hash and encrypted key */
    private static function newKey(): array
    {
        $key = 'pa_'.Str::random(32);

        return [ServerAgent::hashKey($key), Crypt::encryptString($key)];
    }
}
