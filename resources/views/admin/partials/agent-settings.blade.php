{{-- A server with the agent, inside the component form: the line to run, the limits and what
     happens above them. Only shown while the source is Server agent. --}}
@php
  $agent = $component->serverAgent;
  $last = $agent?->last ?? [];
  $installKey = $agent ? \App\Services\ServerAgents::revealedKey($component) : null;
  $silent = $agent?->isSilent();
  $value = fn (string $field, $default) => old($field, $agent ? $agent->getAttribute($field) : $default);
  $disk = $agent?->watchedDisk($last['disks'] ?? []);
  $rows = [
    'cpu' => [__('CPU'), isset($last['cores']) ? __('all :count cores together', ['count' => $last['cores']]) : '', '%', [85, 98], $last['cpu'] ?? null],
    'ram' => [__('RAM'), isset($last['mem_total']) ? __(':used of :total in use', ['used' => \App\Services\ServerChart::size($last['mem_used']), 'total' => \App\Services\ServerChart::size($last['mem_total'])]) : '', '%', [90, 97], $last['ram'] ?? null],
    'disk' => [trim(__('Disk').' '.($disk['mount'] ?? '')), $disk ? __(':free free of :total', ['free' => \App\Services\ServerChart::size($disk['total'] - $disk['used']), 'total' => \App\Services\ServerChart::size($disk['total'])]) : '', '%', [90, 98], $disk ? round($disk['used'] / $disk['total'] * 100, 1) : null],
    'temp' => [__('Temperature'), __('hottest CPU sensor'), '°C', [80, 90], $last['temp'] ?? null],
  ];
@endphp
<div class="src-block" data-show-for="agent" @if (old('source', $component->source) !== 'agent') hidden @endif id="agent">
  <div class="field wide">
    <span class="lblrow"><label for="agent-line">{{ __('Agent on this server') }}</label></span>
    <div class="agentbox">
      @if ($agent === null)
        <div class="ok wait"><i></i>{{ __('Save the component first: the line to run on the server appears here.') }}</div>
      @else
        @if ($installKey !== null)
          <code id="agent-line" tabindex="0">{{ \App\Services\AgentScript::installLine($installKey) }}</code>
          <div class="ok wait"><i></i>{{ __('Copy the line now. It is shown only this once: Pharos keeps only a fingerprint of the key.') }}</div>
          <div class="ok wait"><i></i>{{ __('Signed in as root, or a server without sudo: leave out the word sudo.') }}</div>
        @endif
        @if ($agent->reported_at)
          <div @class(['ok', 'late' => $silent])><i></i>{{ __('Last report :ago from :host', ['ago' => \App\Services\ServerStrip::ago($agent->reported_at), 'host' => $last['host'] ?? '']) }}@if (! empty($last['os'])) · {{ $last['os'] }}@endif @if (isset($last['cores'])) · {{ trans_choice(':count core|:count cores', $last['cores'], ['count' => $last['cores']]) }}@endif @if (isset($last['mem_total'])) · {{ \App\Services\ServerChart::size($last['mem_total']) }}@endif</div>
        @elseif ($installKey !== null)
          <div class="ok wait"><i></i>{{ __('No report yet. Run the line on the server; the first report arrives within a minute.') }}</div>
        @else
          <div class="ok late"><i></i>{{ __('No report yet, and the line was shown only once. Make a new key to get a new line.') }}</div>
        @endif
      @endif
      @if ($agent)
        <div class="acts">
          <button type="button" class="btn ghost op-sm" data-copy-agent @if ($installKey === null) hidden @endif>{{ __('Copy the line') }}</button>
          <button type="submit" class="btn ghost op-sm" form="agent-key-form">{{ __('Make a new key') }}</button>
        </div>
      @endif
    </div>
    <span class="help">{{ __('Run this once on the server. The agent only sends out, so nothing on the server has to be open. The key in the line belongs to this component only.') }} {{ __('The line is shown once, right after a key is made. Make a new key to get a new line.') }} {{ __('Linux only.') }}</span>
  </div>

  <div class="field wide">
    <span class="lblrow"><label>{{ __('Limits') }}</label></span>
    <div class="limits-wrap">
      <table class="limits">
        <thead><tr><th scope="col">{{ __('Measure') }}</th><th scope="col">{{ __('Now') }}</th><th scope="col">{{ __('Degraded above') }}</th><th scope="col">{{ __('Outage above') }}</th></tr></thead>
        <tbody>
          @foreach ($rows as $measure => [$name, $sub, $unit, $defaults, $now])
            @continue($measure === 'temp' && $agent?->reported_at && $now === null)
            <tr @class(['hi' => \App\Services\ServerLimits::above($now, $agent?->getAttribute($measure.'_degraded'))])>
              <td>{{ $name }}@if ($sub !== '')<small>{{ $sub }}</small>@endif</td>
              <td class="now">{{ $now === null ? '' : ($measure === 'temp' ? \App\Services\ServerChart::degrees($now) : \App\Services\ServerChart::percent($now)) }}</td>
              @foreach (['degraded' => $defaults[0], 'outage' => $defaults[1]] as $level => $default)
                <td><span class="u"><input type="number" min="1" max="{{ $measure === 'temp' ? 150 : 100 }}" name="{{ $measure }}_{{ $level }}" value="{{ $value($measure.'_'.$level, $default) }}" aria-label="{{ $name }}: {{ $level === 'degraded' ? __('Degraded above') : __('Outage above') }}"><span>{{ $unit }}</span></span></td>
              @endforeach
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
    <span class="help">{{ __('Leave a box empty to only show that number. A server without a temperature sensor, such as most VPS, simply has no Temperature row.') }} {{ __('Above Outage, the server shows a partial outage.') }}</span>
  </div>

  <div class="fields">
    <div class="field"><label for="too_high_minutes">{{ __('Too high for (minutes)') }}</label><input id="too_high_minutes" name="too_high_minutes" type="number" min="1" max="1440" value="{{ $value('too_high_minutes', 5) }}"><span class="help">{{ __('One busy moment changes nothing. This many minutes in a row does.') }}</span></div>
    <div class="field"><label for="too_high_incident">{{ __('Then') }}</label><select id="too_high_incident" name="too_high_incident"><option value="1" @selected((string) $value('too_high_incident', '1') === '1')>{{ __('Open an incident by itself') }}</option><option value="0" @selected((string) $value('too_high_incident', '1') === '0')>{{ __('Only change the status') }}</option></select><span class="help">{{ __('Like a slow check: the incident closes itself after 3 good reports.') }}</span></div>
    <div class="field"><label for="silent_minutes">{{ __('No report for (minutes)') }}</label><input id="silent_minutes" name="silent_minutes" type="number" min="2" max="1440" value="{{ $value('silent_minutes', 3) }}"><span class="help">{{ __('Then the server counts as down: the agent or the whole machine has stopped.') }}</span></div>
  </div>
  <label class="check"><input type="checkbox" name="show_numbers" value="1" @checked($value('show_numbers', false))> {{ __('Show the numbers on the public page') }}</label>
</div>
