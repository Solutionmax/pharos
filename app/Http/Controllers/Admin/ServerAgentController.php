<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ComponentStatus;
use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\ServerAgent;
use App\Services\AutoIncidents;
use App\Services\Localization;
use App\Services\PageUrls;
use App\Services\ServerAgents;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The two things on a server's edit screen that are not the component form. */
class ServerAgentController extends Controller
{
    public function renew(Component $component, ServerAgents $agents): RedirectResponse
    {
        $agents->renew($this->agentOf($component));

        return redirect()->to(PageUrls::route('admin.components.edit', $component).'#agent')
            ->with('status', __('New key made. The agent on :name stops reporting until you run the new line on it.', ['name' => $component->name]));
    }

    /**
     * Ticked containers become components, unticked ones stop being one. A container the
     * agent reports is never ticked here by itself.
     */
    public function containers(Request $request, Component $component): RedirectResponse
    {
        $agent = $this->agentOf($component);
        $data = $request->validate([
            'containers' => ['sometimes', 'array', 'max:200'],
            'containers.*' => ['string', 'max:128', 'distinct'],
            'container_group' => ['sometimes', 'nullable', Rule::in(['', 'new', ...ComponentGroup::pluck('id')->map(fn ($id) => (string) $id)->all()])],
            'restart_limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'stopped_status' => ['sometimes', Rule::in([ComponentStatus::MajorOutage->value, ComponentStatus::PartialOutage->value])],
        ]);
        $wanted = array_values(array_unique($data['containers'] ?? []));

        $added = DB::transaction(function () use ($agent, $data, $wanted) {
            $agent->update([
                'restart_limit' => (int) ($data['restart_limit'] ?? $agent->restart_limit),
                'stopped_status' => (int) ($data['stopped_status'] ?? $agent->stopped_status->value),
            ]);
            $group = $this->group($agent, $data['container_group'] ?? 'new');
            $added = 0;

            foreach ($agent->containers()->with('component')->get() as $container) {
                $ticked = in_array($container->name, $wanted, true);
                if ($ticked && $container->component === null) {
                    $made = Component::create([
                        'name' => $container->name,
                        'description' => $container->image,
                        'component_group_id' => $group?->id,
                        'source' => 'docker',
                        'status' => ComponentStatus::Operational,
                        'position' => (int) Component::max('position') + 1,
                    ]);
                    ServerAgents::containerCheck($made, $agent, $container->name);
                    $container->update(['component_id' => $made->id]);
                    $added++;
                } elseif (! $ticked && $container->component !== null) {
                    AutoIncidents::close($container->component);
                    $container->component->delete();
                }
            }

            return $added;
        });

        return redirect()->to(PageUrls::route('admin.components.edit', $component).'#containers')
            ->with('status', $added > 0
                ? __('Containers saved. :count new components are on the page.', ['count' => $added])
                : __('Containers saved.'));
    }

    private function agentOf(Component $component): ServerAgent
    {
        $agent = $component->serverAgent;
        abort_if($agent === null, 404);

        return $agent;
    }

    /** The service new container components go in: the one chosen, else one called Containers. */
    private function group(ServerAgent $agent, ?string $choice): ?ComponentGroup
    {
        if ($choice === '') {
            $agent->update(['container_group_id' => null]);

            return null;
        }
        $group = $choice === 'new' ? null : ComponentGroup::find($choice);
        $name = __('Containers', [], Localization::page());
        $group ??= ComponentGroup::where('name', $name)->first()
            ?? ComponentGroup::create(['name' => $name, 'position' => (int) ComponentGroup::max('position') + 1]);
        $agent->update(['container_group_id' => $group->id]);

        return $group;
    }
}
