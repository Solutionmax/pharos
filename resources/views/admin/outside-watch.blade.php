@extends('layouts.admin')
@section('title', __('Outside watch'))
@push('head-assets')
<link rel="stylesheet" href="{{ asset('assets/pharos-branding.css') }}?v={{ @filemtime(public_path('assets/pharos-branding.css')) }}">
@if ($response)
<link rel="stylesheet" href="{{ asset('assets/pharos-chart.css') }}?v={{ @filemtime(public_path('assets/pharos-chart.css')) }}">
<script @nonce defer src="{{ asset('assets/pharos-chart.js') }}?v={{ @filemtime(public_path('assets/pharos-chart.js')) }}"></script>
@endif
@endpush
@section('content')
@php
  $state = $watch['state'];
  $isSet = $state !== 'off';
  $orderUrl = (string) config('pharos.watch_order_url');
  $watchUrl = (string) config('pharos.watch_url');
  $price = \App\Support\LicencePlan::OUTSIDE_WATCH;
  $included = $plan->multiPage;
  $isOurs = $isSet && $ours;
  // Someone on another service can come over, so the link stays until the address is one of ours.
  $canGet = ! $isOurs && $watchUrl !== '' && ($included || $orderUrl !== '');
  $cardGets = $canGet && $included && ! $isSet && $orderUrl !== '';

  // Which card is theirs: the licence brings a watch, the address is one of ours, or neither.
  $at = $included ? 'supported' : ($isOurs ? 'watch' : 'free');
  $top = \App\Support\LicencePlan::PLANS[$included ? $plan->current() : 'supported'];
  $cards = [
    'free' => ['name' => __('This server only'), 'term' => __('Always'), 'has' => true, 'includes' => ['Checks your services', 'Mails your subscribers', 'Takes the address of another heartbeat service']],
    'watch' => ['name' => __('Outside watch'), 'term' => __(':month a month · :year a year', $price), 'has' => $at !== 'free', 'includes' => ['Mail when this server goes quiet', 'Opens your status page from our server, every minute', 'Tells you 14 days before your certificate expires']],
    'supported' => ['name' => $top['name'], 'term' => __($top['term']), 'has' => $included, 'includes' => [\App\Support\LicencePlan::WATCH_INCLUDED, ...array_diff($top['includes'], [\App\Support\LicencePlan::WATCH_INCLUDED])]],
  ];

  if ($watch['at']) {
      $facts = [
          'time' => $watch['at']->isSameDay(\App\Services\Clock::now()) ? $watch['at']->format('H:i:s') : $watch['at']->translatedFormat('j M H:i:s'),
          'status' => $watch['code'], 'ms' => $watch['ms'],
      ];
      $last = match (true) {
          $watch['reason'] !== null => __('Check in failed :time', $facts),
          $state === 'failed' => __('Check in failed :time · answered :status in :ms ms', $facts),
          default => __('Last check in :time · answered :status in :ms ms', $facts),
      };
      $note = match ($watch['reason']) {
          'refused' => __('The address does not resolve or is not on the public internet.'),
          'unreadable' => __('The saved address cannot be read. Set it again.'),
          'no_answer' => __('No answer within :seconds seconds, the connection failed, or the answer was too large.', ['seconds' => \App\Services\OutsideWatch::TIMEOUT_SECONDS]),
          default => $ours && $watch['code'] === 404 ? __('Copy the address again from your watch.') : null,
      };
  }
@endphp

@include('partials.pagehead', [
  'crumbs' => ['Outside watch'], 'crumbScope' => 'installation',
  'title' => __('Outside watch'),
  'sub' => __('Mail from outside when this server goes quiet'),
])

