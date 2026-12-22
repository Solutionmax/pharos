@extends('layouts.admin')
@section('title', __('Text messages'))
@section('own-errors', '1')
@push('head-assets')<link rel="stylesheet" href="{{ asset('assets/pharos-texts.css') }}?v={{ @filemtime(public_path('assets/pharos-texts.css')) }}">@endpush
@section('content')
@php
  $subscribers = \App\Services\PageUrls::route('admin.subscribers');
  $mode = old('mode', $everyone ? 'all' : 'some');
  $limitOpen = $errors->hasAny(['text_limit', 'text_countries']);
@endphp
@include('partials.pagehead', [
  'title' => __('Text messages'),
  'sub' => __('One text when an incident is reported, and one when it is resolved'),
  'back' => ['url' => $subscribers, 'label' => 'Subscribers'],
])

<form class="txt-one" method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.texts.settings.update') }}">
  @csrf @method('PUT')
  @if ($lapsed)<p class="txt-lapsed">{{ __('Your plan no longer includes text messages. Texts keep going out; once you switch them off they cannot be switched on again.') }}</p>@endif
  <fieldset><legend>{{ __('Who gets texts?') }}</legend>
    <label class="txt-opt"><input type="radio" name="mode" value="some" @checked($mode !== 'all')><b>{{ __('Only people I choose') }}</b><span>{{ __('For example customers with an SLA, or your own team.') }}</span></label>
    <label class="txt-opt"><input type="radio" name="mode" value="all" @checked($mode === 'all')><b>{{ __('Everyone who signs up') }}</b><span>{{ __('Visitors can leave their number on the status page.') }}</span></label>
    @error('mode')<span class="help txt-bad" role="alert">{{ $message }}</span>@enderror
  </fieldset>
  <div><h3>{{ __('Your Twilio account') }}</h3>
    <div class="field"><label for="text-sid">{{ __('Account SID') }}</label><input id="text-sid" name="text_sid" type="text" required maxlength="34" autocomplete="off" spellcheck="false" value="{{ old('text_sid', $sid) }}" @error('text_sid') aria-invalid="true" aria-describedby="text-sid-error" @enderror>
      @error('text_sid')<span class="help txt-bad" id="text-sid-error" role="alert">{{ $message }}</span>@enderror</div>
    {{-- Never filled in: a stored token is not shown again, and empty keeps it. --}}
    <div class="field"><label for="text-token">{{ __('Auth token') }}</label><input id="text-token" name="text_token" type="password" maxlength="128" autocomplete="new-password" @if ($hasToken) placeholder="{{ __('Unchanged') }}" @else required @endif @error('text_token') aria-invalid="true" aria-describedby="text-token-error" @enderror>
      @error('text_token')<span class="help txt-bad" id="text-token-error" role="alert">{{ $message }}</span>@enderror</div>
    <div class="field"><label for="text-from">{{ __('Twilio number') }}</label><input id="text-from" name="text_from" type="tel" required maxlength="32" autocomplete="off" value="{{ old('text_from', $from) }}" @error('text_from') aria-invalid="true" aria-describedby="text-from-error" @enderror>
      @error('text_from')<span class="help txt-bad" id="text-from-error" role="alert">{{ $message }}</span>@enderror</div>
  </div>
  <details class="txt-more" @if ($limitOpen) open @endif><summary>{{ __('Monthly limit') }} <span>{{ trans_choice(':count text|:count texts', $limit) }}</span></summary><div>
    <div class="field"><label for="text-limit">{{ __('Texts per month, at most') }}</label><input id="text-limit" name="text_limit" type="number" min="1" max="1000000" required value="{{ old('text_limit', $limit) }}"><span class="help">{{ __('Then texts stop until the 1st, and you get an email.') }}</span>
      @error('text_limit')<span class="help txt-bad" role="alert">{{ $message }}</span>@enderror</div>
    <div class="field txt-countries"><label for="text-countries">{{ __('Countries that can sign up') }}</label><input id="text-countries" name="text_countries" type="text" maxlength="255" autocomplete="off" placeholder="+31, +32, +49" value="{{ old('text_countries', $countries) }}">
      @error('text_countries')<span class="help txt-bad" role="alert">{{ $message }}</span>@enderror</div>
  </div></details>
  <div class="txt-acts"><button class="btn" type="submit">{{ $on ? __('Save') : __('Save and switch on') }}</button><a class="btn ghost" href="{{ $on ? \App\Services\PageUrls::route('admin.subscribers.texts') : $subscribers }}">{{ __('Cancel') }}</a>@if ($on)<button class="btn ghost push" type="submit" form="texts-off">{{ __('Switch off') }}</button>@endif</div>
</form>
@if ($on)<form id="texts-off" method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.texts.settings.off') }}">@csrf</form>@endif
<script @nonce>
// The countries start with the sender's own, for as long as nobody typed any. The server does the same with an empty field.
(function () {
  var from = document.getElementById('text-from'), countries = document.getElementById('text-countries'), code = new RegExp(@json(\App\Support\PhoneNumber::CALLING_CODE));
  if (countries.value !== '') return;
  var own = true;
  countries.addEventListener('input', function () { own = false; });
  from.addEventListener('input', function () {
    var match = own && from.value.replace(/^00/, '+').replace(/[^+\d]/g, '').match(code);
    if (own) countries.value = match ? match[0] : '';
  });
})();
</script>
@endsection
