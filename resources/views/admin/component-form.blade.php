@extends('layouts.admin')
@section('title', $component->exists ? 'Edit component' : 'Add a component')
@section('content')
@php
  $check = $component->check;
  $source = old('source', $component->source);
  // Fields of one source: shown for it, hidden for the others (the script below keeps it so).
  $onlyFor = fn (string $sources) => in_array($source, explode(' ', $sources), true) ? '' : 'hidden';
  $notFor = fn (string $sources) => in_array($source, explode(' ', $sources), true) ? 'hidden' : '';
  // Within a Pharos check, the fields of its kind: expected text for HTTP, the record for DNS.
  $checkKind = old('check_type', $check?->type?->value ?? 'http');
  $onlyKind = fn (string $kinds) => in_array($checkKind, explode(' ', $kinds), true) ? '' : 'hidden';
  $agentDisks = $component->serverAgent?->last['disks'] ?? [];
@endphp
@push('head-assets')
<link rel="stylesheet" href="{{ asset('assets/pharos-agent.css') }}?v={{ @filemtime(public_path('assets/pharos-agent.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/pharos-check.css') }}?v={{ @filemtime(public_path('assets/pharos-check.css')) }}">
@endpush
@include('partials.pagehead', [
  'title' => $component->exists ? __('Edit :name', ['name' => $component->name]) : 'Add a component',
  'back' => ['url' => \App\Services\PageUrls::route('admin.components'), 'label' => 'Components'],
])

