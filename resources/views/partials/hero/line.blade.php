{{-- Line: the past 12 hours as one line that runs into now (Hero\LineScene). Everything that moves
     with the clock sits in one .when block, so the 30 second refresh updates it without a swap. --}}
@php $line = $heroScene; @endphp
<h1>{{ $hero['headline'] }}</h1>
@include('partials.hero.facts', ['checked' => false])
@include('partials.hero.latest')
<div class="trace{{ $line['next'] || $line['ends'] ? ' has-future' : '' }}" style="--past:{{ $line['past'] }}%">
  <div class="past when">
    <span class="label">{{ __('Past :n hours', ['n' => \App\Services\Hero\LineScene::HOURS]) }}</span>
    <span class="line ok"></span>
    @foreach ($line['segments'] as $segment)<span class="line seg is-{{ $segment['tone'] }}" style="left:{{ $segment['left'] }}%;width:{{ $segment['width'] }}%"></span>@endforeach
    {{-- Close to now the label ends at its dot, and right next to it there is no room for one. --}}
    @if ($line['start'])<span class="start{{ $line['start']['at'] > 94 ? ' tight' : ($line['start']['at'] > 80 ? ' near' : '') }}" style="left:{{ $line['start']['at'] }}%"><em>{{ $line['start']['label'] }}</em></span>@endif
    <span class="nowdot"><em>{{ __('Now, :time', ['time' => $line['now']]) }}</em></span>
    @foreach ($line['ticks'] as $tick)<span class="tick{{ $tick['at'] < 4 ? ' first' : '' }}{{ $loop->even ? ' alt' : '' }}" style="left:{{ $tick['at'] }}%">{{ $tick['label'] }}</span>@endforeach
  </div>
  @if ($line['next'])
    <a class="future" href="#maintenance-{{ $line['next']['id'] }}">
      @if ($line['ends'])<span class="cont"></span><span class="mid"><em>{{ $line['ends'] }}</em></span>@endif
      <span class="dots"></span><span class="end"></span>
      <span class="f-when"><svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 17v5M9 3h6l-1 6 3 3v2H7v-2l3-3-1-6Z"/></svg><span class="when">{{ $line['next']['when'] }}</span></span>
      <span class="f-what"><b>{{ $line['next']['title'] }}</b><small>{{ $line['next']['span'] }}</small></span>
    </a>
  @elseif ($line['ends'])
    <div class="future ends-only"><span class="cont"></span><span class="mid"><em>{{ $line['ends'] }}</em></span></div>
  @endif
</div>
@include('partials.hero.next')
