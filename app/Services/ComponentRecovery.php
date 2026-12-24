<?php

namespace App\Services;

use App\Enums\ComponentStatus;
use App\Models\Component;
use App\Models\Incident;
use App\Models\Maintenance;
use Closure;

/**
 * What the components of a resolved incident go back to. Operational only when
 * nothing else is still wrong with them: another incident that is still open keeps
 * a component at the worst status any of them gave it, and a running maintenance
 * window keeps it under maintenance. Setting everything to Operational made the
 * page say all was well while it still listed an ongoing outage of that service.
 */
class ComponentRecovery
{
    /**
     * Puts back the components of $resolved, except those in $leave (the caller set
     * those itself).
     *
     * @param  list<int>  $leave
     * @param  (Closure(Component): array<string, mixed>)|null  $with  saved along with each status
     * @return list<Component> the components that did not go back to Operational
     */
    public static function restore(Incident $resolved, array $leave = [], ?Closure $with = null): array
    {
        $held = [];
        foreach ($resolved->components()->get() as $component) {
            if (in_array($component->id, $leave, true)) {
                continue;
            }
            $status = self::statusAfter($component, $resolved);
            $component->update(['status' => $status, ...($with ? $with($component) : [])]);
            if ($status !== ComponentStatus::Operational) {
                $held[] = $component;
            }
        }

        return $held;
    }

    /** The status a component shows once $resolved no longer counts. */
    public static function statusAfter(Component $component, Incident $resolved): ComponentStatus
    {
        $open = $component->incidents()
            ->whereKeyNot($resolved->getKey())
            ->whereNull('incidents.resolved_at')
            ->pluck('component_incident.status')
            ->map(fn ($status) => ComponentStatus::tryFrom((int) $status))->filter();

        if ($open->isNotEmpty()) {
            return ComponentStatus::worst($open);
        }

        return Maintenance::holds($component->id) ? ComponentStatus::UnderMaintenance : ComponentStatus::Operational;
    }
}
