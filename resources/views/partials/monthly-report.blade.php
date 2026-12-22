{{-- The admin's monthly report: the month as a row of figures, then the services under
     their group, each with a strip of one cell per day, its uptime and where the time
     went. Time is written as time; the exact seconds are in the title of a figure and in
     the CSV and PDF.
     Visitors get their own, shorter page: public/report.blade.php. --}}
@use('App\Services\PageUrls')
@use('App\Services\StatusTimeline')
@use('App\Services\Uptime')
@use('App\Support\Duration')
@php
  $start = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $report['month'], 'UTC');
  $period = $start->translatedFormat('F Y');
  $exact = fn (int $seconds) => __(':n seconds', ['n' => number_format($seconds)]);
  $dayTitle = fn (array $day) => \Carbon\CarbonImmutable::parse($day['day'], 'UTC')->translatedFormat('j M Y').match (true) {
      $day['tone'] === 'ahead' => '',
      $day['pct'] === null => ' · '.__('Not measured'),
      default => ' · '.Uptime::format($day['pct']),
  };
  // The tones a measured day can have here; "slow" comes from incidents, which this strip does not read.
  $running = $report['month'] === now('UTC')->format('Y-m');
  $monthLink = fn (\Carbon\CarbonImmutable $month) => PageUrls::route('admin.reports', ['month' => $month->format('Y-m')]);
  $previous = $start->subMonth();
  $next = $start->addMonth();
  // The figure takes the colour of the worst day in the strip beside it.
  $upTone = function (array $row) use ($notes): string {
      $tones = array_column($notes['days'][$row['id']] ?? [], 'tone');
      return match (true) {
          $row['uptime'] === null => 'quiet',
          in_array('b', $tones, true) => 'bad',
          $row['down_seconds'] > 0 => 'warn',
          default => '',
      };
  };
  $legend = array_intersect_key(StatusTimeline::dayToneLabels(), array_flip(['t', 'p', 'b']));