<form method="POST" action="{{ $component->exists ? \App\Services\PageUrls::route('admin.components.update', $component) : \App\Services\PageUrls::route('admin.components.store') }}">
  @csrf
  @if ($component->exists) @method('PUT') @endif

  <div class="panel">
    <div class="panel-hd"><h3>{{ __('What it is') }}</h3></div>
    <div class="panel-bd">
      <div class="fields">
        <div class="field">
          <span class="lblrow"><label for="name">{{ __('Name') }}</label>
            @include('partials.tip', ['text' => 'The name shown on the public page and in this list. Use whatever your customers will recognise: a service name or a server name, whichever they know.'])</span>
          <input id="name" name="name" type="text" value="{{ old('name', $component->name) }}" required placeholder="{{ __('Website') }}">
        </div>
        <div class="field">
          <span class="lblrow"><label for="status">{{ __('Status') }}</label>
            @include('partials.tip', ['text' => 'The status shown right now. A Pharos check overwrites this on its next run, except Under maintenance, which stays until you clear it. With Manual only it stays exactly as you set it.'])</span>
          <select id="status" name="status">
            @foreach (\App\Enums\ComponentStatus::cases() as $case)
              <option value="{{ $case->value }}" @selected(old('status', $component->status?->value ?? 1) == $case->value)>{{ __($case->label() ?? '') }}</option>
            @endforeach
          </select>
        </div>
        <div class="field">
          <span class="lblrow"><label for="component_group_id">{{ __('Group') }}</label>
            @include('partials.tip', ['text' => 'The service this appears under on the public page. Ungrouped is published too, as a row of its own without a heading.'])</span>

          {{-- A select is the right control once there are a lot of services; up
               to a handful, chips show every option at once and take one click. --}}
          @if ($groups->count() > 10)
            <select id="component_group_id" name="component_group_id">
              <option value="">{{ __('Ungrouped') }}</option>
              @foreach ($groups as $group)
                <option value="{{ $group->id }}" @selected(old('component_group_id', $component->component_group_id) == $group->id)>{{ $group->name }}</option>
              @endforeach
            </select>
            <button type="button" class="linkbtn" data-new-service>{{ __('+ New service') }}</button>
          @else
            <input type="hidden" id="component_group_id" name="component_group_id"
                   value="{{ old('component_group_id', $component->component_group_id) }}">
            <span class="chips" data-group-picker>
              <span class="chip" data-value="" data-on="false">
                <button type="button" class="pick">{{ __('Ungrouped') }}</button>
              </span>
              @foreach ($groups as $group)
                <span class="chip" data-value="{{ $group->id }}" data-on="false">
                  <button type="button" class="pick">{{ $group->name }}</button>
                  <button type="button" class="drop" data-drop-service="{{ $group->id }}"
                          data-count="{{ $group->components()->count() }}"
                          aria-label="{{ __('Delete the service :name', ['name' => $group->name]) }}">{{ __('×') }}</button>
                </span>
              @endforeach
              <button type="button" class="add" data-new-service>{{ __('+ New service') }}</button>
            </span>
            <span class="help">{{ __('Click a service to put this component in it. The × deletes the service itself.') }}</span>
          @endif
        </div>
      </div>

      <div class="field wide">
        <span class="lblrow"><label for="description">{{ __('Description') }}</label>
          @include('partials.tip', ['text' => 'One sentence under the name on the public page. Write it for the customer reading it during an outage.'])</span>
        <input id="description" name="description" type="text" value="{{ old('description', $component->description) }}"
               placeholder="{{ __('Availability of your website') }}">
        <span class="help">{{ __('Shown under the name on the status page. Keep it in customer language.') }}</span>
      </div>

      <div class="fields">
        <div class="field">
          <span class="lblrow"><label for="link">{{ __('Link') }}</label>
            @include('partials.tip', ['text' => 'Optional. Turns the name on the public page into a link that opens in a new tab. http and https only.'])</span>
          <input id="link" name="link" type="url" value="{{ old('link', $component->link) }}" placeholder="https://example.net">
        </div>
        <div class="field">
          <span class="lblrow"><label for="tags">{{ __('Tags') }}</label>
            @include('partials.tip', ['text' => 'Only returned by the API, for scripts written against Cachet. Nothing inside Pharos reads them.'])</span>
          <input id="tags" name="tags" type="text" value="{{ old('tags', $component->tags) }}" placeholder="{{ __('shared, nl-1, cpanel') }}">
          <span class="help">{{ __('Comma separated.') }}</span>
          @if ($knownTags !== [])
            <span class="chips" data-tag-picker>
              @foreach ($knownTags as $tag)
                <span class="chip" data-value="{{ $tag }}" data-on="false">
                  <button type="button" class="pick">{{ $tag }}</button>
                  <button type="button" class="drop" data-drop-tag="{{ $tag }}"
                          aria-label="{{ __('Remove the tag :tag from every component', ['tag' => $tag]) }}">{{ __('×') }}</button>
                </span>
              @endforeach
            </span>
            <span class="help">{{ __('Click a tag to put it on this component. The × removes it from every component.') }}</span>
          @endif
        </div>
      </div>
    </div>
  </div>

  <div class="panel">
    <div class="panel-hd"><h3>{{ __('How it is checked') }}</h3><span class="hint">{{ in_array($source, ['agent', 'docker'], true) ? __('An agent on the server reports every minute') : __('Leave on Manual only to set the status by hand') }}</span></div>
    <div class="panel-bd">
      <div class="fields">
        <div class="field">
          <span class="lblrow"><label for="source">{{ __('Source') }}</label>
            @include('partials.tip', ['text' => 'Who sets this status. Checked by Pharos: Pharos tests it itself, over HTTP, ping, DNS or TCP, or with a heartbeat from your job. Set from outside: Uptime Kuma, n8n or a script writes it through the API. Manual only: you set it here. Pharos marks a service as set from outside by itself the first time the API or Uptime Kuma writes its status.'])</span>
          <select id="source" name="source">
            @foreach ($component->container ? ['Checked by Pharos' => ['docker' => 'Docker container']] : ['Checked by Pharos' => ['check' => 'HTTP, ping, DNS or TCP check', 'heartbeat' => 'Heartbeat from your job', 'agent' => 'Server agent'], 'Set from outside' => ['kuma' => 'Uptime Kuma', 'webhook' => 'API or webhook (n8n, scripts)', 'upstream' => 'Upstream provider'], 'Set by hand' => ['manual' => 'Manual only']] as $sourceGroup => $sourceOptions)
              <optgroup label="{{ __($sourceGroup) }}">
                @foreach ($sourceOptions as $value => $label)
                  <option value="{{ $value }}" @selected(old('source', $component->source) === $value)>{{ __($label) }}</option>
                @endforeach
              </optgroup>
            @endforeach
          </select>
        </div>
        <div class="field" data-show-for="agent" {{ $onlyFor('agent') }}>
          <span class="lblrow"><label for="disk_mount">{{ __('Disk to watch') }}</label>
            @include('partials.tip', ['text' => 'The disk whose use counts against the limits and shows in the strip. Every disk: the fullest one counts.'])</span>
          <select id="disk_mount" name="disk_mount">
            <option value="">{{ __('Every disk: the fullest counts') }}</option>
            @foreach ($agentDisks as $agentDisk)
              <option value="{{ $agentDisk['mount'] }}" @selected(old('disk_mount', $component->serverAgent?->disk_mount) === $agentDisk['mount'])>{{ $agentDisk['mount'] }} · {{ \App\Services\ServerChart::size($agentDisk['total']) }}</option>
            @endforeach
            @if ($component->serverAgent?->disk_mount && ! collect($agentDisks)->contains('mount', $component->serverAgent->disk_mount))
              <option value="{{ $component->serverAgent->disk_mount }}" selected>{{ $component->serverAgent->disk_mount }}</option>
            @endif
          </select>
        </div>
        <div class="field" data-show-for="check" {{ $onlyFor('check') }}>
          <span class="lblrow"><label for="check_type">{{ __('Check') }}</label>
            @include('partials.tip', ['text' => 'HTTP asks for a web page and reads the answer. Ping only asks whether a machine is there. TCP port opens a socket: for mail, databases, anything without a web page.'])</span>
          <select id="check_type" name="check_type">
            <option value="http" @selected(old('check_type', $check?->type->value) === 'http')>{{ __('HTTP') }}</option>
            <option value="ping" @selected(old('check_type', $check?->type->value) === 'ping')>{{ __('Ping') }}</option>
            <option value="dns" @selected(old('check_type', $check?->type->value) === 'dns')>{{ __('DNS record') }}</option>
            <option value="tcp" @selected(old('check_type', $check?->type->value) === 'tcp')>{{ __('TCP port') }}</option>
          </select>
        </div>
        <div class="field" data-show-for="check heartbeat" {{ $onlyFor('check heartbeat') }}>
          <span class="lblrow"><label for="check_interval">{{ __('Interval (seconds)') }}</label>
            @include('partials.tip', ['text' => 'How often to look, minimum 30 seconds. Two failures in a row turn it red and open an incident; the first success turns it green, and three in a row close the incident.'])</span>
          <input id="check_interval" name="check_interval" type="number" min="30" max="86400"
                 value="{{ old('check_interval', $check?->interval_seconds ?? 60) }}">
        </div>
      </div>

      @include('admin.partials.agent-settings')
      @if ($component->container)
        <span class="help" data-show-for="docker">{{ __('This container comes from the agent on :server. Untick it there, under Containers on this server, to remove it.', ['server' => $component->container->agent?->component?->name]) }}</span>
      @endif

      <div class="src-address" data-show-for="kuma webhook" {{ $onlyFor('kuma webhook') }}>
        @if (! $component->exists)
          <p class="help">{{ __('Save the component first: its address appears here.') }}</p>
        @else
          <div data-show-for="kuma" {{ $onlyFor('kuma') }}>
            <b>{{ __('Address for Uptime Kuma') }}</b>
            <div class="copy"><code>{{ \App\Services\PageUrls::api('integrations/kuma/'.$component->id) }}</code></div>
            <p class="help">{{ __('In Uptime Kuma: Settings, Notifications, Setup notification, type Webhook. Paste this address, and under Additional headers') }} <span class="mono">{"Authorization": "Bearer YOUR_TOKEN"}</span> {{ __('with a token of this page.') }}</p>
          </div>
          <div data-show-for="webhook" {{ $onlyFor('webhook') }}>
            <b>{{ __('Address for the API') }}</b>
            <div class="copy"><span class="mono">PUT</span> <code>{{ \App\Services\PageUrls::api('components/'.$component->id) }}</code></div>
            <p class="help">{{ __('Send') }} <span class="mono">{"status": 1}</span> {{ __('(1 Operational to 4 Major outage) with the header') }} <span class="mono">Authorization: Bearer YOUR_TOKEN</span>.</p>
          </div>
          <p class="help"><a class="integration-link" href="{{ \App\Services\PageUrls::route('admin.integrations.tokens') }}">{{ __('Make a token') }}</a> · <a class="integration-link" href="{{ \App\Services\PageUrls::route('admin.integrations.in') }}">{{ __('Step by step') }}</a></p>
        @endif
        <p class="help">{{ __('The source sets this status, so Pharos runs no check of its own here.') }}</p>
      </div>

      <div class="src-block" data-show-for="check heartbeat" {{ $onlyFor('check heartbeat') }}>
      <div class="src-block" data-show-for="check" {{ $onlyFor('check') }}>
      <div class="field wide">
        <span class="lblrow"><label for="check_target">{{ __('Target') }}</label>
          @include('partials.tip', ['text' => 'What to contact: a full URL for HTTP, a host name or IP address for ping, the name to look up for DNS, host:port for TCP. Only used by a Pharos check. Heartbeat generates its own address, and the other sources ignore this.'])</span>
        <input id="check_target" name="check_target" type="text" value="{{ old('check_target', $check?->type?->value === 'heartbeat' ? '' : $check?->target) }}"
               placeholder="{{ $checkKind === 'ping' ? __('db-01.example.net or 203.0.113.12') : 'https://example.net/' }}">
        @foreach (['http' => 'A full URL, with https://.', 'ping' => 'A host name or an IP address, without a port.', 'tcp' => 'host:port, for example mail.example.net:993.', 'dns' => 'The name to look up, for example example.net.'] as $kind => $help)
          <span class="help" data-kind-for="{{ $kind }}" {{ $onlyKind($kind) }}>{{ __($help) }}</span>
        @endforeach
      </div>

      @include('admin.partials.ping-state')

      <div class="fields">
        <div class="field" data-kind-for="http" {{ $onlyKind('http') }}><label for="expected_keyword">{{ __('Expected HTTP text') }}</label><input id="expected_keyword" name="expected_keyword" maxlength="1000" value="{{ old('expected_keyword', $check?->expected_keyword) }}"><span class="help">{{ __('Optional. A successful response must contain this exact text.') }}</span></div>
        <div class="field" data-kind-for="dns" {{ $onlyKind('dns') }}><label for="dns_type">{{ __('DNS record type') }}</label><select id="dns_type" name="dns_type">@foreach (['A','AAAA','CNAME','MX','TXT'] as $type)<option @selected(old('dns_type',$check?->dns_type)===$type)>{{ $type }}</option>@endforeach</select></div>
        <div class="field" data-kind-for="dns" {{ $onlyKind('dns') }}><label for="dns_expected">{{ __('Expected DNS value') }}</label><input id="dns_expected" name="dns_expected" maxlength="1000" value="{{ old('dns_expected',$check?->dns_expected) }}"><span class="help">{{ __('For MX use priority and hostname, for example 10 mail.example.net.') }}</span></div>
      </div>
      @include('admin.partials.request-options')
      <div class="ck-try" data-try="{{ \App\Support\BrowserUrl::route('admin.components.try', []) }}" hidden><button class="btn ghost" type="button">{{ __('Try it now') }}</button><span class="ck-res" data-try-result role="status"><span class="op-dim">{{ __('Runs this check once with what is filled in. Nothing is saved.') }}</span></span></div>
      <div class="fields">
        <div class="field"><label for="slow_ms">{{ __('Slow above (ms)') }}</label><input id="slow_ms" name="slow_ms" type="number" min="1" max="{{ \App\Http\Controllers\Admin\ComponentController::slowLimitMax($check) }}" value="{{ old('slow_ms', $check?->slow_ms) }}"><span class="help">{{ __('Optional, for HTTP, ping and TCP. An answer slower than this counts as slow, not as down.') }}</span></div>
        <div class="field"><label for="slow_runs">{{ __('Slow checks in a row') }}</label><input id="slow_runs" name="slow_runs" type="number" min="1" max="20" value="{{ old('slow_runs', $check?->slow_runs ?? 3) }}"><span class="help">{{ __('One slow answer changes nothing. This many in a row does.') }}</span></div>
        <div class="field"><label for="slow_status">{{ __('Then show') }}</label><select id="slow_status" name="slow_status">@foreach ([\App\Enums\ComponentStatus::PerformanceIssues, \App\Enums\ComponentStatus::PartialOutage] as $slowStatus)<option value="{{ $slowStatus->value }}" @selected((int) old('slow_status', $check?->slow_status?->value ?? 2) === $slowStatus->value)>{{ __($slowStatus->label()) }}</option>@endforeach</select><span class="help">{{ __('Opens a Slow incident by itself and closes it after 3 fast checks. It costs the service no extra requests.') }}</span></div>
      </div>
      @if ($check?->tls_expires_at)<p>{{ __('TLS certificate expires') }}: {{ $check->tls_expires_at->toDateString() }} @if ($check->tls_warning)<strong>{{ __('Certificate renewal needed') }}</strong>@endif</p>@endif
      <label class="check"><input type="checkbox" name="show_latency" value="1" @checked(old('show_latency',$component->show_latency))> {{ __('Show response time on the public page') }}</label>
      </div>
      @if ($check && $check->type === \App\Enums\CheckType::Heartbeat)
        <x-note id="component.heartbeat-url">
          <b>{{ __('Heartbeat URL.') }}</b> {{ __('Have the job call this when it finishes. Silence for two intervals is the alarm.') }}
          <div class="mono" style="margin-top:8px;word-break:break-all">{{ \App\Services\PageUrls::api("heartbeat/{$check->target}") }}</div>
        </x-note>
      @endif
      </div>

      <div class="switchrow">
        <span class="t"><strong>{{ __('Component enabled') }}</strong><span class="s">{{ __('Disabled components keep their history but are not checked and not shown.') }}</span></span>
        <label class="check"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $component->exists ? $component->enabled : true))> {{ __('Enabled') }}</label>
      </div>
      <div class="switchrow">
        <span class="t"><strong>{{ __('Show the uptime bar') }}</strong><span class="s">{{ __('Turn this off where a percentage would confuse more than help.') }}</span></span>
        <label class="check"><input type="checkbox" name="show_uptime" value="1" @checked(old('show_uptime', $component->exists ? $component->show_uptime : true))> {{ __('Show') }}</label>
      </div>

      <div class="actions">
        <button class="btn" type="submit">{{ $component->exists ? __('Save component') : __('Add component') }}</button>
        <a class="btn ghost" href="{{ \App\Services\PageUrls::route('admin.components') }}">{{ __('Cancel') }}</a>
      </div>
    </div>
  </div>