<section class="panel bx-plan ow" aria-labelledby="ow-title">
  <div class="panel-hd">
    <h3 id="ow-title">{{ __('Your watch') }}</h3>
    <span class="bx-planname">{{ match (true) {
      $at !== 'free' => $cards[$at]['name'],
      $isSet => __('Another service'),
      default => __('Not watched'),
    } }}</span>
  </div>
  <div class="panel-bd">
    <div class="bx-term {{ ['ok' => 'ok', 'failed' => 'warn', 'stale' => 'warn'][$state] ?? '' }}">
      @switch ($state)
        @case ('ok')
          <p><b>{{ __('Checking in, about every minute.') }}</b> {{ $last }}</p>
          @break
        @case ('failed')
          <p><b>{{ $last }}</b> {{ $note }}</p>
          @break
        @case ('stale')
          <p><b>{{ __('The scheduler has not finished a run in the last :minutes minutes. Look there first.', ['minutes' => \App\Services\OutsideWatch::RECENT_MINUTES]) }}</b> <a href="{{ route('admin.system-monitoring') }}">{{ __('Scheduler and backups') }}</a></p>
          <p>{{ $last }}</p>
          @break
        @case ('waiting')
          <p><b>{{ __('The address is saved.') }}</b> {{ __('The scheduler checks in after its next run, about every minute.') }}</p>
          @break
        @default
          @if ($included)
            <p><b>{{ __('Outside watch comes with your licence.') }}</b> {{ __('Get your address, paste it below, and you hear it when this server goes quiet.') }}</p>
          @else
            <p><b>{{ __('Nobody watches this server.') }}</b> {{ __('When it stops, Pharos cannot tell you: from the inside everything just looks quiet.') }}</p>
          @endif
      @endswitch
    </div>

    @if ($orderUrl !== '')
      {{-- The ladder of Branding, with the steps that matter here. --}}
      <div class="pl" role="list" aria-label="{{ __('Outside watch') }}">
        @foreach ($cards as $key => $card)
          <div class="pl-c {{ $card['has'] ? 'has' : '' }} {{ $at === $key ? 'at' : '' }}" role="listitem" data-card="{{ $key }}" @if ($at === $key) aria-current="true" @endif>
            @if ($at === $key)<span class="pl-now">{{ __('Current') }}</span>@endif
            <strong>{{ $card['name'] }}</strong>
            <span class="pl-term">{{ $card['term'] }}</span>
            <ul>
              @foreach ($card['includes'] as $line)<li>{{ __($line) }}</li>@endforeach
            </ul>
            @if ($at === $key && $isSet)
              <span class="{{ in_array($state, ['failed', 'stale'], true) ? 'pl-ended' : 'pl-own' }}">{{ \App\Services\OutsideWatch::label($state) }}</span>
            @elseif ($at === $key && $cardGets)
              <a class="btn" href="{{ $watchUrl }}" target="_blank" rel="noopener">{{ __('Get your address') }}</a>
            @elseif ($card['has'])
              <span class="pl-own">{{ $key === 'watch' ? __('Included in your plan') : __('Included') }}</span>
            @elseif ($key === 'watch')
              <a class="btn" href="{{ $orderUrl }}" target="_blank" rel="noopener">{{ __('Order :plan', ['plan' => $card['name']]) }}</a>
            @else
              {{-- Branding knows how this installation orders: in place, or in the shop. --}}
              <a class="btn ghost" href="{{ route('admin.branding') }}#plan">{{ __('Order :plan', ['plan' => $card['name']]) }}</a>
            @endif
          </div>
        @endforeach
      </div>
    @endif

    <form method="POST" action="{{ route('admin.outside-watch.save') }}" class="pk ow-address">
      @csrf @method('PUT')
      <div class="pk-txt">
        <p class="pk-hd"><strong><label for="ow-address">{{ __('Check in address') }}</label></strong><span class="pl-term">{{ $isSet ? __('Saved') : __('Not set') }}</span></p>
        <p id="ow-help">{{ __('The scheduler opens this address after every run. No names, checks or data go with it.') }}</p>
      </div>
      <div class="ow-in">
        <input id="ow-address" name="address" type="url" maxlength="2000" value="{{ $address }}" placeholder="https://" autocomplete="off" spellcheck="false" aria-describedby="ow-help" @error('address') aria-invalid="true" @enderror>
        <button class="btn ghost" type="submit">{{ __('Save') }}</button>
      </div>
    </form>

    <div class="bx-plan-act">
      <a class="linkbtn" href="{{ config('pharos.docs_url') }}#outside-watch" target="_blank" rel="noopener">{{ __('How it works') }}</a>
      <div class="ow-acts">
        @if ($isSet)
          <form method="POST" action="{{ route('admin.outside-watch.save') }}"
                data-confirm-title="{{ __('Turn off Outside watch?') }}"
                data-confirm="{{ __('Nothing checks in from here any more. Pause the watch at the other end first, or it reports that this server went quiet.') }}"
                data-confirm-action="{{ __('Turn off') }}">
            @csrf @method('PUT')<input type="hidden" name="address" value=""><button class="linkbtn" type="submit">{{ __('Turn off') }}</button>
          </form>
          <form method="POST" action="{{ route('admin.outside-watch.check-in') }}">@csrf<button class="btn ghost" type="submit">{{ __('Check in now') }}</button></form>
        @endif
        @if ($isOurs)
          <a class="btn ghost" href="{{ $watchUrl }}" target="_blank" rel="noopener">{{ __('Open your watch') }}</a>
        @elseif ($canGet && ! $cardGets)
          <a class="btn ghost" href="{{ $watchUrl }}" target="_blank" rel="noopener">{{ $included ? __('Get your address') : __('Already ordered? Get your address') }}</a>
        @endif
      </div>
    </div>
  </div>
</section>
@if ($response)
  <div class="ow-response">@include('partials.latency-chart', ['drawn' => $response])</div>
@endif
@endsection