@endphp
<div class="report report-admin">
  <form method="GET" class="report-toolbar" aria-label="{{ __('Month') }}" data-month-submit>
    @if ($previous->year >= 2000)
      <a class="rr-step" href="{{ $monthLink($previous) }}" aria-label="{{ $previous->translatedFormat('F Y') }}">@include('partials.chevron', ['to' => 'left'])</a>
    @else
      <span class="rr-step off" aria-hidden="true">@include('partials.chevron', ['to' => 'left'])</span>
    @endif
    @include('partials.month-picker')
    @if ($running)
      <span class="rr-step off" aria-hidden="true">@include('partials.chevron', ['to' => 'right'])</span>
      <span class="rr-sofar">{{ __('Day :day of :days', ['day' => now('UTC')->day, 'days' => $start->daysInMonth]) }} · UTC</span>
    @else
      <a class="rr-step" href="{{ $monthLink($next) }}" aria-label="{{ $next->translatedFormat('F Y') }}">@include('partials.chevron', ['to' => 'right'])</a>
    @endif
    <noscript><button type="submit" class="btn">{{ __('Show report') }}</button></noscript>
    <div class="report-exports">
      <a class="btn ghost" href="{{ PageUrls::route('admin.reports.csv', ['month' => $report['month']]) }}">{{ __('Download CSV') }}</a>
      <a class="btn ghost" href="{{ PageUrls::route('admin.reports.pdf', ['month' => $report['month']]) }}">{{ __('Download PDF') }}</a>
    </div>
  </form>

  <div class="op-kpis">
    <div class="op-kpi {{ $notes['uptime'] === null ? '' : ($notes['down_seconds'] > 0 ? 'warn' : 'good') }}">
      <span class="k">{{ __('Uptime') }}</span>
      <span class="v">{{ Uptime::format($notes['uptime']) }}</span>
      <span class="n">{{ __('Of the time measured') }}</span>
    </div>
    <div class="op-kpi">
      <span class="k">{{ __('Downtime') }}</span>
      <span class="v" title="{{ $exact($notes['down_seconds']) }}">{{ Duration::human($notes['down_seconds']) }}</span>
      <span class="n">{{ __('In :n of :total services', ['n' => $notes['with_downtime'], 'total' => count($report['rows'])]) }}</span>
    </div>
    <div class="op-kpi">
      <span class="k">{{ __('Incidents') }}</span>
      <span class="v">{{ $notes['incidents'] }}</span>
      <span class="n">{{ __('Started in :month', ['month' => $start->translatedFormat('F')]) }}</span>
    </div>
    <div class="op-kpi {{ $notes['measured'] === 100.0 ? 'good' : '' }}">
      <span class="k">{{ __('Measured') }}</span>
      <span class="v">{{ $notes['measured'] === null ? __('No data') : $notes['measured'].'%' }}</span>
      <span class="n">{{ $running ? __('Of :month so far', ['month' => $start->translatedFormat('F')]) : __('Of :month', ['month' => $start->translatedFormat('F')]) }}</span>
    </div>
  </div>

  <section class="ov-card report-section" aria-labelledby="report-services">
    <header><h3 id="report-services">{{ __('Services') }}</h3><span class="hint">{{ $period }} · UTC</span></header>
    <div class="bd">
      {{-- The rows are laid out as a grid, which takes the table meaning away in some browsers: the roles give it back. --}}
      <table class="rr-list" role="table" aria-labelledby="report-services">
        <thead role="rowgroup">
          <tr class="rr-head" role="row">
            <th scope="col" role="columnheader">{{ __('Service') }}</th>
            <th scope="col" role="columnheader"><span class="sr-only">{{ __('Per day') }}</span><span class="rr-ticks" aria-hidden="true">@for ($day = 1; $day <= $start->daysInMonth; $day++)<span>{{ $day % 7 === 1 ? $day : '' }}</span>@endfor</span></th>
            <th scope="col" role="columnheader" class="rr-v">{{ __('Uptime') }}</th>
            <th scope="col" role="columnheader" class="rr-v">{{ __('Down') }}</th>
            <th scope="col" role="columnheader" class="rr-v">{{ __('Maintenance') }}</th>
            <th scope="col" role="columnheader" class="rr-v">{{ __('Not measured') }}</th>
          </tr>
        </thead>
        @forelse (collect($report['rows'])->groupBy('group_id') as $rows)
          <tbody role="rowgroup">
            @if ($rows[0]['group'] !== null)
              <tr class="rr-group" role="row"><th scope="rowgroup" role="rowheader" aria-colspan="6">{{ $rows[0]['group'] }} <span>{{ trans_choice(':count service|:count services', count($rows)) }}</span></th></tr>
            @endif
            @foreach ($rows as $row)
              <tr class="rr-row" role="row">
                <td role="cell" class="rr-name">
                  @if ($canEdit)<a href="{{ PageUrls::route('admin.components.edit', $row['id']) }}">{{ $row['name'] }}</a>@else<b>{{ $row['name'] }}</b>@endif
                  @if ($count = $notes['service_incidents'][$row['id']] ?? 0)<small>{{ trans_choice(':count incident|:count incidents', $count) }}</small>@endif
                </td>
                <td role="cell">
                  {{-- Decoration beside the numbers of the row, like the day strips on Overview; the title of a cell names its day. --}}
                  <span class="report-days" aria-hidden="true">
                    @foreach ($notes['days'][$row['id']] ?? [] as $day)<i class="{{ $day['tone'] === 'ahead' ? 'ahead' : 's-'.$day['tone'] }}" title="{{ $dayTitle($day) }}"></i>@endforeach
                  </span>
                </td>
                <td role="cell" class="{{ trim('rr-v rr-up '.$upTone($row)) }}">{{ Uptime::format($row['uptime']) }}</td>
                @foreach (['down_seconds' => __('Down'), 'excluded_seconds' => __('Maintenance'), 'unobserved_seconds' => __('Not measured')] as $column => $label)
                  <td role="cell" @class(['rr-v', 'zero' => $row[$column] === 0]) data-label="{{ $label }}"><span title="{{ $exact($row[$column]) }}">{{ Duration::human($row[$column]) }}</span></td>
                @endforeach
                @if ($canEdit)<td role="presentation" class="rr-go" aria-hidden="true">@include('partials.chevron', ['to' => 'right', 'class' => 'rr-chev'])</td>@endif
              </tr>
            @endforeach
          </tbody>
        @empty
          <tbody role="rowgroup"><tr role="row"><td role="cell">{{ __('No services') }}</td></tr></tbody>
        @endforelse
      </table>
      <div class="ov-legend" aria-hidden="true">
        <span><i class="s-ok"></i>{{ __('Fully up') }}</span>
        @foreach ($legend as $legendTone => $legendLabel)<span><i class="s-{{ $legendTone }}"></i>{{ $legendLabel }}</span>@endforeach
        <span><i class="s-n"></i>{{ __('Not measured') }}</span>
        @if ($running)<span><i class="ahead"></i>{{ __('Still to come') }}</span>@endif
      </div>
      <div class="rr-foot">
        <p>{{ __('Months run on UTC. Uptime counts only the time that was measured and leaves maintenance windows out. Times are rounded to the minute: hover a figure for the exact seconds, or download the CSV.') }}</p>
        <details>
          <summary>{{ __('How this report is counted') }}</summary>
          <p>{{ __('Measured is how much of the month has a measurement; the CSV calls it coverage. Maintenance is the time inside recorded maintenance windows, which is left out of it. Not measured is the rest of the month without a measurement.') }}</p>
          <p>{{ __('Historical daily totals may include maintenance observations. They are preserved and are not reconstructed.') }}</p>
        </details>
      </div>
    </div>
  </section>
</div>
{{-- The strip and the figures lie above the link of their row, for their titles; a click there opens the service too. --}}
<script @nonce>document.querySelectorAll('.rr-row').forEach(function (row) { row.addEventListener('click', function (event) { const link = row.querySelector('.rr-name a'); if (!link || event.target.closest('a') || String(getSelection())) return; if (event.ctrlKey || event.metaKey || event.shiftKey) window.open(link.href, '_blank', 'noopener'); else link.click(); }); });</script>
<script @nonce defer src="{{ asset('assets/pharos-month-picker.js') }}?v={{ filemtime(public_path('assets/pharos-month-picker.js')) }}"></script>
