<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ComponentGroup;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\Uptime;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Services are the top level of the status page. Cachet calls them component
 * groups; customers read them as "the thing I bought".
 */
class GroupController extends Controller
{
    /**
     * A screen is only top level when the sidebar sent you. Arriving from
     * the Status page screen makes it a detour, and a detour needs a way back.
     */
    protected function origin(Request $request): ?array
    {
        return $request->query('from') === 'status-page'
            ? ['url' => PageUrls::route('admin.status-page'), 'label' => 'Status page']
            : null;
    }

    /** Keeps ?from= alive across redirects so the trail does not break on save. */
    protected function back(Request $request): string
    {
        return PageUrls::route('admin.groups', $request->query('from') ? ['from' => $request->query('from')] : []);
    }

    public function index(Request $request)
    {
        $groups = ComponentGroup::with(['components' => fn ($query) => $query->where('enabled', true)])->withCount('components')->orderBy('position')->get();
        $uptime = app(Uptime::class);
        $bars = $uptime->barsFor($groups->flatMap->components);

        return view('admin.groups', [
            'groups' => $groups,
            'serviceBars' => $groups->mapWithKeys(fn ($group) => [$group->id => $uptime->aggregate($group->components->mapWithKeys(fn ($component) => [$component->id => $bars[$component->id]])->all())]),
            'origin' => $this->origin($request),
            'from' => $request->query('from'),
        ]);
    }

    public function create(Request $request)
    {
        return view('admin.group-form', [
            'group' => new ComponentGroup,
            'from' => $request->query('from'),
            'listUrl' => $this->back($request),
        ]);
    }

    public function edit(Request $request, ComponentGroup $group)
    {
        return view('admin.group-form', [
            'group' => $group->loadCount('components'),
            'from' => $request->query('from'),
            'listUrl' => $this->back($request),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $group = ComponentGroup::create($data + [
            'position' => (ComponentGroup::max('position') ?? 0) + 1,
        ]);

        // The component form creates services from a dialog without leaving the
        // page, so it needs the new row back rather than a redirect. Same
        // validation, same rules — only the reply differs.
        if ($request->expectsJson()) {
            return response()->json(['id' => $group->id, 'name' => $group->name], 201);
        }

        return redirect()->to($this->back($request))->with('status', __('Service ":name" added.', ['name' => $data['name']]));
    }

    public function update(Request $request, ComponentGroup $group)
    {
        $group->update($this->validated($request));

        return redirect()->to($this->back($request))->with('status', __('Service ":name" saved.', ['name' => $group->name]));
    }

    public function destroy(Request $request, ComponentGroup $group)
    {
        // Components outlive their group: deleting a service must not silently
        // take a customer's uptime history with it.
        $orphans = $group->components()->count();
        $group->components()->update(['component_group_id' => null]);

        $name = $group->name;
        $group->delete();

        if ($request->expectsJson()) {
            return response()->json(['deleted' => true, 'orphans' => $orphans]);
        }

        return redirect()->to($this->back($request))->with(
            'status',
            $orphans > 0
                ? trans_choice('Service ":name" deleted. :count component kept, now ungrouped.|Service ":name" deleted. :count components kept, now ungrouped.', $orphans, ['name' => $name])
                : __('Service ":name" deleted.', ['name' => $name]),
        );
    }

    public function move(Request $request, ComponentGroup $group)
    {
        // Renumber the list as it is shown, then swap with the neighbour: tied or
        // gapped positions (an imported or auto-made service) made a move jump.
        $groups = ComponentGroup::orderBy('position')->orderBy('id')->get()->values();
        $at = $groups->search(fn (ComponentGroup $row) => $row->is($group));
        $to = $at + ($request->input('direction') === 'up' ? -1 : 1);

        if ($at !== false && $groups->has($to)) {
            $order = $groups->all();
            [$order[$at], $order[$to]] = [$order[$to], $order[$at]];

            foreach ($order as $index => $row) {
                $row->position = $index + 1;
                $row->save();
            }
        }

        return redirect()->to($this->back($request));
    }

    protected function validated(Request $request): array
    {
        $group = $request->route('group');
        $data = $request->validate([
            // One name per service on a page: two "Web" pills cannot be told apart.
            'name' => ['required', 'string', 'max:80', Rule::unique('component_groups', 'name')
                ->where('status_page_id', app(PageContext::class)->id())
                ->ignore($group instanceof ComponentGroup ? $group->id : null)],
            'collapsed' => ['sometimes', 'boolean'],
            'visible' => ['sometimes', 'boolean'],
        ], ['name.unique' => __('There is already a service called :name on this page.', ['name' => is_string($name = $request->input('name')) ? $name : ''])]);

        return [
            'name' => $data['name'],
            'collapsed' => (bool) ($data['collapsed'] ?? false),
            'visible' => (bool) ($data['visible'] ?? false),
        ];
    }
}
