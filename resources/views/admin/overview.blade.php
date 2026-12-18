@extends('layouts.admin')
@section('title', __('Overview'))
@section('content')
@php
  use App\Enums\ComponentStatus;
  use App\Models\Component;
  use App\Services\PageOverview;
  use App\Services\PageUrls;
  use App\Services\Uptime;

  $palette = ['ok' => 'green', 'w' => 'amber', 'p' => 'orange', 'b' => 'red', 'm' => 'blue'];
  $components = $data['components'];
  $total = $components->count();
  $worst = $data['worst'];
  $tone = $palette[$worst->tone()];
  $open = $data['open'];
  $incident = $open->first();
  $published = $page->is_published && ! $page->archived_at;
  $host = parse_url($page->publicUrl(), PHP_URL_HOST) ?: $page->publicUrl();

  // The lamps beside the headline: the components in the order of the Services card, and the ones that are not well.
  $manyLamps = 30;
  $namedUnwell = 3;
  $unwell = collect($data['services'])->flatMap(fn (array $section) => array_column($section['rows'], 'component'))
      ->filter(fn (Component $c) => $c->status !== ComponentStatus::Operational)->values();

  // Sparkline of the page wide daily uptime; a day without data draws as the day before it.
  $sparkValues = [];
  $previous = 100.0;
  foreach ($data['days'] as $day) {
      $previous = $day['known'] ? $day['pct'] : $previous;
      $sparkValues[] = $previous;
  }
  $sparkMin = min([...$sparkValues, 99.5]);
  $sparkPath = '';
  foreach ($sparkValues as $i => $value) {
      $x = $i * (220 / max(count($sparkValues) - 1, 1));
      $y = 32 - ($value - $sparkMin) / max(100 - $sparkMin, 0.0001) * 28;
      $sparkPath .= ($i ? 'L' : 'M').number_format($x, 1, '.', '').' '.number_format($y, 1, '.', '').' ';
  }
  // No uptime yet (a new page): a flat baseline, so the path still starts with a moveto.
  $sparkPath = $sparkPath !== '' ? $sparkPath : 'M0 32 L220 32 ';
  $cellTip = fn (array $day, bool $reported = false) => $day['known'] ? Uptime::format($day['pct']).' up'.($reported ? ', reported' : '') : 'Not measured';
  $sourceChip = fn (Component $c) => $c->isSetFromOutside() ? ['webhook' => 'api'][$c->source] ?? $c->source : null;
  $cellDay = fn (array $day) => \Illuminate\Support\Carbon::parse($day['day'])->translatedFormat('j M Y');
  $good = collect($health)->where('state', 'good')->count();
@endphp

@include('partials.pagehead', [
  'crumbs' => ['Overview'],
  'title' => __('Overview'),
  'sub' => __('Everything on this page at a glance'),
  'actions' => array_values(array_filter([
      $canEdit ? ['url' => PageUrls::route('admin.incidents.create'), 'label' => __('Report an incident'), 'ghost' => true] : null,
      $published ? ['url' => $page->publicUrl(), 'label' => __('View status page'), 'external' => true] : null,
  ])),
])

