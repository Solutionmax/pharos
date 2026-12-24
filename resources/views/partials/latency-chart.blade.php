{{-- The response time chart. $style 'bars' is the admin's (with the slow limit in $limit and a choice
     of $range); without a style it is the band of the public page: one day, never a limit.
     Drawn here as SVG, complete without a script; pharos-chart.js only adds the readout on hover.
     The page that includes this loads pharos-chart.css and pharos-chart.js itself, outside the part
     of the status page that refreshes: nothing in here may differ between two identical renders. --}}
@php
  // $drawn: a chart that is ready, of times measured elsewhere. It has one range.
  $chart = $drawn ?? app(\App\Services\LatencyChart::class)->build($component, $style ?? \App\Services\LatencyChart::BAND, $range ?? null, $limit ?? null);
  $isBars = $chart['style'] === \App\Services\LatencyChart::BARS;
@endphp
<div class="panel latency-chart" @if ($isBars) id="response-time" @endif>
  <div class="panel-hd rt-hd">
    <h3>{{ __('Response time') }}</h3>
    <span class="hint">{{ $chart['hint'] }}</span>
    @if ($isBars && ! isset($drawn))
      <nav class="seg" aria-label="{{ __('Period') }}">
        @foreach (\App\Services\LatencyChart::rangeNames() as $key => $name)
          <a href="{{ \App\Services\PageUrls::route('admin.components.edit', ['component' => $component, 'range' => $key]) }}#response-time"@if ($key === $chart['range']) aria-current="page"@endif>{{ $name }}</a>
        @endforeach
      </nav>
    @endif
  </div>
  <div class="panel-bd rt-bd">
  @if ($chart['empty'])
    <p class="rt-none">{{ __('No measured response times yet.') }}</p>
  @else
    <div class="rt-facts"><dl>
      @foreach ($chart['figures'] as $figure)
        <div class="rt-fact"><dt>{{ $figure['key'] }}</dt><dd class="v">{{ $figure['value'] }}</dd><dd class="n">{{ $figure['note'] }}</dd></div>
      @endforeach
    </dl></div>

    <div class="rt-plot" data-chart="{{ json_encode($chart['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
      {{-- No viewBox: every position is a percentage of the plot, so text and corners keep their size at any width. --}}
      <svg class="rt-svg" role="img" aria-label="{{ $chart['label'] }}" width="100%" height="100%" tabindex="0">
        @foreach ($chart['yTicks'] as $tick)
          <line class="rt-grid" x1="0" x2="100%" y1="{{ $tick['y'] }}%" y2="{{ $tick['y'] }}%"/>
          <text class="rt-tick" x="0" y="{{ $tick['y'] }}%" dx="-8" dy="3.5" text-anchor="end">{{ $tick['label'] }}</text>
        @endforeach
        @foreach ($chart['xTicks'] as $tick)
          <text class="rt-tick rt-x{{ $tick['alt'] ? ' alt' : '' }}" x="{{ $tick['x'] }}%" y="100%" dy="19" text-anchor="middle">{{ $tick['label'] }}</text>
        @endforeach
        @if ($isBars)
          {{-- An inner frame that cuts off what hangs below the baseline: every bar is drawn too long, so only its top is round. --}}
          <svg width="100%" height="100%">
            @foreach ($chart['bars'] as $bar)
              @if ($bar['tone'] === 'none')
                <rect class="rt-bar none" data-i="{{ $bar['i'] }}" x="{{ $bar['x'] }}%" y="100%" width="{{ $bar['w'] }}%" height="3" transform="translate(0 -3)"/>
              @else
                <rect class="rt-bar{{ $bar['tone'] === 'slow' ? ' slow' : '' }}" data-i="{{ $bar['i'] }}" x="{{ $bar['x'] }}%" y="{{ $bar['y'] }}%" width="{{ $bar['w'] }}%" height="100%" rx="2.5"/>
              @endif
            @endforeach
          </svg>
          @if ($chart['limit'])
            <line class="rt-limit" x1="0" x2="100%" y1="{{ $chart['limit']['y'] }}%" y2="{{ $chart['limit']['y'] }}%" stroke-dasharray="4 4"/>
            <text class="rt-limit-label" x="100%" y="{{ $chart['limit']['y'] }}%" dy="-6" text-anchor="end">{{ $chart['limit']['label'] }}</text>
          @endif
        @else
          {{-- The band has its own coordinates and is stretched over the plot; the line keeps its two pixels. --}}
          <svg class="rt-marks" width="100%" height="100%" viewBox="0 0 1000 200" preserveAspectRatio="none">
            @foreach ($chart['runs'] as $run)
              <path class="rt-band" d="{{ $run['band'] }}"/>
              <path class="rt-line" d="{{ $run['line'] }}" vector-effect="non-scaling-stroke"/>
            @endforeach
          </svg>
          @foreach ($chart['dots'] as $dot)
            <line class="rt-whisker" x1="{{ $dot['x'] }}%" x2="{{ $dot['x'] }}%" y1="{{ $dot['from'] }}%" y2="{{ $dot['to'] }}%"/>
            <circle class="rt-dot" cx="{{ $dot['x'] }}%" cy="{{ $dot['y'] }}%" r="3"/>
          @endforeach
          <circle class="rt-end" cx="{{ $chart['end']['x'] }}%" cy="{{ $chart['end']['y'] }}%" r="4.5"/>
        @endif
      </svg>
    </div>

    <div class="rt-key">
      @foreach ($chart['legend'] as [$mark, $name])<span><i class="{{ $mark }}"></i>{{ $name }}</span>@endforeach
    </div>

    <div class="rt-table">
      <table>
        <caption>{{ $chart['label'] }}</caption>
        <thead><tr>
          <th scope="col">{{ __('Time') }}</th><th scope="col">{{ __('Average') }}</th><th scope="col">{{ __('Fastest') }}</th><th scope="col">{{ __('Slowest') }}</th>
          @if ($chart['limit'])<th scope="col">{{ __('Above the slow limit') }}</th>@endif
        </tr></thead>
        <tbody>
          @foreach ($chart['rows'] as $row)
<tr><th scope="row">{{ $row['when'] }}</th>@if ($row['avg'] === null)<td colspan="{{ $chart['limit'] ? 4 : 3 }}">{{ __('No measurements') }}</td>@else<td>{{ $row['avg'] }}</td><td>{{ $row['min'] }}</td><td>{{ $row['max'] }}</td>@if ($chart['limit'])<td>{{ $row['slow'] ? __('Yes') : __('No') }}</td>@endif @endif</tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
  </div>
</div>