</form>

@include('admin.partials.request-options-script')
@if ($component->serverAgent)
  {{-- Outside the component form: a form inside a form is invalid HTML. --}}
  <form method="POST" action="{{ \App\Services\PageUrls::route('admin.components.agent-key', $component) }}" id="agent-key-form"
        data-confirm-title="{{ __('Make a new key?') }}"
        data-confirm="{{ __('The agent on this server stops reporting until you run the new line on it. The old line stops working at once.') }}"
        data-confirm-action="{{ __('Make a new key') }}">
    @csrf
  </form>
@endif

@if ($component->exists && $check && ! in_array($check->type, [\App\Enums\CheckType::Agent, \App\Enums\CheckType::Container], true))
@push('head-assets')
<link rel="stylesheet" href="{{ asset('assets/pharos-chart.css') }}?v={{ @filemtime(public_path('assets/pharos-chart.css')) }}">
@endpush
<script @nonce defer src="{{ asset('assets/pharos-chart.js') }}?v={{ @filemtime(public_path('assets/pharos-chart.js')) }}"></script>
@include('partials.latency-chart', ['component' => $component, 'limit' => $check->slow_ms, 'style' => \App\Services\LatencyChart::BARS, 'range' => $latencyRange ?? null])
@endif

@if ($component->exists && ($serverChart ?? null) !== null)
@push('head-assets')
<link rel="stylesheet" href="{{ asset('assets/pharos-chart.css') }}?v={{ @filemtime(public_path('assets/pharos-chart.css')) }}">
@endpush
@include('admin.partials.server-chart')
@include('admin.partials.agent-containers')
@endif

