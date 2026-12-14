<?php

namespace App\Services\Hero;

use App\Enums\ComponentStatus;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;

/**
 * An incident or planned work that is not there, for the preview of the Layout screen: how the
 * headline looks when something is wrong, without anything going wrong. Never saved; the
 * components it touches are copies, so the models of the request keep their real state.
 */
final class PreviewSample
{
    public static function incident(CarbonInterface $now, ?Component $target): Incident
    {
        $incident = (new Incident)->forceFill([
            'name' => __('Example: email is delayed'),
            'occurred_at' => $now->copy()->subMinutes(118),
            'resolved_at' => null,
        ]);
        $update = (new IncidentUpdate)->forceFill([
            'message' => __('Example: the queue is draining. The latest message of an incident shows here.'),
            'created_at' => $now->copy()->subMinutes(4),
        ]);
        $incident->setRelation('updates', collect([$update]));
        $incident->setRelation('components', $target
            ? collect([(clone $target)->setRelation('pivot', new Pivot(['status' => ComponentStatus::PartialOutage->value]))])
            : collect());

        return $incident;
    }

    public static function maintenance(CarbonInterface $now, ?Component $target): Maintenance
    {
        $work = (new Maintenance)->forceFill([
            'title' => __('Example: storage upgrade, short pause possible'),
            'starts_at' => $now->copy()->subMinutes(95),
            'ends_at' => $now->copy()->addMinutes(150),
        ]);
        $work->setRelation('components', $target ? collect([$target]) : collect());

        return $work;
    }

    /** @param  Collection<int, Component>  $components */
    public static function components(Collection $components, ?int $id, ComponentStatus $status): Collection
    {
        return $components->map(fn (Component $component) => $component->id === $id
            ? tap(clone $component, fn (Component $copy) => $copy->status = $status)
            : $component);
    }

    /** @param  Collection<int, ComponentGroup>  $groups */
    public static function groups(Collection $groups, ?int $id, ComponentStatus $status): Collection
    {
        return $groups->map(fn (ComponentGroup $group) => $group->components->contains('id', $id)
            ? (clone $group)->setRelation('components', self::components($group->components, $id, $status))
            : $group);
    }
}
