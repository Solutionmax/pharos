@extends('layouts.admin')
@section('title', __('Components'))
@section('content')
@php
  $canEditPage = auth()->user()->canEditPage(app(\App\Services\PageContext::class)->id());
  $serverStrips = app(\App\Services\ServerStrip::class);
@endphp
@push('head-assets')
<link rel="stylesheet" href="{{ asset('assets/pharos-agent.css') }}?v={{ @filemtime(public_path('assets/pharos-agent.css')) }}">
@endpush
@include('partials.pagehead', [
  'title' => __('Components'),
  'sub' => __('The individual things a service is made of, and who keeps their status up to date'),
  'action' => $canEditPage ? ['url' => \App\Services\PageUrls::route('admin.components.create'), 'label' => __('Add a component')] : null,
])

@include('partials.page-context', [
  'contextTitle' => __('Components for'),
  'contextHelp' => __('Components and their checks belong only to this page. Switch page to manage another set.'),
])

@if ($summary['total'] > 0)
  <div class="op-kpis">
    <div class="op-kpi {{ $summary['down'] > 0 ? 'bad' : ($summary['degraded'] > 0 ? 'warn' : 'good') }}">
      <span class="k">{{ __('Right now') }}</span>
      <span class="v">{{ $summary['down'] > 0 ? __(':count down', ['count' => $summary['down']]) : ($summary['degraded'] > 0 ? __(':count degraded', ['count' => $summary['degraded']]) : __('All good')) }}</span>
      <span class="n">{{ trans_choice(':count component in total|:count components in total', $summary['total']) }}</span>
    </div>
    <div class="op-kpi">
      <span class="k">{{ __('Uptime') }}</span>
      <span class="v">{{ \App\Services\Uptime::format($summary['uptime']) }}</span>
      <span class="n">{{ __('Average over 90 days') }}</span>
    </div>
    {{-- Watched counts everything that is measured or reported; "13/47 checked" read like a failing score. --}}
    <div class="op-kpi">
      <span class="k">{{ __('Watched') }}</span>
      <span class="v">{{ $summary['checked'] + $summary['outside'] }}<span style="font-size:16px;color:var(--ink-3)">/{{ $summary['total'] }}</span></span>
      <span class="n">{{ __(':checked checked by Pharos, :outside reported from outside', ['checked' => $summary['checked'], 'outside' => $summary['outside']]) }}</span>
    </div>
    <div class="op-kpi">
      <span class="k">{{ __('Set by hand') }}</span>
      <span class="v">{{ $summary['byHand'] }}</span>
      <span class="n">{{ $summary['byHand'] > 0 ? __('Not measured: only a person changes them') : __('Every component is checked or reported') }}</span>
    </div>
  </div>
@endif