@if ($component->exists && ($recent ?? null) !== null)
  {{-- Under the check settings, outside the form: nothing here is posted. --}}
  <div class="panel" id="recent-checks">
    <div class="panel-hd"><h3>{{ __('Recent checks') }}</h3><span class="hint">{{ __('Last :count runs, oldest on the left', ['count' => $recent['limit']]) }}</span></div>
    <div class="panel-bd">
      @if ($recent['count'] === 0)
        <span class="help">{{ __('No runs yet. The first one lands within a minute once the cron line is in place.') }}</span>
      @else
        <span class="beats" role="img" aria-label="{{ $recent['failed'] ? trans_choice(':name, last run: :failed failed|:name, last :count runs: :failed failed', $recent['count'], ['name' => $component->name, 'failed' => $recent['failed']]) : trans_choice(':name, last run: all ok|:name, last :count runs: all ok', $recent['count'], ['name' => $component->name]) }}">
          @foreach ($recent['beats'] as $beat)<span class="beat{{ $beat['tone'] !== 'ok' ? ' '.$beat['tone'] : '' }}" data-tip="{{ $beat['tip'] }}" tabindex="0"></span>@endforeach
          @for ($i = $recent['count']; $i < $recent['limit']; $i++)<span class="beat unknown" aria-hidden="true"></span>@endfor
        </span>
        <div class="beats-sum">{{ $recent['summary'] }}</div>
      @endif
    </div>
  </div>
