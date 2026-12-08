<?php

namespace App\Services;

use App\Enums\IncidentStatus;
use App\Models\Component;
use App\Models\Incident;
use App\Models\IncidentUpdate;

/**
 * An incident opened by a check resolves itself when that check recovers. When the
 * component, its check or its limit goes away there is nothing left to recover, so the
 * incident would sit on the public page as "Investigating" forever. This closes it with a
 * reason rather than leaving it, or deleting history nobody asked to lose.
 */
class AutoIncidents
{
    /** Every kind of automatic incident a component can have. */
    public const KINDS = ['check:', 'slow:', 'limit:'];

    /** @param  list<string>  $kinds */
    public static function close(Component $component, array $kinds = self::KINDS, string $message = 'Closed because the component was removed. This incident could not resolve itself any more.'): void
    {
        $open = Incident::whereIn('grouping_key', array_map(fn (string $kind) => $kind.$component->id, $kinds))
            ->where('auto_resolve', true)
            ->whereNull('resolved_at')
            ->get();

        foreach ($open as $incident) {
            $incident->update(['status' => IncidentStatus::Resolved, 'resolved_at' => now()]);

            IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => IncidentStatus::Resolved,
                'message' => $message,
                'automatic' => true,
            ]);
        }
    }
}
