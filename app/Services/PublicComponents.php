<?php

namespace App\Services;

use App\Enums\ComponentStatus;
use App\Models\Component;
use App\Models\ComponentGroup;
use Illuminate\Database\Eloquent\Builder;

/** One public visibility boundary shared by badges, widget, subscriptions and reports. */
class PublicComponents
{
    /** @return Builder<Component> */
    public static function query(): Builder
    {
        return Component::query()->where('enabled', true)
            ->where(fn ($q) => $q->whereNull('component_group_id')
                ->orWhereHas('group', fn ($group) => $group->where('visible', true)));
    }

    /**
     * The groups the status page shows: visible, and with a component to show in them.
     *
     * @return Builder<ComponentGroup>
     */
    public static function groups(): Builder
    {
        return ComponentGroup::query()->where('visible', true)
            ->whereHas('components', fn ($component) => $component->where('enabled', true));
    }

    /** The overall status: that of the worst component a visitor can see. */
    public static function worst(): ComponentStatus
    {
        return ComponentStatus::worst(self::query()->distinct()->pluck('status'));
    }

    /**
     * The order of the status page itself: components without a service first,
     * then service by service. The position alone starts at zero in every
     * service, so on its own it mixes them.
     *
     * @param  Builder<Component>  $query
     * @return Builder<Component>
     */
    public static function inPageOrder(Builder $query): Builder
    {
        return $query->orderByRaw('case when component_group_id is null then 0 else 1 end')
            ->orderBy(ComponentGroup::query()->select('position')->whereColumn('component_groups.id', 'components.component_group_id')->limit(1))
            ->orderBy('component_group_id')->orderBy('position')->orderBy('id');
    }

    /**
     * What a public report lists: a component whose uptime the owner keeps off
     * the status page stays out of the report as well.
     *
     * @return Builder<Component>
     */
    public static function reported(): Builder
    {
        return self::inPageOrder(self::query()->where('show_uptime', true));
    }

    /**
     * The visibility of an incident that a machine opens (a failing check, a
     * missed heartbeat, an integration that did not say). Public only when it
     * touches a service the public page shows: an outage of a service in a
     * hidden group, or of a switched off one, stays with the team. Without any
     * service there is nothing to judge by, so it stays public as before.
     *
     * @param  array<int, int>  $componentIds
     */
    public static function automaticVisibility(array $componentIds): string
    {
        if ($componentIds === []) {
            return 'public';
        }

        return self::query()->whereKey($componentIds)->exists() ? 'public' : 'internal';
    }
}