@endif

{{-- Outside the component form on purpose: a <form> inside a <form> is invalid
     HTML, and the browser drops one of them. --}}
<dialog class="modal" id="service-dialog" aria-labelledby="service-dialog-title">
  <div class="panel">
    <div class="panel-hd"><h3 id="service-dialog-title">{{ __('New service') }}</h3></div>
    <div class="panel-bd">
      <div class="field">
        <label for="service-name">{{ __('Name') }}</label>
        <input id="service-name" type="text" maxlength="80" placeholder="{{ __('Shared hosting') }}">
        <span class="help">{{ __('What a customer would call it. You can rename it later under Services.') }}</span>
      </div>
      <label class="check"><input id="service-visible" type="checkbox" checked> {{ __('Show on the status page') }}</label>
      <span class="modal-err" id="service-error" role="alert"></span>
      <div class="modal-act">
        <button type="button" class="btn" id="service-save">{{ __('Add service') }}</button>
        <button type="button" class="btn ghost" id="service-cancel">{{ __('Cancel') }}</button>
      </div>
    </div>
  </div>
</dialog>

<script @nonce>
(function () {
  var CSRF = document.querySelector('meta[name=csrf-token]').content;

  function send(url, method) {
    return fetch(url, {
      method: method,
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF },
    });
  }

  // ---- group -----------------------------------------------------------
  var groupPicker = document.querySelector('[data-group-picker]');
  var groupField  = document.getElementById('component_group_id');

  function paintGroups() {
    groupPicker.querySelectorAll('.chip').forEach(function (chip) {
      chip.dataset.on = chip.dataset.value === (groupField.value || '') ? 'true' : 'false';
    });
  }

  if (groupPicker) {
    paintGroups();

    groupPicker.addEventListener('click', function (event) {
      var pick = event.target.closest('.pick');
      if (pick) {
        groupField.value = pick.closest('.chip').dataset.value;
        return paintGroups();
      }

      var drop = event.target.closest('[data-drop-service]');
      if (!drop) { return; }

      var chip = drop.closest('.chip');
      var name = chip.querySelector('.pick').textContent.trim();
      var count = Number(drop.dataset.count || 0);

      window.pharosConfirm({
        title: {{ \Illuminate\Support\Js::from(__('Delete the service :name?')) }}.replace(':name', name),
        body: count
          ? (count === 1 ? {{ \Illuminate\Support\Js::from(__('Its component and its uptime history are <strong>kept</strong>: it moves to the page without a heading. Only the grouping is lost.')) }} : {{ \Illuminate\Support\Js::from(__('Its :count components and their uptime history are <strong>kept</strong>: they move to the page without a heading. Only the grouping is lost.')) }}.replace(':count', count))
          : {{ \Illuminate\Support\Js::from(__('It has no components. Nothing else changes.')) }},
        action: {{ \Illuminate\Support\Js::from(__('Delete service')) }},
      }).then(function (agreed) {
        if (!agreed) { return; }

        send({{ \Illuminate\Support\Js::from(\App\Support\BrowserUrl::route('admin.groups', [])) }} + '/' + chip.dataset.value, 'DELETE').then(function (response) {
          if (!response.ok) { return; }

          if (groupField.value === chip.dataset.value) { groupField.value = ''; }
          chip.remove();
          paintGroups();
        });
      });
    });
  }

  // ---- new service dialog ----------------------------------------------
  var dialog = document.getElementById('service-dialog');
  var name   = document.getElementById('service-name');
  var error  = document.getElementById('service-error');
  var save   = document.getElementById('service-save');
  var select = groupPicker ? null : groupField;

  function fail(message) { error.textContent = message; error.style.display = 'block'; }

  document.querySelector('[data-new-service]').addEventListener('click', function () {
    error.style.display = 'none';
    name.value = '';
    dialog.showModal();
    name.focus();
  });

  document.getElementById('service-cancel').addEventListener('click', function () { dialog.close(); });

  name.addEventListener('keydown', function (event) {
    if (event.key === 'Enter') { event.preventDefault(); save.click(); }
  });

  save.addEventListener('click', function () {
    if (!name.value.trim()) { return fail({{ \Illuminate\Support\Js::from(__('Give the service a name.')) }}); }

    save.disabled = true;
    error.style.display = 'none';

    fetch({{ \Illuminate\Support\Js::from(\App\Support\BrowserUrl::route('admin.groups.store', [])) }}, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
      body: JSON.stringify({
        name: name.value.trim(),
        visible: document.getElementById('service-visible').checked ? 1 : 0,
        collapsed: 1,
      }),
    })
      .then(function (response) {
        return response.json().catch(function () { return null; }).then(function (body) {
          return { ok: response.ok, status: response.status, redirected: response.redirected, body: body };
        });
      }, function () {
        fail({{ \Illuminate\Support\Js::from(__('Could not reach the server. Check your connection and try again.')) }});
        return null;
      })
      .then(function (result) {
        if (!result) { return; }
        if (result.status === 419 || result.status === 401 || result.redirected) {
          return fail({{ \Illuminate\Support\Js::from(__('Your session has expired. Reload the page and sign in again before adding a service.')) }});
        }
        if (!result.ok) {
          // Laravel's 422 shape; anything else is unexpected and says so.
          var messages = result.body && result.body.errors && result.body.errors.name;
          return fail(messages ? messages[0] : {{ \Illuminate\Support\Js::from(__('Could not add the service (HTTP :status). Please try again.')) }}.replace(':status', result.status));
        }

        if (!result.body || !result.body.id || typeof result.body.name !== 'string') {
          return fail({{ \Illuminate\Support\Js::from(__('The server returned an unexpected response. Reload the page to check whether the service was added.')) }});
        }

        if (select) {
          select.add(new Option(result.body.name, result.body.id, true, true));
        } else {
          var chip = document.createElement('span');
          chip.className = 'chip';
          chip.dataset.value = String(result.body.id);
          chip.dataset.on = 'false';

          var pick = document.createElement('button');
          pick.type = 'button';
          pick.className = 'pick';
          pick.textContent = result.body.name;

          var drop = document.createElement('button');
          drop.type = 'button';
          drop.className = 'drop';
          drop.dataset.dropService = String(result.body.id);
          drop.dataset.count = '0';
          drop.setAttribute('aria-label', {{ \Illuminate\Support\Js::from(__('Delete the service :name')) }}.replace(':name', result.body.name));
          drop.innerHTML = '&times;';

          chip.append(pick, drop);
          groupPicker.insertBefore(chip, groupPicker.querySelector('.add'));
          groupField.value = String(result.body.id);
          paintGroups();
        }

        dialog.close();
      })
      .catch(function () { fail({{ \Illuminate\Support\Js::from(__('Could not display the new service. Reload the page to check whether it was added.')) }}); })
      .finally(function () { save.disabled = false; });
  });

  // ---- source: the fields of the chosen source only ---------------------
  var source = document.getElementById('source');
  function paintSource() {
    document.querySelectorAll('[data-show-for]').forEach(function (el) { el.hidden = el.dataset.showFor.split(' ').indexOf(source.value) < 0; });
    document.querySelectorAll('[data-hide-for]').forEach(function (el) { el.hidden = el.dataset.hideFor.split(' ').indexOf(source.value) > -1; });
  }
  source.addEventListener('change', paintSource);
  var kind = document.getElementById('check_type');
  function paintKind() {
    document.querySelectorAll('[data-kind-for]').forEach(function (el) { el.hidden = el.dataset.kindFor.split(' ').indexOf(kind.value) < 0; });
  }
  // The target in the shape of the chosen kind: a ping takes the host out of a URL, HTTP makes one again.
  function fitTarget() {
    var target = document.getElementById('check_target');
    var value = target.value.trim();
    if (kind.value === 'ping') {
      try { target.value = /^https?:/i.test(value) ? new URL(value).hostname.replace(/^\[|\]$/g, '') : value.replace(/^([^:]+):\d+$/, '$1'); } catch (e) { /* half a URL: leave it to its owner */ }
    }
    if (kind.value === 'http' && value !== '' && !/^https?:/i.test(value)) {
      target.value = 'https://' + (/:.*:/.test(value) && value[0] !== '[' ? '[' + value + ']' : value) + '/';
    }
    target.placeholder = kind.value === 'ping' ? {{ \Illuminate\Support\Js::from(__('db-01.example.net or 203.0.113.12')) }} : 'https://example.net/';
  }
  if (kind) { kind.addEventListener('change', function () { paintKind(); fitTarget(); }); }

  var useTcp = document.querySelector('[data-use-tcp]');
  if (useTcp) {
    useTcp.hidden = false;
    useTcp.addEventListener('click', function () {
      var target = document.getElementById('check_target');
      if (target.value.trim() !== '') { target.value = target.value.trim() + ':443'; }
      kind.value = 'tcp';
      kind.dispatchEvent(new Event('change'));
      target.focus();
    });
  }

  var copy = document.querySelector('[data-copy-agent]');
  if (copy && navigator.clipboard) {
    copy.addEventListener('click', function () {
      navigator.clipboard.writeText(document.getElementById('agent-line').textContent.trim()).then(function () {
        copy.textContent = {{ \Illuminate\Support\Js::from(__('Copied')) }};
      });
    });
  }

  // Unticking a container that is a component deletes that component: ask first, as Delete does.
  var picker = document.querySelector('[data-containers-form]');
  if (picker) {
    picker.addEventListener('submit', function (event) {
      if (picker.dataset.confirmed === 'yes') { return; }
      var dropped = Array.prototype.filter.call(picker.querySelectorAll('[data-was-ticked]'), function (box) { return !box.checked; });
      if (!dropped.length) { return; }
      event.preventDefault();
      var list = document.createElement('div');
      dropped.forEach(function (box, i) { list.append((i ? ', ' : ''), Object.assign(document.createElement('strong'), { textContent: box.value })); });
      window.pharosConfirm({
        title: {{ \Illuminate\Support\Js::from(__('Remove the unticked containers?')) }},
        body: {{ \Illuminate\Support\Js::from(__('These stop being components:')) }} + ' ' + list.innerHTML + '. ' + {{ \Illuminate\Support\Js::from(__('Their uptime history is deleted with them, and they disappear from the public page. This cannot be undone.')) }},
        action: {{ \Illuminate\Support\Js::from(__('Remove')) }},
      }).then(function (agreed) {
        if (!agreed) { return; }
        picker.dataset.confirmed = 'yes';
        picker.requestSubmit();
      });
    });
  }

  // ---- tags -------------------------------------------------------------
  var tagPicker = document.querySelector('[data-tag-picker]');
  var tags = document.getElementById('tags');

  function current() {
    return tags.value.split(',').map(function (t) { return t.trim(); }).filter(Boolean);
  }

  function paintTags() {
    var have = current().map(function (t) { return t.toLowerCase(); });
    tagPicker.querySelectorAll('.chip').forEach(function (chip) {
      chip.dataset.on = have.indexOf(chip.dataset.value.toLowerCase()) > -1 ? 'true' : 'false';
    });
  }

  if (tagPicker && tags) {
    paintTags();
    tags.addEventListener('input', paintTags);

    tagPicker.addEventListener('click', function (event) {
      var chip = event.target.closest('.chip');
      if (!chip) { return; }

      var tag = chip.dataset.value;

      if (event.target.closest('.pick')) {
        var list = current();
        var at = list.findIndex(function (t) { return t.toLowerCase() === tag.toLowerCase(); });

        if (at > -1) { list.splice(at, 1); } else { list.push(tag); }

        tags.value = list.join(', ');
        return paintTags();
      }

      if (!event.target.closest('[data-drop-tag]')) { return; }

      window.pharosConfirm({
        title: {{ \Illuminate\Support\Js::from(__('Remove the tag :tag?')) }}.replace(':tag', tag),
        body: {{ \Illuminate\Support\Js::from(__('It is taken off <strong>every component</strong> that carries it. Tags are only text on a component, so there is nothing else to delete, and nothing else changes.')) }},
        action: {{ \Illuminate\Support\Js::from(__('Remove everywhere')) }},
      }).then(function (agreed) {
        if (!agreed) { return; }

        send({{ \Illuminate\Support\Js::from(\App\Support\BrowserUrl::route('admin.components.tags.destroy', ['tag' => '__TAG__'])) }}.replace('__TAG__', encodeURIComponent(tag)), 'DELETE')
          .then(function (response) {
            if (!response.ok) { return; }

            var list = current().filter(function (t) { return t.toLowerCase() !== tag.toLowerCase(); });
            tags.value = list.join(', ');
            chip.remove();
            paintTags();
          });
      });
    });
  }
})();
</script>
@endsection
