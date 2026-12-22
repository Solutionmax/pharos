@extends('layouts.admin')
@section('title', __('Scheduled maintenance'))
@section('content')
@include('partials.pagehead', [
  'title' => __('Scheduled maintenance'),
  'sub' => __('Planned work: announced ahead, shown on the status page, components set and restored for you'),
  'action' => $canEditPage ? ['url' => \App\Services\PageUrls::route('admin.maintenance.create'), 'label' => __('Schedule maintenance')] : null,
])

@include('partials.page-context', [
  'contextTitle' => __('Maintenance for'),
  'contextHelp' => __('Windows scheduled here appear only on this page and are announced only to its subscribers and destinations.'),
])

@error('maintenance')<div class="errors">{{ __($message) }}</div>@enderror

<section class="op-section" aria-labelledby="maint-open">
  <div class="op-section-hd"><h2 id="maint-open">{{ __('Coming up and under way') }}</h2><span class="hint">{{ $open->count() }} {{ \App\Services\Localization::plural('window', $open->count()) }}</span></div>
  @forelse ($open as $maintenance)
    @php
      $state = $maintenance->state();
      $after = $then[$maintenance->id];
      $left = $skipped[$maintenance->maintenance_series_id] ?? collect();
      $day = $maintenance->starts_at->translatedFormat('D j M');
    @endphp
    <article class="op-inc op-maint {{ $state === 'in_progress' ? 'is-live' : '' }}">
      <header class="op-inc-hd">
        <div class="op-inc-title">
          <div class="op-pills">
            <span class="op-pill st-m">{{ __($maintenance->stateLabel()) }}</span>
            <span class="op-pill">{{ $state === 'in_progress' ? __('Ends :time', ['time' => $maintenance->ends_at->diffForHumans()]) : __('Starts :time', ['time' => $maintenance->starts_at->diffForHumans()]) }}</span>
            @if ($after !== [])<span class="op-pill">@include('partials.icon', ['name' => 'repeat', 'size' => 11, 'stroke' => 2.2]){{ __($maintenance->series->label()) }}</span>@endif
          </div>
          <h3>{{ $maintenance->title }}</h3>
          <p class="op-when">
            <time datetime="{{ $maintenance->starts_at->toIso8601String() }}">{{ $maintenance->starts_at->translatedFormat('D j M, H:i') }}</time>
            <span aria-hidden="true">→</span>
            <time datetime="{{ $maintenance->ends_at->toIso8601String() }}">{{ $maintenance->ends_at->isSameDay($maintenance->starts_at) ? $maintenance->ends_at->format('H:i') : $maintenance->ends_at->translatedFormat('D j M, H:i') }}</time>
            <span class="op-dim">{{ \App\Services\Clock::offsetLabel() }}</span>
          </p>
        </div>
        @if ($canEditPage)
          <div class="op-acts">
            <a class="btn ghost op-sm" href="{{ \App\Services\PageUrls::route('admin.maintenance.edit', $maintenance) }}">{{ __('Edit') }}</a>
            @if ($after !== [] && $state === 'scheduled')
            <form method="POST" action="{{ \App\Services\PageUrls::route('admin.maintenance.cancel', $maintenance) }}"
                  data-confirm-title="{{ __('Skip :date?', ['date' => $day]) }}"
                  data-confirm="{{ __('Nothing starts or is announced for this window. The next one is :date.', ['date' => $after[0]['start']->translatedFormat('D j M, H:i')]) }} {{ __('Destinations that were told about it hear that it is cancelled.') }}"
                  data-confirm-action="{{ __('Skip this one') }}">
              @csrf
              <button class="btn ghost op-sm" type="submit">{{ __('Skip this one') }}</button>
            </form>
            @else
            <form method="POST" action="{{ \App\Services\PageUrls::route('admin.maintenance.cancel', $maintenance) }}"
                  data-confirm-title="{{ __('Cancel :name?', ['name' => $maintenance->title]) }}"
                  data-confirm="{{ $state === 'in_progress' ? __('The window stops now and the affected components go back to how they were.') : __('Nothing will be started or announced for this window.') }} {{ __('Destinations that were told about it hear that it is cancelled.') }}"
                  data-confirm-action="{{ __('Cancel maintenance') }}">
              @csrf
              <button class="btn ghost op-sm" type="submit">{{ __('Cancel') }}</button>
            </form>
            @endif
            @if ($after !== [])
            <form method="POST" action="{{ \App\Services\PageUrls::route('admin.maintenance.stop', $maintenance) }}"
                  data-confirm-title="{{ __('Stop repeating :name?', ['name' => $maintenance->title]) }}"
                  data-confirm="{{ __(':date still runs. Nothing is planned after it. The windows that were done stay in the history.', ['date' => $day]) }}"
                  data-confirm-action="{{ __('Stop repeating') }}">
              @csrf
              <button class="btn ghost op-sm" type="submit">{{ __('Stop repeating') }}</button>
            </form>
            @endif
          </div>
        @endif
      </header>
      @if ($maintenance->message || $after !== [] || $left->isNotEmpty())
      <div class="op-inc-msg md">
        @if ($maintenance->message){!! \Illuminate\Support\Str::markdown($maintenance->message, \App\Services\MailTemplates::MARKDOWN) !!}@endif
        @if ($after !== [] || $left->isNotEmpty())
        <div class="mr-then">
          @foreach ($left as $gone)
            <s><b>{{ $gone['start']->translatedFormat('D j M') }}</b></s><span>{{ __('skipped') }}</span>
            @if ($canEditPage)
            <form method="POST" action="{{ \App\Services\PageUrls::route('admin.maintenance.put-back', $maintenance) }}">
              @csrf
              <input type="hidden" name="date" value="{{ $gone['date'] }}">
              <button class="linkbtn" type="submit">{{ __('Put it back') }}</button>
            </form>
            @endif
          @endforeach
          @if ($after !== [])<span>{{ __('Then, on these days') }}</span>@endif
          @foreach (array_slice($after, 0, 3) as $slot)<b>{{ $slot['start']->translatedFormat('j M') }}</b>@endforeach
          @if (count($after) > 3 && $left->isEmpty())
            <span>{{ match ($maintenance->series->label()) {
              'Every week' => __('and every :day after that', ['day' => $after[0]['start']->translatedFormat('l')]),
              'Every 2 weeks' => __('and every 2 weeks after that'),
              'Every 4 weeks' => __('and every 4 weeks after that'),
              default => __('and every month after that'),
            } }}</span>
          @endif
        </div>
        @endif
      </div>
      @endif
      <footer class="op-inc-ft">
        <span class="op-chips">
          @forelse ($maintenance->components as $component)
            <span class="op-chip">{{ $component->name }}</span>
          @empty
            <span class="op-dim">{{ __('No components are changed') }}</span>
          @endforelse
        </span>
        <span class="op-dim">
          @if ($maintenance->announced_at)
            {{ __('Announced :time', ['time' => $maintenance->announced_at->translatedFormat('j M H:i')]) }}
          @elseif ($maintenance->announce_minutes > 0)
            {{ __('Announces :lead', ['lead' => __(\App\Models\Maintenance::LEAD_TIMES[$maintenance->announce_minutes] ?? '')]) }}
          @else
            {{ __('Not announced') }}
          @endif
        </span>
      </footer>
    </article>
  @empty
    <div class="op-empty">
      @include('partials.icon', ['name' => 'empty', 'size' => 28])
      <b>{{ __('Nothing planned.') }}</b>
      <span>{{ __('Schedule a window and Pharos announces it, marks the components as under maintenance while it runs, and puts them back afterwards.') }}</span>
    </div>
  @endforelse
