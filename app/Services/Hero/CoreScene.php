<?php

namespace App\Services\Hero;

use App\Enums\ComponentStatus;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Services\Localization;
use App\Services\StatusTimeline;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The Core headline: every service of the page on its own line from the status, with its state,
 * and the next planned work hanging under them. The lines themselves are drawn by
 * pharos-status.js from where the nodes land; without a script the list reads on its own.
 */
final class CoreScene
{
    /** More services than this and the rest is left to the list below the headline. */
    public const MAX_NODES = 6;

    /** Names of troubled components shown under a service before "and 3 more". */
    private const NAMES = 2;

    /**
     * @param  Collection<int, ComponentGroup>  $groups  visible services, with their enabled components
     * @param  Collection<int, Component>  $loose  enabled components in no service
     * @param  Collection<int, Incident>  $open  open public incidents
     * @param  Collection<int, Maintenance>  $live  planned work under way
     * @return array{nodes: list<array{name: string, tone: string, status: string, sub: ?string}>, more: int, next: ?array{id: int, title: string, span: string, when: string}}
     */
    public static function build(Collection $groups, Collection $loose, Collection $open, Collection $live, ?Maintenance $next, CarbonInterface $now): array
    {
        $nodes = $loose->map(fn (Component $component) => self::node($component->name, $component->status, collect([$component]), $open, $live, $now, null))
            ->concat($groups->filter(fn (ComponentGroup $group) => $group->components->isNotEmpty())
                ->map(fn (ComponentGroup $group) => self::node($group->name, $group->status(), $group->components, $open, $live, $now, $group->components->count())))
            ->values();

        $line = $next ? LineScene::build($now, collect(), null, collect(), $next)['next'] : null;

        return [
            'nodes' => $nodes->take(self::MAX_NODES)->all(),
            'more' => max(0, $nodes->count() - self::MAX_NODES),
            'next' => $line,
        ];
    }

    /** @return array{name: string, tone: string, status: string, sub: ?string} */
    private static function node(string $name, ComponentStatus $status, Collection $components, Collection $open, Collection $live, CarbonInterface $now, ?int $count): array
    {
        $troubled = $components->reject(fn (Component $c) => $c->status === ComponentStatus::Operational);

        return [
            'name' => $name,
            'tone' => $status->tone(),
            'status' => __($status->label()),
            'sub' => $troubled->isEmpty()
                ? ($count === null ? null : $count.' '.Localization::plural('service', $count))
                : self::trouble($troubled, $open, $live, $now, $count !== null),
        ];
    }

    /** "Outbound queue, since 21:54": what is wrong in a service, and since or until when. */
    private static function trouble(Collection $troubled, Collection $open, Collection $live, CarbonInterface $now, bool $named): ?string
    {
        $ids = $troubled->pluck('id');
        $names = $troubled->pluck('name');
        $list = $names->count() > self::NAMES
            ? __(':names and :n more', ['names' => $names->take(self::NAMES)->join(', '), 'n' => $names->count() - self::NAMES])
            : $names->join(__(' and '));

        $work = $live->first(fn (Maintenance $m) => $m->components->pluck('id')->intersect($ids)->isNotEmpty());
        $incident = $open->first(fn (Incident $i) => $i->components->pluck('id')->intersect($ids)->isNotEmpty());
        $when = match (true) {
            $work !== null => ['until', LineScene::moment($work->ends_at, $now)],
            $incident !== null => ['since', StatusTimeline::clock($incident->occurred_at, $now)],
            default => null,
        };

        // A component on its own needs no name under its name.
        if (! $named) {
            return $when ? __($when[0] === 'until' ? 'Until :time' : 'Since :time', ['time' => $when[1]]) : null;
        }

        return $when ? __($when[0] === 'until' ? ':names, until :time' : ':names, since :time', ['names' => $list, 'time' => $when[1]]) : $list;
    }
}
