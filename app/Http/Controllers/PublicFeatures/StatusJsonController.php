<?php

namespace App\Http\Controllers\PublicFeatures;

use App\Enums\ComponentStatus;
use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Services\Branding;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\PublicComponents;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * GET /status.json: the status page for a script. The same answer a visitor
 * reads, in words that do not change with the language and times in UTC. The
 * lists are bounded and each is one query, however busy the page is.
 */
class StatusJsonController extends Controller
{
    public const MAX_COMPONENTS = 500;

    /** Open incidents, and windows that run at the same time. */
    public const MAX_ENTRIES = 50;

    public const MAX_MESSAGE = 5000;

    public function __invoke(Branding $branding): JsonResponse
    {
        // A list the page leaves out stays empty here.
        $components = $branding->module('page.show_services')
            ? PublicComponents::inPageOrder(PublicComponents::query())->with('group')->limit(self::MAX_COMPONENTS)->get()
            : collect();
        $worst = PublicComponents::worst();

        return response()->json([
            'page' => ['name' => app(PageContext::class)->page()->name, 'url' => PageUrls::route('status')],
            'status' => $worst->key(),
            'label' => __($worst->label()),
            'components' => $components->whereNull('component_group_id')->map($this->component(...))->values(),
            'groups' => $components->whereNotNull('component_group_id')->groupBy('component_group_id')->map(fn (Collection $members) => [
                'id' => $members->first()->group->id,
                'name' => $members->first()->group->name,
                'status' => ComponentStatus::from((int) $members->max(fn (Component $component) => $component->status->value))->key(),
                'components' => $members->map($this->component(...))->values(),
            ])->values(),
            'incidents' => $branding->module('page.show_incidents') ? $this->incidents() : [],
            'maintenance' => $this->maintenance(),
            'generated_at' => $this->time(now()),
        ])->header('Access-Control-Allow-Origin', '*')->header('Cache-Control', 'public, max-age=30');
    }

    /** @return array<string, mixed> */
    private function component(Component $component): array
    {
        return [
            'id' => $component->id,
            'name' => $component->name,
            'status' => $component->status->key(),
            'changed_at' => $this->time($component->status_changed_at),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function incidents(): array
    {
        // Once for the whole list: every address built looks up the page again.
        $address = Str::beforeLast(PageUrls::route('public.incident', ['incident' => 0]), '0');

        return Incident::public()->whereNull('resolved_at')
            ->with(['components' => $this->visible(...), 'updates' => fn ($q) => $q->reorder()->latest('created_at')->latest('id')->limit(1)])
            ->latest('occurred_at')->latest('id')->limit(self::MAX_ENTRIES)->get()
            ->map(function (Incident $incident) use ($address) {
                $update = $incident->updates->first();

                return [
                    'id' => $incident->id,
                    'name' => $incident->name,
                    'status' => $incident->status->key(),
                    'url' => $address.$incident->id,
                    'started_at' => $this->time($incident->occurred_at),
                    'components' => $this->names($incident->components),
                    'latest_update' => $update === null ? null : [
                        'status' => $update->status->key(),
                        'message' => $this->message($update->message),
                        'created_at' => $this->time($update->created_at),
                    ],
                ];
            })->all();
    }

    /** @return array{running: array<int, array<string, mixed>>, next: array<string, mixed>|null} */
    private function maintenance(): array
    {
        $windows = fn () => Maintenance::visible()->with(['components' => $this->visible(...)])->orderBy('starts_at')->orderBy('id');
        $data = fn (Maintenance $window) => [
            'id' => $window->id,
            'title' => $window->title,
            'message' => $this->message($window->message),
            'starts_at' => $this->time($window->starts_at),
            'ends_at' => $this->time($window->ends_at),
            'components' => $this->names($window->components),
        ];
        $next = $windows()->where('starts_at', '>', now())->first();

        return [
            'running' => $windows()->where('starts_at', '<=', now())->limit(self::MAX_ENTRIES)->get()->map($data)->all(),
            'next' => $next === null ? null : $data($next),
        ];
    }

    /** Only components the page shows may be named beside an incident or a window. */
    private function visible($query): void
    {
        $query->whereIn('components.id', PublicComponents::query()->select('id'));
    }

    /**
     * @param  Collection<int, Component>  $components
     * @return Collection<int, array{id: int, name: string}>
     */
    private function names(Collection $components): Collection
    {
        return $components->map(fn (Component $component) => ['id' => $component->id, 'name' => $component->name])->values();
    }

    private function message(?string $message): ?string
    {
        return $message === null ? null : mb_substr($message, 0, self::MAX_MESSAGE);
    }

    private function time(?CarbonInterface $time): ?string
    {
        return $time?->copy()->utc()->toIso8601String();
    }
}