<div id="ov" class="ov" data-tips>
  @if ($readiness)
    <section class="ov-card ov-ready" aria-labelledby="ov-ready-title">
      <header><h3 id="ov-ready-title">{{ __('Get this page ready') }}</h3>
        @php $registered = (int) (($registration['status'] ?? null) === 'registered'); @endphp
        <span class="hint">{{ __($registration && ! $registered ? ':done of :total done, 1 optional' : ':done of :total done', ['done' => collect($readiness)->where('done', true)->count() + $registered, 'total' => count($readiness) + $registered]) }}</span>
        @push('deferred-forms')
          <form id="ov-ready-dismiss" method="POST" action="{{ route('admin.notes.dismiss', 'overview.ready.'.$page->id) }}" hidden>@csrf</form>
        @endpush
        <button type="submit" form="ov-ready-dismiss" class="callout-x" aria-label="{{ __('Hide this checklist') }}" title="{{ __('Hide this checklist') }}">{{ __('×') }}</button></header>
      <div class="bd">
        <ol class="ov-steps">
          @foreach ($readiness as $step)
            <li class="{{ $step['done'] ? 'done' : '' }}">
              <div>
                <h4>{{ __($step['label']) }} @if ($step['done'])<span class="sr-only">{{ __('(done)') }}</span>@endif</h4>
                <p>{{ __($step['detail']) }}</p>
              </div>
              @if (! $step['done'] && $step['url'])
                <a class="btn ghost" href="{{ $step['url'] }}">{{ __($step['action']) }}</a>
              @elseif (! $step['done'])
                <span class="sub">{{ __('Ask an administrator') }}</span>
              @endif
            </li>
          @endforeach
          @includeWhen($registration, 'partials.registration-step')
        </ol>
      </div>
    </section>
  @elseif ($registration && $registration['status'] === 'none')
    <x-note :id="App\Services\Registration::NOTE"><p><b>{{ __('Hear about security updates by email.') }}</b> {{ __('Register this install and we write to you when one is out. You can skip this: Pharos works the same without it. Close this note and it stays away.') }} <a href="{{ route('admin.settings', ['tab' => 'general']) }}#registration">{{ __('Register') }}</a></p></x-note>
  @endif

  <section class="ov-hero" style="--st:var(--{{ $tone }});--st-soft:var(--{{ $tone }}-soft);--st-ink:var(--{{ $tone }}-ink)" aria-labelledby="ov-state-title">
    <div>
      <span class="ov-state"><span class="ov-pulse" aria-hidden="true"></span>{{ $published ? __('Live on the status page') : __('Draft, not public yet') }}</span>
      <h2 id="ov-state-title">
        @if ($total === 0) {{ __('No components yet') }}
        @elseif ($worst === ComponentStatus::Operational) {{ __('All systems operational') }}
        @else {{ __($worst->label() ?? '') }}
        @endif
      </h2>
      <p>
        @if ($total === 0)
          {{ __('Add components to show visitors how your services are doing.') }}
        @elseif ($worst === ComponentStatus::Operational)
          {{ __('Visitors see a green page.') }}
        @else
          {{ __('Affected: :names.', ['names' => $data['affected']->pluck('name')->take(4)->implode(', ').($data['affected']->count() > 4 ? ' '.__('and :count more', ['count' => $data['affected']->count() - 4]) : '')]) }}
          {{ __(':up of :total components are fully operational.', ['up' => $data['operational'], 'total' => $total]) }}
        @endif
      </p>
      <div class="ov-meta">
        @if ($incident)
          <span>{{ __('Incident') }} <b>{{ $incident->name }}</b></span>
          <span>{{ __('Status') }} <b>{{ __($incident->status->label() ?? '') }}</b></span>
          <span>{{ __('Started') }} <b>{{ $incident->occurred_at?->diffForHumans() }}</b></span>
        @else
          <span>{{ __('No open incidents') }}</span>
        @endif
        <span>{{ __('Public page') }} <b>{{ $host }}</b></span>
      </div>
    </div>
    @if ($total > 0)
      <div class="ov-fleet">
        <span class="ov-fl-cap">{{ __('Components') }}
          <b><span aria-hidden="true">{{ $data['operational'] }}/{{ $total }}</span><span class="sr-only">{{ __(':up of :total operational', ['up' => $data['operational'], 'total' => $total]) }}</span></b></span>
        <div class="ov-lamps{{ $total > $manyLamps ? ' many' : '' }}">
          @foreach ($data['services'] as $section)
            <span class="g" role="group" aria-label="{{ $section['name'] }}">
              @foreach ($section['rows'] as $row)
                @php
                  $c = $row['component'];
                  $lampLabel = __($c->status->label() ?? '');
                  $lampClass = 's-'.$c->status->tone().($c->status === ComponentStatus::Operational ? '' : ' bad');
                @endphp
                @if ($canEdit)
                  <a class="{{ $lampClass }}" href="{{ PageUrls::route('admin.components.edit', $c) }}" data-tip-title="{{ $c->name }}" data-tip="{{ $section['name'] }} · {{ $lampLabel }}" aria-label="{{ $c->name }}, {{ $lampLabel }}"></a>
                @else
                  <span class="{{ $lampClass }}" role="img" data-tip-title="{{ $c->name }}" data-tip="{{ $section['name'] }} · {{ $lampLabel }}" aria-label="{{ $c->name }}, {{ $lampLabel }}"></span>
                @endif
              @endforeach
            </span>
          @endforeach
        </div>
        @if ($unwell->isNotEmpty())
          <ul class="ov-fl-bad">
            @foreach ($unwell->take($namedUnwell) as $c)
              <li>
                @if ($canEdit)
                  <a href="{{ PageUrls::route('admin.components.edit', $c) }}"><i class="s-{{ $c->status->tone() }}" aria-hidden="true"></i>{{ $c->name }} <span>{{ __($c->status->label() ?? '') }}</span></a>
                @else
                  <span class="n"><i class="s-{{ $c->status->tone() }}" aria-hidden="true"></i>{{ $c->name }} <span>{{ __($c->status->label() ?? '') }}</span></span>
                @endif
              </li>
            @endforeach
            @if ($unwell->count() > $namedUnwell)
              <li class="more">{{ __('and :count more', ['count' => $unwell->count() - $namedUnwell]) }}</li>
            @endif
          </ul>
        @endif
      </div>
    @endif
  </section>

  <div class="ov-kpis">
    <div class="ov-kpi">
      <span class="k">{{ __('Uptime, 90 days') }}</span>
      <span class="v">{{ Uptime::format($data['uptime']) }}</span>
      <span class="n">{{ __('All components, averaged per component') }}</span>
      <svg width="100%" height="34" viewBox="0 0 220 34" preserveAspectRatio="none" aria-hidden="true">
        <path d="{{ $sparkPath }}L220 34 L0 34Z" fill="var(--brand-soft)"/>
        <path d="{{ $sparkPath }}" fill="none" stroke="var(--brand)" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>
      </svg>
    </div>
    <div class="ov-kpi">
      <span class="k">{{ __('Open incidents') }}</span>
      <span class="v" style="color:var(--{{ $open->isEmpty() ? 'green' : 'orange' }}-ink)">{{ $open->isEmpty() ? __('None') : $open->count() }}</span>
      <span class="n">
        @if ($incident)
          {{ trans_choice(':status, :count update posted|:status, :count updates posted', $incident->updates->count(), ['status' => __($incident->status->label() ?? '')]) }}
        @else
          {{ __('Nothing needs attention') }}
        @endif
      </span>
    </div>
    <div class="ov-kpi">
      <span class="k">{{ __('Last 30 days') }}</span>
      <span class="v">{{ $data['incidents30'] }} <small>{{ \App\Services\Localization::plural('incident', $data['incidents30']) }}</small></span>
      <span class="n">{{ __('Typical time to resolve') }} <b>{{ PageOverview::duration($data['mttr']) }}</b></span>
    </div>
    <div class="ov-kpi">
      <span class="k">{{ __('Subscribers') }}</span>
      <span class="v">{{ $data['subscribers'] }}</span>
      <span class="n"><span class="ov-onoff {{ $data['subscriptions'] ? 'on' : 'off' }}">{{ $data['subscriptions'] ? __('On') : __('Off') }}</span>
        {{ $data['subscriptions'] ? __('Visitors can subscribe') : __('Sign up is switched off') }}</span>
    </div>
  </div>

  <div class="ov-grid">
    <div class="ov-col">
      <section class="ov-card" aria-labelledby="ov-availability">
        <header><h3 id="ov-availability">{{ __('Availability') }}</h3><span class="hint">{{ __('Whole page, last 90 days, hover a day') }}</span></header>
        <div class="bd">
          <div class="ov-days" role="img" aria-label="{{ __('Daily availability over the last 90 days, :pct overall', ['pct' => Uptime::format($data['uptime'])]) }}">
            @foreach ($data['days'] as $day)
              <i class="s-{{ $day['tone'] === 'unknown' ? 'n' : $day['tone'] }}" data-tip-title="{{ $cellDay($day) }}" data-tip="{{ $cellTip($day) }}"></i>
            @endforeach
          </div>
          <div class="ov-axis" aria-hidden="true"><span>{{ __('90 days ago') }}</span><span>60</span><span>30</span><span>{{ __('Today') }}</span></div>
          <div class="ov-legend">
            <span><i class="s-ok"></i>{{ __('Fully up') }}</span>
            @foreach (\App\Services\StatusTimeline::dayToneLabels() as $legendTone => $legendLabel)<span><i class="s-{{ $legendTone }}"></i>{{ $legendLabel }}</span>@endforeach
            <span><i class="s-n"></i>{{ __('Not measured') }}</span>
          </div>
        </div>
      </section>

      <section class="ov-card" aria-labelledby="ov-services">
        <header><h3 id="ov-services">{{ __('Services') }}</h3><span class="hint">{{ __('30 days, uptime: measured by Pharos or reported from outside') }}</span></header>
        <div class="bd">
          @forelse ($data['services'] as $section)
            <div class="ov-grp">{{ $section['name'] }}</div>
            @foreach ($section['rows'] as $row)
              @php($c = $row['component'])
              <div class="ov-row{{ $c->status === ComponentStatus::Operational ? '' : ' bad' }}">
                <span class="ov-name">
                  <span class="ov-dot s-{{ $c->status->tone() }}" role="img" aria-label="{{ __($c->status->label() ?? '') }}"></span>
                  @if ($canEdit)
                    <a href="{{ PageUrls::route('admin.components.edit', $c) }}"><strong>{{ $c->name }}</strong></a>
                  @else
                    <strong>{{ $c->name }}</strong>
                  @endif
                  <span class="ov-src">{{ $sourceChip($c) ? __(':source, reported', ['source' => $sourceChip($c)]) : ($c->check?->type?->value ?? $c->source) }}</span>
                  @unless ($c->status === ComponentStatus::Operational)<span class="ov-lbl">{{ __($c->status->label() ?? '') }}</span>@endunless
                </span>
                <span class="ov-mini" aria-hidden="true">
                  @foreach ($row['days'] as $day)
                    <i class="s-{{ $day['tone'] === 'unknown' ? 'n' : $day['tone'] }}" data-tip-title="{{ $cellDay($day) }}" data-tip="{{ $cellTip($day, $c->isSetFromOutside()) }}"></i>
                  @endforeach
                </span>
                <span class="ov-pct">{{ $row['uptime'] === null ? 'no data' : Uptime::format($row['uptime']) }}</span>
              </div>
            @endforeach
          @empty
            <p class="sub">{{ __('No components on this page yet.') }}</p>
          @endforelse
        </div>
      </section>
    </div>

    <div class="ov-col">
      <section class="ov-card" aria-labelledby="ov-incident">
        <header><h3 id="ov-incident">{{ $incident ? __('Open incident') : __('Incidents') }}</h3>
          <a class="hint link" href="{{ PageUrls::route('admin.incidents') }}">{{ __('All incidents') }}</a></header>
        <div class="bd">
          @if ($incident)
            <div class="ov-inc">
              <div class="ov-pills">
                <span class="ov-pill st">{{ __($incident->status->label() ?? '') }}</span>
                @if ($incident->impact)<span class="ov-pill">{{ __($incident->impact->label().' impact') }}</span>@endif
                @foreach ($incident->components->take(4) as $affected)<span class="ov-pill">{{ $affected->name }}</span>@endforeach
              </div>
              <h4>
                @if ($canEdit)<a href="{{ PageUrls::route('admin.incidents.update-form', $incident) }}">{{ $incident->name }}</a>@else{{ $incident->name }}@endif
              </h4>
              <ol class="ov-tl">
                @foreach ($incident->updates->take(4) as $update)
                  <li>
                    <div class="t"><b>{{ __($update->status?->label() ?? '') }}</b>{{ $update->created_at?->format('H:i') }}, {{ $update->created_at?->diffForHumans() }}</div>
                    <p>{{ \Illuminate\Support\Str::limit(strip_tags((string) $update->message), 220) }}</p>
                  </li>
                @endforeach
              </ol>
              @if ($open->count() > 1)
                <p class="sub" style="margin-top:12px">{{ trans_choice(':count more open incident.|:count more open incidents.', $open->count() - 1) }}</p>
              @endif
            </div>
          @else
            <p class="sub">{{ __('Nothing open.') }}</p>
          @endif
          @if ($data['lastResolved'])
            <div class="ov-past">
              <span class="ov-dot s-ok" aria-hidden="true"></span>
              <span>{{ $data['lastResolved']->name }}</span>
              <span class="ok">{{ __('Resolved :time', ['time' => $data['lastResolved']->resolved_at?->diffForHumans()]) }}</span>
            </div>
          @endif
        </div>
      </section>

      <section class="ov-card" aria-labelledby="ov-health">
        <header><h3 id="ov-health">{{ __('Page health') }}</h3><span class="hint">{{ __(':good of :total in order', ['good' => $good, 'total' => count($health)]) }}</span></header>
        <div class="bd">
          <ul class="ov-health">
            @foreach ($health as $check)
              <li data-health="{{ $check['key'] }}">
                <span class="ic {{ $check['state'] }}" aria-hidden="true">{{ ['good' => '✓', 'warn' => '!', 'off' => '○'][$check['state']] }}</span>
                <span>
                  <span class="t">{{ __($check['label']) }} <span class="sr-only">{{ ['good' => __('in order'), 'warn' => __('needs attention'), 'off' => __('not in use')][$check['state']] }}</span></span>
                  <span class="d">{{ __($check['detail']) }}</span>
                </span>
                @if ($check['url'])
                  <a href="{{ $check['url'] }}" @if ($check['external'] ?? false) target="_blank" rel="noopener" @endif>{{ __($check['action']) }}</a>
                @else
                  <span></span>
                @endif
              </li>
            @endforeach
          </ul>
        </div>
      </section>
    </div>
  </div>
</div>
@endsection
