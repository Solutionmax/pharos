{{-- Containers on this server: every container the agent saw, and a tick for the ones that become a
     component. A form of its own, outside the component form. --}}
@php
  $agent = $component->serverAgent;
  $containers = $agent->containers;
  $groupId = $agent->container_group_id;
@endphp
<form method="POST" action="{{ \App\Services\PageUrls::route('admin.components.containers', $component) }}" class="panel" id="containers" data-containers-form>
  @csrf @method('PUT')
  <div class="panel-hd"><h3>{{ __('Containers on this server') }}</h3><span class="hint">{{ __('Found by the agent on :server', ['server' => $component->name]) }}</span></div>
  <div class="panel-bd">
    @if (! ($agent->last['docker'] ?? false) && $containers->isEmpty())
      <span class="help">{{ __('The agent found no Docker on this server. Where Docker runs, its containers appear here after the next report.') }}</span>
    @elseif ($containers->isEmpty())
      <span class="help">{{ __('Docker runs on this server, without containers.') }}</span>
    @else
      <div class="limits-wrap">
        <table class="limits dk">
          <thead><tr><th scope="col">{{ __('Container') }}</th><th scope="col">{{ __('Image') }}</th><th scope="col">{{ __('Now') }}</th><th scope="col">{{ __('Shown as') }}</th></tr></thead>
          <tbody>
            @foreach ($containers as $container)
              @php
                $gone = $container->isGone();
                $tone = $gone || in_array($container->state, \App\Models\ServerContainer::STOPPED, true) ? 'x' : ($container->state === 'running' && $container->health !== 'unhealthy' ? 'ok' : 'w');
              @endphp
              <tr @class(['no' => $container->component_id === null])>
                <td><label class="check"><input type="checkbox" name="containers[]" value="{{ $container->name }}" @checked($container->component_id !== null) @if ($container->component_id !== null) data-was-ticked @endif> <b>{{ $container->name }}</b></label></td>
                <td class="img">{{ $container->image }}</td>
                <td class="st {{ $tone }}"><i></i>{{ $gone ? __('gone') : ($container->health === 'unhealthy' ? __('unhealthy') : $container->state) }}</td>
                <td class="cp">{{ $container->component ? ($container->component->group?->name ? $container->component->group->name.' / ' : '').$container->component->name : __('Not shown') }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif

    <div class="fields" style="margin-top:14px">
      <div class="field">
        <label for="container_group">{{ __('Put new components in') }}</label>
        <select id="container_group" name="container_group">
          @php $hasContainers = $groups->contains('name', __('Containers')); @endphp
          @unless ($hasContainers)<option value="new" @selected($groupId === null)>{{ __('Containers') }} ({{ __('a new service') }})</option>@endunless
          @foreach ($groups as $group)
            <option value="{{ $group->id }}" @selected($groupId === $group->id || ($groupId === null && $group->name === __('Containers')))>{{ $group->name }}</option>
          @endforeach
          <option value="">{{ __('Ungrouped') }}</option>
        </select>
      </div>
      <div class="field">
        <label for="restart_limit">{{ __('Restarts before it counts') }}</label>
        <input id="restart_limit" name="restart_limit" type="number" min="1" max="1000" value="{{ $agent->restart_limit }}">
        <span class="help">{{ __('Per hour. Below this a restart changes nothing.') }}</span>
      </div>
      <div class="field">
        <label for="stopped_status">{{ __('A stopped container is') }}</label>
        <select id="stopped_status" name="stopped_status">
          @foreach ([\App\Enums\ComponentStatus::MajorOutage, \App\Enums\ComponentStatus::PartialOutage] as $status)
            <option value="{{ $status->value }}" @selected($agent->stopped_status === $status)>{{ __($status->label()) }}</option>
          @endforeach
        </select>
      </div>
    </div>
    <span class="help">{{ __('Tick a container to make it a component. A new container on the server appears in this list, but never becomes a component by itself. The agent only reads from Docker; it never starts, stops or changes a container.') }}</span>
    <div class="actions">
      <button class="btn" type="submit">{{ __('Save containers') }}</button>
    </div>
  </div>
</form>
