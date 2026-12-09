{{-- A server's CPU and RAM over the last 24 hours, in place of its 90 days of uptime (App\Services\ServerLines).
     Drawn here as SVG, complete without a script; pharos-status.js only adds the readout on hover and on
     the arrow keys, in the body. Every part that moves with the reports is a "when": the live refresh
     brings it up to date in place instead of swapping the whole page for a new number. --}}
<div class="sl-plot when">
  {{-- No viewBox: positions are percentages of the plot, so text keeps its size at any width. --}}
  <svg class="sl-svg" role="img" aria-label="{{ $lines['label'] }}" width="100%" height="100%" tabindex="0" data-lines="{{ json_encode($lines['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
    <line class="sl-grid" x1="0" x2="100%" y1="0" y2="0"/>
    <line class="sl-grid half" x1="0" x2="100%" y1="50%" y2="50%"/>
    <line class="sl-grid" x1="0" x2="100%" y1="100%" y2="100%"/>
    <text class="sl-tick" x="100%" y="0" dx="8" dy="3.5">100%</text>
    <text class="sl-tick" x="100%" y="50%" dx="8" dy="3.5">50%</text>
    {{-- The lines have their own coordinates, stretched over the plot; a line keeps its width. --}}
    <svg class="sl-marks" width="100%" height="100%" viewBox="0 0 {{ \App\Services\ServerLines::WIDTH }} {{ \App\Services\ServerLines::HEIGHT }}" preserveAspectRatio="none">
      @foreach ($lines['cpu']['fills'] as $fill)<path class="sl-fill" d="{{ $fill }}"/>@endforeach
      @foreach ($lines['cpu']['runs'] as $run)<path class="sl-cpu" d="{{ $run }}" vector-effect="non-scaling-stroke"/>@endforeach
      @foreach ($lines['ram']['runs'] as $run)<path class="sl-ram" d="{{ $run }}" vector-effect="non-scaling-stroke"/>@endforeach
    </svg>
    @foreach (['cpu', 'ram'] as $measure)
      @foreach ($lines[$measure]['dots'] as $dot)<circle class="sl-dot {{ $measure }}" cx="{{ $dot['x'] }}%" cy="{{ $dot['y'] }}%" r="2"/>@endforeach
    @endforeach
    @if ($lines['empty'])
      <text class="sl-none" x="50%" y="50%" dy="-6" text-anchor="middle">{{ __('No reports in the last 24 hours.') }}</text>
    @endif
  </svg>
</div>
<div class="pc sl-key when">@foreach ($lines['legend'] as $measure => $key)<span class="{{ $measure }}"><i></i>{{ $key['key'] }}@if ($key['value'] !== null) <b @class(['hi' => $key['hi']])>{{ $key['value'] }}</b>@endif</span>@endforeach</div>
<div class="sl-ticks when" aria-hidden="true">@foreach ($lines['ticks'] as $tick)<span @class(['start' => $tick['start']]) style="left:{{ $tick['x'] }}%">{{ $tick['label'] }}</span>@endforeach<span class="end">{{ __('Now') }}</span></div>