</section>

<section class="op-card" aria-labelledby="maint-past">
  <header><h3 id="maint-past">{{ __('History') }}</h3><span class="hint">{{ __('Completed and cancelled') }}</span></header>
  @if ($past->isEmpty())
    <div class="bd"><p class="op-dim">{{ __('No past maintenance yet.') }}</p></div>
  @else
    <div class="scroll"><table class="op-table">
      <thead><tr><th>{{ __('Maintenance') }}</th><th>{{ __('When') }}</th><th class="hide-sm">{{ __('Components') }}</th><th>{{ __('Outcome') }}</th></tr></thead>
      <tbody>
      @foreach ($past as $maintenance)
        <tr>
          <td><b>{{ $maintenance->title }}</b></td>
          <td class="num">{{ $maintenance->starts_at->translatedFormat('j M Y H:i') }}</td>
          <td class="hide-sm">{{ $maintenance->components->pluck('name')->join(', ') ?: __('None') }}</td>
          <td><span class="ix-state {{ $maintenance->cancelled_at ? 'off' : 'ok' }}">{{ __($maintenance->stateLabel()) }}</span></td>
        </tr>
      @endforeach
      </tbody>
    </table></div>
    @if ($past->hasPages())<div class="bd">{{ $past->links('vendor.pagination.pharos', ['previousLabel' => __('Newer'), 'nextLabel' => __('Older')]) }}</div>@endif
  @endif
</section>
@endsection
