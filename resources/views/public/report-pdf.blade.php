{{-- The monthly report as a PDF, in the style of the admin's Reports screen: the month as
     four figures, then per service its uptime, a strip with one cell per day and where the
     time went, written as time. The exact seconds are in the CSV. Dompdf draws it; the
     footer with the page count is added in ReportController::footer(). --}}
@use('App\Services\StatusTimeline')
@use('App\Services\Uptime')
@use('App\Support\Duration')
@use('Illuminate\Support\Str')
@php
    $file = fn (string $path) => 'file://'.$path;
    $accent = preg_match('/^#[a-f0-9]{6}$/i', $branding->accent()) ? $branding->accent() : '#0079d2';
    // 17pt high, lower only for a logo so wide it would reach past 260pt.
    [$logoWidth, $logoHeight] = $logo ? (getimagesize($logo) ?: [1, 1]) : [1, 1];
    $logoPt = min(17, round(260 * $logoHeight / max(1, $logoWidth), 1));
    // The tones a measured day can have here; "slow" comes from incidents, which this strip does not read.
    $legend = array_intersect_key(StatusTimeline::dayToneLabels(), array_flip(['t', 'p', 'b']));
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ __('Monthly uptime report') }} · {{ $pageName }} · {{ $period }}</title>
<style>
@font-face{font-family:'Plus Jakarta Sans';font-weight:400;src:url('{{ $file(public_path('fonts/plus-jakarta-sans-regular.ttf')) }}') format('truetype')}
@font-face{font-family:'Plus Jakarta Sans';font-weight:700;src:url('{{ $file(public_path('fonts/plus-jakarta-sans-bold.ttf')) }}') format('truetype')}
@font-face{font-family:'JetBrains Mono';font-weight:400;src:url('{{ $file(public_path('fonts/jetbrains-mono-500.ttf')) }}') format('truetype')}
@page{margin:64pt 40pt 50pt}
body{margin:0;color:#0e1726;font-family:'Plus Jakarta Sans','DejaVu Sans',sans-serif;font-size:8.5pt;line-height:1.45}
h1,h2,p{margin:0}
.k,th{font-family:'JetBrains Mono',monospace;font-weight:400;font-size:6.3pt;letter-spacing:1.1pt;text-transform:uppercase;color:#667085}
.q{color:#98a2b3}
/* every page: the brand on the left, the month on the right, a hairline under it */
.top{position:fixed;top:-40pt;left:0;right:0;height:22pt;border-bottom:.6pt solid #e8edf4}
.top .brand{position:absolute;left:0;top:0;font-size:11pt;font-weight:700;letter-spacing:-.2pt;color:#0e1726}
.top .when{position:absolute;right:0;top:4pt}
h1{font-size:23pt;line-height:1.15;font-weight:700;letter-spacing:-.7pt;margin-top:2pt}
.sub{font-size:10pt;color:#667085;margin-top:3pt}
/* the month as four figures between two hairlines, like the admin */
.kpis{width:100%;border-collapse:collapse;table-layout:fixed;margin:20pt 0 26pt;border-top:.6pt solid #e8edf4;border-bottom:.6pt solid #e8edf4}
.kpis td{padding:11pt 14pt 11pt 16pt;border-left:.6pt solid #e8edf4;vertical-align:top}
.kpis td:first-child{padding-left:0;border-left:0}
.kpis .v{font-size:17pt;font-weight:700;letter-spacing:-.5pt;line-height:1.1;margin:5pt 0 3pt}
.kpis .v.warn{color:#b54708}
.kpis .v.good{color:#027a48}
.kpis .n{font-size:7.5pt;color:#667085}
.head{width:100%;border-collapse:collapse;margin-bottom:6pt}
.head td{padding:0;vertical-align:bottom}
.head h2{font-size:10.5pt;font-weight:700;letter-spacing:-.1pt}
.head .bar{display:inline-block;width:2.4pt;height:10pt;margin:0 7pt -1pt 0;border-radius:1pt;background:{{ $accent }}}
.head .hint{text-align:right;color:#667085;font-size:7.5pt}
.rows{width:100%;border-collapse:collapse;table-layout:fixed}
.rows thead{display:table-header-group}
.rows tr{page-break-inside:avoid}
.rows th{text-align:right;padding:8pt 0 7pt 8pt;border-bottom:.6pt solid #e8edf4}
.rows td{text-align:right;padding:7.5pt 0 7.5pt 8pt;border-bottom:.6pt solid #eef2f7;white-space:nowrap}
.rows th.l,.rows td.l{text-align:left}
.rows th:first-child,.rows td:first-child{padding-left:0}
.rows td.nm{font-weight:700;white-space:normal;word-wrap:break-word}
.rows td.up{font-weight:700}
.rows td.warn{color:#b54708}
.rows td.empty{text-align:left;color:#667085}
.days i{display:inline-block;width:4.1pt;height:10pt;margin-right:1pt;border-radius:1pt;background:#d3dbe4}
.s-ok{background:#12b76a!important}.s-t{background:#93cf5c!important}.s-p{background:#e86b1c!important}.s-b{background:#f04438!important}.s-n{background:#d3dbe4!important}
.days i.ahead{background:#fff!important;border:.5pt solid #e8edf4;width:3.1pt;height:9pt}
.legend{margin-top:9pt;color:#667085;font-size:7.3pt}
.legend span{margin-right:14pt}
.legend i{display:inline-block;width:6pt;height:6pt;border-radius:1.5pt;margin-right:4pt}
.how{margin-top:24pt;page-break-inside:avoid}
.how h2{font-size:9pt;font-weight:700;margin-bottom:5pt}
.how p{font-size:7.5pt;color:#475467;max-width:520pt}
.how p+p{margin-top:6pt}
</style>
</head>
<body>
<div class="top">
    <div class="brand">@if ($logo)<img src="{{ $file($logo) }}" style="height:{{ $logoPt }}pt" alt="{{ $pageName }}">@else{{ Str::limit($pageName, 60) }}@endif</div>
    <div class="when k">{{ __('Monthly uptime report') }} · {{ $period }} · UTC</div>
</div>

<h1>{{ __('Monthly uptime report') }}</h1>
<p class="sub">{{ $pageName }} · {{ $period }}</p>

<table class="kpis"><tr>
    <td><div class="k">{{ __('Uptime') }}</div><div @class(['v', 'warn' => $notes['uptime'] !== null && $notes['down_seconds'] > 0, 'good' => $notes['uptime'] !== null && $notes['down_seconds'] === 0])>{{ $notes['uptime'] === null ? __('No data') : Uptime::format($notes['uptime']) }}</div><div class="n">{{ __('Of the time measured') }}</div></td>
    <td><div class="k">{{ __('Downtime') }}</div><div class="v">{{ Duration::human($notes['down_seconds']) }}</div><div class="n">{{ __('All services together') }}</div></td>
    <td><div class="k">{{ __('Services') }}</div><div class="v">{{ count($report['rows']) }}</div><div class="n">{{ __(':n with data', ['n' => $notes['with_data']]) }}</div></td>
    <td><div class="k">{{ __('Incidents') }}</div><div class="v">{{ $notes['incidents'] }}</div><div class="n">{{ __('Started in :month', ['month' => $period]) }}</div></td>
</tr></table>

<table class="head"><tr>
    <td><h2><span class="bar"></span>{{ __('Services') }}</h2></td>
    <td class="hint">{{ $period }} · UTC</td>
</tr></table>
<table class="rows">
    <thead><tr>
        <th class="l" style="width:19%">{{ __('Service') }}</th><th style="width:8%">{{ __('Uptime') }}</th><th class="l" style="width:23%;padding-left:14pt">{{ __('Per day') }}</th>
        <th style="width:9%">{{ __('Coverage') }}</th><th style="width:9%">{{ __('Up') }}</th><th style="width:9%">{{ __('Down') }}</th><th style="width:11%">{{ __('Maintenance') }}</th><th style="width:12%">{{ __('Not measured') }}</th>
    </tr></thead>
    <tbody>
    @forelse ($report['rows'] as $row)
        <tr>
            <td class="l nm">{{ $row['name'] }}</td>
            <td @class(['q' => $row['uptime'] === null, 'up' => $row['uptime'] !== null, 'warn' => $row['down_seconds'] > 0])>{{ $row['uptime'] === null ? __('No data') : Uptime::format($row['uptime']) }}</td>
            <td class="l" style="padding-left:14pt"><span class="days">@foreach ($notes['days'][$row['id']] ?? [] as $day)<i class="{{ $day['tone'] === 'ahead' ? 'ahead' : 's-'.$day['tone'] }}"></i>@endforeach</span></td>
            <td @class(['q' => $row['coverage'] === null])>{{ $row['coverage'] === null ? __('No data') : Uptime::format($row['coverage']) }}</td>
            @foreach (['up_seconds', 'down_seconds', 'excluded_seconds', 'unobserved_seconds'] as $column)
                <td @class(['q' => $row[$column] === 0])>{{ Duration::human($row[$column]) }}</td>
            @endforeach
        </tr>
    @empty
        <tr><td colspan="8" class="empty">{{ __('No services') }}</td></tr>
    @endforelse
    </tbody>
</table>
<div class="legend">
    <span><i class="s-ok"></i>{{ __('Fully up') }}</span>@foreach ($legend as $tone => $label)<span><i class="s-{{ $tone }}"></i>{{ $label }}</span>@endforeach<span><i class="s-n"></i>{{ __('Not measured') }}</span>
</div>

<div class="how">
    <h2>{{ __('How to read this report') }}</h2>
    <p>{{ __('Months run on UTC. Uptime is the time a service was up as a share of the time it was measured; time that was not measured does not count as uptime.') }}</p>
    <p>{{ __('Coverage is how much of the month was measured. Maintenance is the time inside recorded maintenance windows, which is left out of coverage. Not measured is the rest of the month without a measurement.') }}</p>
    <p>{{ __('Per day has one cell for every day of the month, coloured by the time lost that day. Up, Down, Maintenance and Not measured are rounded to the minute; the CSV has the exact seconds.') }}</p>
</div>
</body>
</html>