<section class="op-card" aria-labelledby="components-title">
  <header>
    <h3 id="components-title">{{ __('By service') }}</h3>
    {{-- Two windows sit side by side and they are not the same: the cells are
         30 days, the percentage is 90. Say so once. --}}
    @unless ($components->isEmpty())<span class="hint">{{ __('Cells cover 30 days · uptime is measured over 90') }}</span>@endunless
  </header>
  @if ($components->isEmpty())
    <div class="empty">
      @include('partials.icon', ['name' => 'empty', 'size' => 28])
      <p><b>{{ __('Nothing on the status page yet.') }}</b></p>
      <p>{{ __('Add a component and it appears for your customers straight away.') }}</p>
      @if ($canEditPage)<a class="btn" href="{{ \App\Services\PageUrls::route('admin.components.create') }}">{{ __('Add a component') }}</a>@endif
    </div>
  @else
    @foreach ($sections as $section)
      <div class="op-svc">
        <div class="op-svc-hd">
          <h4>{{ $section['group']?->name ?? __('Ungrouped') }}</h4>
          <span class="op-dim">{{ $section['components']->count() }} {{ \App\Services\Localization::plural('component', $section['components']->count()) }}@if ($section['group'] && ! $section['group']->getAttribute('visible')) · {{ __('hidden on the page') }} @endif</span>
          @if ($section['group'])
            @php $groupStatus = $section['group']->setRelation('components', $section['components'])->status(); @endphp
            <span class="op-pill st-{{ $groupStatus->tone() }}">{{ __($groupStatus->label() ?? '') }}</span>
          @endif
        </div>
        @foreach ($section['components'] as $component)
          @php
            $check = $component->check;
            $checked = $component->isChecked();
            $outside = $component->isSetFromOutside();
            $strip = $strips[$component->id];
            $badDays = collect($strip)->whereIn('tone', ['b', 'p', 'w'])->count();
            $agent = $component->serverAgent;
            $container = $component->container;
            $cells = match (true) {
              $agent !== null => $serverStrips->server($agent),
              $container?->agent !== null => $serverStrips->container($container, $container->agent),
              default => null,
            };
          @endphp
          <div class="op-row @if ($agent || $container) srv @endif @unless ($component->enabled) op-disabled @endunless">
            <span class="op-name">
              <strong>{{ $component->name }}</strong>
              <span>{{ $component->enabled ? ($component->description ?: __('No description')) : __('Disabled: not on the page') }}</span>
            </span>
            <span class="op-src">
              @if ($checked)
                <span class="op-src-tag auto"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>{{ __('Checked by Pharos · :type', ['type' => match ($check->type) { \App\Enums\CheckType::Heartbeat => 'heartbeat', \App\Enums\CheckType::Agent => 'agent', \App\Enums\CheckType::Container => 'Docker', default => strtoupper($check->type->value) }]) }}</span>
                @if ($agent)
                  <small>{{ $agent->reported_at ? __('Last report :ago', ['ago' => \App\Services\ServerStrip::ago($agent->reported_at)]) : __('No report yet') }}</small>
                @elseif ($container?->agent)
                  <small>{{ __('On :server', ['server' => $container->agent->component?->name]) }}@if ($container->agent->reported_at) · {{ \App\Services\ServerStrip::ago($container->agent->reported_at) }}@endif</small>
                @elseif ($canEditPage && ! $check->type->isPushed())<small>{{ \Illuminate\Support\Str::limit($check->target, 34) }}</small>@endif
              @elseif ($outside)
                <span class="op-src-tag ext">{{ __('Set from outside · :source', ['source' => ['kuma' => __('Uptime Kuma'), 'webhook' => 'API', 'upstream' => __('Upstream')][$component->source]]) }}</span>
                @if ($canEditPage && $component->reportedBy)<small>{{ __('via :name', ['name' => $component->reportedBy->name]) }}</small>@endif
              @else
                <span class="op-src-tag ext">{{ __('Set by hand') }}</span>
                <small>{{ __('not measured') }}</small>
              @endif
            </span>
            <span class="op-mini" role="img" tabindex="0" aria-label="{{ $badDays ? trans_choice(':name, last 30 days: :count day with a disruption|:name, last 30 days: :count days with a disruption', $badDays, ['name' => $component->name]) : __(':name, last 30 days: no disruptions', ['name' => $component->name]) }}">
              @foreach ($strip as $d)<i class="{{ $d['tone'] === 'ok' ? '' : $d['tone'] }}" data-tip="{{ \Carbon\Carbon::parse($d['day'])->translatedFormat('j M') }} · {{ ! $d['known'] ? __('not measured') : ($outside ? __(':pct, reported', ['pct' => number_format($d['pct'], 2).'%']) : number_format($d['pct'], 2).'%') }}"></i>@endforeach
            </span>
            <span class="op-pct">{{ $uptime[$component->id] === null && $component->isSetByHand() ? '' : \App\Services\Uptime::format($uptime[$component->id]) }}</span>
            <span class="op-status st-{{ $component->status->tone() }}">
              @if ($canEditPage)
                <form method="POST" action="{{ \App\Services\PageUrls::route('admin.components.status', $component) }}" data-autosubmit>
                  @csrf @method('PUT')
                  <label class="sr-only" for="status-{{ $component->id }}">{{ __('Status of :name', ['name' => $component->name]) }}</label>
                  <select id="status-{{ $component->id }}" name="status">
                    @foreach (\App\Enums\ComponentStatus::cases() as $case)
                      <option value="{{ $case->value }}" @selected($component->status === $case)>{{ __($case->label() ?? '') }}</option>
                    @endforeach
                  </select>
                  <button class="btn ghost op-sm" type="submit">{{ __('Set') }}</button>
                </form>
                <span class="rowacts">
                  <a href="{{ \App\Services\PageUrls::route('admin.components.edit', $component) }}">{{ __('Edit') }}</a>
                  <form method="POST" action="{{ \App\Services\PageUrls::route('admin.components.destroy', $component) }}"
                        data-confirm-title="{{ __('Delete :name?', ['name' => $component->name]) }}"
                        @php $ticked = $agent ? $agent->containers->whereNotNull('component_id')->count() : 0; @endphp
                        data-confirm="{{ __('Its <strong>:uptime uptime history</strong> is deleted with it, and it disappears from the public page.', ['uptime' => \App\Services\Uptime::format($uptime[$component->id])]) }} @if ($agent){{ __('The agent key stops working.') }} @endif @if ($ticked){{ trans_choice('Its container component goes too.|Its :count container components go too.', $ticked) }} @endif{{ __('This cannot be undone.') }}"
                        data-confirm-action="{{ __('Delete component') }}">
                    @csrf @method('DELETE')
                    <button type="submit">{{ __('Delete') }}</button>
                  </form>
                </span>
              @else
                <span class="op-pill st-{{ $component->status->tone() }}">{{ __($component->status->label() ?? '') }}</span>
              @endif
            </span>
            @if ($cells !== null)
              @include('admin.partials.server-strip', ['cells' => $cells, 'docker' => $container !== null])
            @elseif ($agent)
              <p class="mxwait">{{ __('No numbers yet. Run the line under Edit on the server; the first report shows here within a minute.') }}</p>
            @endif
          </div>
        @endforeach
      </div>
    @endforeach
  @endif
</section>

<script @nonce defer src="{{ asset('assets/pharos-ops.js') }}?v=0.7.0"></script>
@endsection
