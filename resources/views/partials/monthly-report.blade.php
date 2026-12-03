{{-- The admin's monthly report: the month as a row of figures, then per service its
     uptime, a strip with one cell per day and where the time went. Time is written as
     time; the exact seconds are in the title of a figure and in the CSV and PDF.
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
  $legend = array_intersect_key(StatusTimeline::dayToneLabels(), array_flip(['t', 'p', 'b']));
@endphp
<div class="report report-admin">
  <form method="GET" class="report-toolbar" aria-label="{{ __('Month') }}">
    @include('partials.month-picker')
    <button type="submit" class="btn">{{ __('Show report') }}</button>
    <div class="report-exports">
      <a class="btn ghost" href="{{ PageUrls::route('admin.reports.csv', ['month' => $report['month']]) }}">{{ __('Download CSV') }}</a>
      <a class="btn ghost" href="{{ PageUrls::route('admin.reports.pdf', ['month' => $report['month']]) }}">{{ __('Download PDF') }}</a>
    </div>
  </form>

  <div class="op-kpis">
    <div class="op-kpi {{ $notes['uptime'] === null ? '' : ($notes['down_seconds'] > 0 ? 'warn' : 'good') }}">
      <span class="k">{{ __('Uptime') }}</span>
      <span class="v">{{ $notes['uptime'] === null ? __('No data') : Uptime::format($notes['uptime']) }}</span>
      <span class="n">{{ __('Of the time measured') }}</span>
    </div>
    <div class="op-kpi">
      <span class="k">{{ __('Downtime') }}</span>
      <span class="v" title="{{ $exact($notes['down_seconds']) }}">{{ Duration::human($notes['down_seconds']) }}</span>
      <span class="n">{{ __('All services together') }}</span>
    </div>
    <div class="op-kpi">
      <span class="k">{{ __('Services') }}</span>
      <span class="v">{{ count($report['rows']) }}</span>
      <span class="n">{{ __(':n with data', ['n' => $notes['with_data']]) }}</span>
    </div>
    <div class="op-kpi">
      <span class="k">{{ __('Incidents') }}</span>
      <span class="v">{{ $notes['incidents'] }}</span>
      <span class="n">{{ __('Started in :month', ['month' => $period]) }}</span>
    </div>
  </div>

  <section class="ov-card report-section" aria-labelledby="report-services">
    <header><h3 id="report-services">{{ __('Services') }}</h3><span class="hint">{{ $period }} · UTC</span></header>
    <div class="bd">
      <div class="report-scroll" tabindex="0" role="region" aria-label="{{ __('Monthly uptime report') }}">
        <table class="report-rows">
          <thead><tr><th scope="col">{{ __('Service') }}</th><th scope="col">{{ __('Uptime') }}</th><th scope="col">{{ __('Per day') }}</th><th scope="col">{{ __('Coverage') }}</th><th scope="col">{{ __('Up') }}</th><th scope="col">{{ __('Down') }}</th><th scope="col">{{ __('Maintenance') }}</th><th scope="col">{{ __('Not measured') }}</th></tr></thead>
          <tbody>
            @forelse ($report['rows'] as $row)
              <tr>
                <td>@if ($canEdit)<a href="{{ PageUrls::route('admin.components.edit', $row['id']) }}">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endif</td>
                <td @class(['quiet' => $row['uptime'] === null, 'warn' => $row['down_seconds'] > 0])>{{ $row['uptime'] === null ? __('No data') : Uptime::format($row['uptime']) }}</td>
                <td>
                  {{-- Decoration beside the numbers of the row, like the day strips on Overview; the title of a cell names its day. --}}
                  <span class="report-days" aria-hidden="true">
                    @foreach ($notes['days'][$row['id']] ?? [] as $day)<i class="{{ $day['tone'] === 'ahead' ? 'ahead' : 's-'.$day['tone'] }}" title="{{ $dayTitle($day) }}"></i>@endforeach
                  </span>
                </td>
                <td @class(['quiet' => $row['coverage'] === null])>{{ $row['coverage'] === null ? __('No data') : Uptime::format($row['coverage']) }}</td>
                @foreach (['up_seconds', 'down_seconds', 'excluded_seconds', 'unobserved_seconds'] as $column)
                  <td @class(['quiet' => $row[$column] === 0]) title="{{ $exact($row[$column]) }}">{{ Duration::human($row[$column]) }}</td>
                @endforeach
              </tr>
            @empty
              <tr><td colspan="8">{{ __('No services') }}</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <div class="ov-legend" aria-hidden="true">
        <span><i class="s-ok"></i>{{ __('Fully up') }}</span>
        @foreach ($legend as $legendTone => $legendLabel)<span><i class="s-{{ $legendTone }}"></i>{{ $legendLabel }}</span>@endforeach
        <span><i class="s-n"></i>{{ __('Not measured') }}</span>
      </div>
    </div>
  </section>

  <section class="ov-card report-section report-note" aria-labelledby="report-how">
    <header><h3 id="report-how">{{ __('How to read this report') }}</h3></header>
    <div class="bd">
      <p>{{ __('Months run on UTC. Uptime is the time a service was up as a share of the time it was measured; time that was not measured does not count as uptime.') }}</p>
      <p>{{ __('Coverage is how much of the month was measured. Maintenance is the time inside recorded maintenance windows, which is left out of coverage. Not measured is the rest of the month without a measurement.') }}</p>
      <p>{{ __('Per day has one cell for every day of the month, coloured by the time lost that day. Up, Down, Maintenance and Not measured are rounded to the minute: hover a figure for the exact seconds, or download the CSV.') }}</p>
      <p>{{ __('Historical daily totals may include maintenance observations. They are preserved and are not reconstructed.') }}</p>
    </div>
  </section>
</div>
<script @nonce defer src="{{ asset('assets/pharos-month-picker.js') }}?v={{ filemtime(public_path('assets/pharos-month-picker.js')) }}"></script>
