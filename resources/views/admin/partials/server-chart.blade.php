{{-- The server panel under the form: the numbers of now and one chart of CPU, RAM, disk or
     temperature. Built by App\Services\ServerChart; the response time panel's sheet draws it. --}}
@php $chart = $serverChart; @endphp
<div class="panel latency-chart server-chart" id="server-chart">
  <div class="panel-hd rt-hd">
    <h3>{{ __('Server') }}</h3>
    <span class="hint">{{ $component->name }} · {{ __('reports every minute') }}</span>
    <nav class="seg" aria-label="{{ __('Measure') }}">
      @foreach (\App\Services\ServerChart::measureNames() as $key => $name)
        <a href="{{ \App\Services\PageUrls::route('admin.components.edit', ['component' => $component, 'measure' => $key, 'range' => $chart['range']]) }}#server-chart"@if ($key === $chart['measure']) aria-current="page"@endif>{{ $name }}</a>
      @endforeach
    </nav>
    <nav class="seg" aria-label="{{ __('Period') }}">
      @foreach (\App\Services\LatencyChart::rangeNames() as $key => $name)
        <a href="{{ \App\Services\PageUrls::route('admin.components.edit', ['component' => $component, 'measure' => $chart['measure'], 'range' => $key]) }}#server-chart"@if ($key === $chart['range']) aria-current="page"@endif>{{ $name }}</a>
      @endforeach
    </nav>
  </div>
  <div class="panel-bd rt-bd">
    <div class="rt-facts"><dl>
      @foreach ($chart['figures'] as $figure)
        <div class="rt-fact"><dt>{{ $figure['key'] }}</dt><dd class="v">{{ $figure['value'] }}</dd><dd class="n">{{ $figure['note'] }}</dd></div>
      @endforeach
    </dl></div>
    @if ($chart['empty'])
      <p class="rt-none">{{ __('No reports in this period yet.') }}</p>
    @else
      <div class="rt-plot">
        <svg class="rt-svg" role="img" aria-label="{{ $chart['label'] }}" width="100%" height="100%" tabindex="0">
          @foreach ($chart['yTicks'] as $tick)
            <line class="rt-grid" x1="0" x2="100%" y1="{{ $tick['y'] }}%" y2="{{ $tick['y'] }}%"/>
            <text class="rt-tick" x="0" y="{{ $tick['y'] }}%" dx="-8" dy="3.5" text-anchor="end">{{ $tick['label'] }}</text>
          @endforeach
          @foreach ($chart['xTicks'] as $tick)
            <text class="rt-tick rt-x{{ $tick['alt'] ? ' alt' : '' }}" x="{{ $tick['x'] }}%" y="100%" dy="19" text-anchor="middle">{{ $tick['label'] }}</text>
          @endforeach
          <svg width="100%" height="100%">
            @foreach ($chart['bars'] as $bar)
              <rect class="rt-bar{{ $bar['tone'] === 'slow' ? ' slow' : '' }}" x="{{ $bar['x'] }}%" y="{{ $bar['y'] }}%" width="{{ $bar['w'] }}%" height="100%" rx="2.5"><title>{{ $bar['title'] }}</title></rect>
            @endforeach
          </svg>
          @if ($chart['limit'])
            <line class="rt-limit" x1="0" x2="100%" y1="{{ $chart['limit']['y'] }}%" y2="{{ $chart['limit']['y'] }}%" stroke-dasharray="4 4"/>
            <text class="rt-limit-label" x="100%" y="{{ $chart['limit']['y'] }}%" dy="-6" text-anchor="end">{{ $chart['limit']['label'] }}</text>
          @endif
        </svg>
      </div>
      <div class="rt-key">
        @foreach ($chart['legend'] as [$mark, $name])<span><i class="{{ $mark }}"></i>{{ $name }}</span>@endforeach
      </div>
    @endif
  </div>
</div>
