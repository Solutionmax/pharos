@php
$points = app(\App\Services\LatencyHistory::class)->for($component);
$values = array_filter(array_column($points, 'ms'), fn ($v) => $v !== null);
// Only the admin passes a limit: where slow begins is the operator's business, not the visitor's.
$limit = $limit ?? null;
// The limit sits inside the chart even when every answer stayed far below it.
$max = max(1, $values ? max($values) : 1, (int) $limit);
$limitY = $limit ? round(90 - $limit * 80 / $max, 2) : null;
$clip = 'latency-'.$component->id;
$segments = []; $segment = [];
foreach ($points as $i => $point) {
    if ($point['ms'] === null) {
        if ($segment !== []) $segments[] = $segment;
        $segment = [];
        continue;
    }
    $segment[] = ['x' => round($i * 600 / 287, 2), 'y' => round(90 - $point['ms'] * 80 / $max, 2)];
}
if ($segment !== []) $segments[] = $segment;
@endphp
@once
<style>
.latency-chart{background:var(--card);border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow-sm);margin:18px 0;min-width:0}
.latency-chart .panel-hd{padding:15px 20px;border-bottom:1px solid var(--line)}
.latency-chart .panel-hd h3{font-family:var(--sans);font-size:14px;font-weight:650;margin:0}
.latency-chart .panel-bd{padding:16px 20px}
.latency-chart svg{display:block;color:var(--brand)}
.latency-chart p{font-family:var(--sans);font-size:12px;line-height:1.6;color:var(--ink-3);margin:8px 0 0}
</style>
@endonce
<div class="panel latency-chart"><div class="panel-hd"><h3>{{ __('Response time · last 24 hours') }}</h3></div><div class="panel-bd">
@if (!$values)<p>{{ __('No measured response times yet.') }}</p>@else
<svg viewBox="0 0 600 105" role="img" aria-label="{{ __('Response time in milliseconds. Gaps mean no measurements.') }}" style="width:100%;height:130px">
  <line x1="0" y1="90" x2="600" y2="90" stroke="currentColor" opacity=".2"/>
  @if ($limitY !== null)
    <defs>
      <clipPath id="{{ $clip }}-slow"><rect x="0" y="0" width="600" height="{{ $limitY }}"/></clipPath>
      <clipPath id="{{ $clip }}-fast"><rect x="0" y="{{ $limitY }}" width="600" height="{{ 105 - $limitY }}"/></clipPath>
    </defs>
    <line x1="0" y1="{{ $limitY }}" x2="600" y2="{{ $limitY }}" stroke="var(--amber)" stroke-width="1" stroke-dasharray="4 4"/>
    <text x="0" y="{{ max(8, $limitY - 5) }}" font-family="var(--mono)" font-size="7.5" fill="var(--amber-ink)">{{ mb_strtoupper(__('Slow above :ms ms', ['ms' => $limit])) }}</text>
  @endif
  {{-- With a limit every line is drawn twice, each clipped to its side of it: the part above turns amber. --}}
  @foreach ($limitY === null ? [['currentColor', '']] : [['currentColor', ' clip-path="url(#'.$clip.'-fast)"'], ['var(--amber)', ' clip-path="url(#'.$clip.'-slow)"']] as [$colour, $clipped])
  @foreach ($segments as $segment)
    @if (count($segment) === 1)
      <circle cx="{{ $segment[0]['x'] }}" cy="{{ $segment[0]['y'] }}" r="3" fill="{{ $colour }}"{!! $clipped !!}/>
    @else
      <path d="@foreach ($segment as $i => $point){{ $i === 0 ? 'M' : 'L' }}{{ $point['x'] }},{{ $point['y'] }} @endforeach" fill="none" stroke="{{ $colour }}" stroke-width="2"{!! $clipped !!}/>
    @endif
  @endforeach
  @endforeach
</svg>
<p class="hint">{{ __('Maximum') }}: {{ round($values ? max($values) : 0) }} {{ __('ms ·') }} {{ __('Average') }}: {{ round(array_sum($values)/count($values)) }} {{ __('ms ·') }} @if ($limit){{ __('Slow limit') }}: {{ $limit }} {{ __('ms ·') }} @endif{{ __('Gaps mean no measurements.') }}</p>
@endif</div></div>
