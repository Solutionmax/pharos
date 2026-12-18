{{-- Horizon: the response time of the past 24 hours under the headline (Hero\HorizonScene), drawn
     here as SVG. The drawing moves with every measurement, so it sits in a .when block. --}}
@php $hz = $heroScene; @endphp
<div class="f-head">
  @include('partials.hero.ring')
  <div>
    <h1>{{ $hero['headline'] }}</h1>
    @include('partials.hero.facts')
  </div>
</div>
@include('partials.hero.latest')
@include('partials.hero.next')
<div class="horizon">
  <span class="label">{{ ($hz['named'] ?? true) ? __('Response time of :name, past 24 hours', ['name' => $hz['name']]) : __('Response time, past 24 hours') }}</span>
  <div class="when">
    <div class="f-chart" style="--ny:{{ $hz['nowY'] }}%;--cut:{{ $hz['cut']['at'] ?? 100 }}%">
      <svg class="base{{ $hz['cut'] ? ' cut' : '' }}" viewBox="0 0 1000 150" preserveAspectRatio="none" aria-hidden="true">
        <defs><linearGradient id="hz-base" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="g0"/><stop offset="1" class="g1"/></linearGradient></defs>
        <path class="area" d="{{ $hz['area'] }}"/><path class="line" d="{{ $hz['line'] }}"/>
      </svg>
      @if ($hz['cut'])
        <svg class="hot is-{{ $hz['tone'] }}" viewBox="0 0 1000 150" preserveAspectRatio="none" aria-hidden="true">
          <defs><linearGradient id="hz-hot" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="g0"/><stop offset="1" class="g1"/></linearGradient></defs>
          <path class="area" d="{{ $hz['area'] }}"/><path class="line" d="{{ $hz['line'] }}"/>
        </svg>
        <span class="f-start is-{{ $hz['tone'] }}"><em>{{ $hz['cut']['label'] }}</em></span>
      @endif
      @if ($hz['band'])
        <span class="f-band" style="left:{{ $hz['band']['at'] }}%"><em>{{ $hz['band']['since'] }}<br>{{ $hz['band']['until'] }}</em></span>
      @endif
      <span class="f-nowdot"><em>{{ $hz['now'] }}</em></span>
    </div>
    <div class="f-axis">@foreach ($hz['ticks'] as $tick)<span{!! $loop->even ? ' class="alt"' : '' !!} style="left:{{ $tick['at'] }}%">{{ $tick['label'] }}</span>@endforeach</div>
  </div>
</div>
