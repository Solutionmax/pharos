{{-- Planned work in the log: pinned while it is still to come, live while it runs, and once it is over
     kept on its own day like a resolved incident. Today sits on its strip. --}}
@php
  $strip = \App\Services\StatusTimeline::maintenanceStrip($maintenance, $now);
  $isLive = $strip['live'];
  $isDone = $strip['done'];
  $daysToGo = \App\Services\StatusTimeline::daysUntil($maintenance->starts_at, $now);
  $ends = $maintenance->ends_at->isSameDay($maintenance->starts_at) ? $maintenance->ends_at->format('H:i') : $maintenance->ends_at->translatedFormat('j M H:i');
  $start = $maintenance->starts_at;
  $ended = $maintenance->endedAt();
  // Over midnight the times carry their date, as in a long incident.
  $longRun = $isDone && ! $ended->isSameDay($start);
  $clock = fn ($time) => $longRun ? $time->translatedFormat('j M H:i') : $time->format('H:i');
  // "Started" at the left edge only once now has moved far enough along not to sit on it.
  $roomForStart = $isLive && $strip['now'] >= 0.3;
@endphp
<article id="maintenance-{{ $maintenance->id }}" class="entry is-m {{ $isDone ? 'done' : ($isLive ? 'live' : 'pin') }}" data-day="{{ $start->format('Y-m-d') }}"
         data-live-key="maintenance-{{ $maintenance->id }}" data-live-value="{{ $isDone ? 'done' : ($isLive ? 'on' : 'planned') }}:{{ $maintenance->updated_at?->timestamp }}">
  <i class="node">@if ($isDone)<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 12.5 4 4 8-9"/></svg>@endif</i>
  @if ($isDone)
    <div class="date"><b>{{ $start->format('d') }}</b><span class="label">{{ $start->translatedFormat('M') }}<br>{{ $start->translatedFormat('D') }}</span></div>
  @else
    <div class="date when">
      @if ($isLive)
        <b>{{ __('Now') }}</b><span class="label">{{ __('Live') }}</span>
      @else
        <b>{{ $daysToGo }}</b><span class="label">{{ $daysToGo === 1 ? __('day to go') : __('days to go') }}<br>{{ __('Pinned') }}</span>
      @endif
    </div>
  @endif
  <div class="card">
    <header>
      <h3>{{ $maintenance->title }}</h3>
      <span class="meta">
        @if ($isDone)
          {{ __('Maintenance') }} · {{ $strip['lasted'] }} · <b class="ok">{{ __('Completed') }}</b>
        @elseif ($isLive)
          <b>{{ __('Maintenance in progress') }} · {{ __('until :time', ['time' => $ends]) }} · <span class="when">{{ $strip['left'] }}</span></b>
        @else
          @if ($maintenance->repeats())<span class="again">@include('partials.icon', ['name' => 'repeat', 'size' => 11, 'stroke' => 2.2]){{ __($maintenance->series->publicLabel()) }}</span>@else{{ __('Scheduled maintenance') }}@endif · <time datetime="{{ $start->toIso8601String() }}">{{ __(':start to :end', ['start' => $start->translatedFormat('D j M, H:i'), 'end' => $ends]) }}</time>
        @endif
      </span>
    </header>
    @if ($maintenance->components->isNotEmpty())
      <p class="aff">{{ $isDone ? __('Affected') : __('Affects') }} {{ $maintenance->components->pluck('name')->join(', ', __(' and ')) }}</p>
    @endif
    @if ($isDone)
      <div class="strip noted">
        <span>{{ $strip['from'] }}</span>
        <div class="bar">
          <i class="seg ph0" style="left:0;width:100%"></i>
          <i class="dot" style="left:0"></i>
          <i class="dot done cur" style="left:100%"></i>
          <span class="at start" style="left:0">{{ __('Started') }}</span>
          <span class="at done" style="left:100%">{{ __('Completed') }}</span>
          <span class="under" style="left:50%">{{ __(':duration maintenance', ['duration' => $strip['lasted']]) }}</span>
        </div>
        <span>{{ $strip['to'] }}</span>
      </div>
    @else
      <div class="strip when{{ $isLive ? ' noted' : '' }}">
        <span>{{ $strip['from'] }}</span>
        <div class="bar">
          <i class="seg ph0" style="left:0;width:{{ $strip['now'] * 100 }}%"></i>
          <i class="seg todo" style="left:{{ $strip['now'] * 100 }}%;width:{{ (1 - $strip['now']) * 100 }}%"></i>
          <i class="goal"></i>
          <i class="dot" style="left:0"></i>
          <i class="dot cur beat" style="left:{{ $strip['now'] * 100 }}%"></i>
          @if ($roomForStart)<span class="at start" style="left:0">{{ __('Started') }}</span>@endif
          <span class="at" style="left:{{ $strip['now'] * 100 }}%">{{ $isLive ? __('Now') : __('Today') }}</span>
          @if ($isLive)<span class="under" style="left:{{ $strip['now'] * 100 }}%">{{ $strip['left'] }}</span>@endif
        </div>
        <span>{{ $strip['to'] }}</span>
      </div>
    @endif
    @if ($isDone || $maintenance->message)
      <ol class="msgs{{ $longRun ? ' long' : '' }}">
        @if ($isDone)
          <li class="done">
            <strong>{{ __('Completed') }}</strong>
            <time>{{ $clock($ended) }}</time>
            <div class="md"><p>{{ __('The maintenance is over.') }}</p></div>
          </li>
        @endif
        @if ($maintenance->message)
          <li>
            <strong>{{ $isDone ? __('Started') : __($maintenance->stateLabel()) }}</strong>
            <time>{{ $isLive || $isDone ? $clock($start) : ($maintenance->created_at ?? $start)->translatedFormat('j M') }}</time>
            <div class="md">{!! \Illuminate\Support\Str::markdown($maintenance->message, \App\Services\MailTemplates::MARKDOWN) !!}</div>
          </li>
        @endif
      </ol>
    @endif
  </div>
</article>
