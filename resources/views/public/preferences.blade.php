{{-- What a subscriber hears about: by mail, by webhook or by text. A plain form without JavaScript;
     with it the list folds away under "Every service" and the save bar only shows after a change. --}}
@extends('layouts.public-document')
@php
  $mail = $subscriber instanceof \App\Models\Subscriber && ! $subscriber->isWebhook();
  $every = (bool) old('all_services', $subscriber->all_services);
  $stored = $every ? $components->modelKeys() : array_intersect($subscriber->components->modelKeys(), $components->modelKeys());
  // After a refusal: what was sent, also when that was nothing.
  $chosen = $errors->any() ? (array) old('component_ids', []) : $stored;
  $groups = $components->groupBy(fn ($component) => $component->group->name ?? '');
@endphp
@section('title', $title)
@section('document-class', 'narrow pref')
@push('head')
  <meta name="robots" content="noindex">
  <script @nonce>document.documentElement.classList.add('js')</script>
  <script @nonce src="{{ asset('assets/pharos-preferences.js') }}?v={{ filemtime(public_path('assets/pharos-preferences.js')) }}" defer></script>
@endpush
@section('nav')
<nav class="document-nav"><a class="home" href="{{ \App\Services\PageUrls::route('status') }}">@include('partials.logo', ['size' => 32, 'branding' => app(\App\Services\Branding::class)])</a><a href="{{ \App\Services\PageUrls::route('status') }}">{{ __('Status page') }}</a>@include('partials.theme-toggle')</nav>
@endsection
@section('subtitle')<p>{{ $label }}</p>@endsection
@section('content')
@if(session('saved'))<p class="document-flash" role="status" data-saved>{{ __('Saved. :now.', ['now' => \App\Services\SubscriberPreferences::words($mail, $every, count($chosen), $components->count())]) }}</p>@endif
@if($errors->any())<ul class="document-errors">@foreach($errors->all() as $error)<li>{{ __($error) }}</li>@endforeach</ul>@endif
<form method="POST" action="{{ $action }}" data-preferences
      data-every="{{ \App\Services\SubscriberPreferences::words($mail, true, 0, 0) }}"
      data-some="{{ \App\Services\SubscriberPreferences::words($mail, false, ':n', $components->count()) }}"
      data-none="{{ __('Choose at least one service') }}" data-select="{{ __('Select all') }}" data-clear="{{ __('Clear all') }}">
  @csrf
  <section class="pref-row">
    <div><h2 id="pref-services">{{ __('Services') }}</h2><p class="pref-why">{{ __('What you want to hear about.') }}</p></div>
    <fieldset aria-labelledby="pref-services">
      <label class="pref-opt"><input type="radio" name="all_services" value="1" @checked($every)><span><b>{{ __('Every service') }}</b><small>{{ __('Services added later are included.') }}</small></span></label>
      <label class="pref-opt"><input type="radio" name="all_services" value="0" @checked(! $every)><span><b>{{ __('Only the services I choose') }}</b></span></label>
      <div class="pref-pick{{ $every ? '' : ' on' }}"><div><div class="pref-list">
        @foreach ($groups as $name => $members)
          @if ($name !== '')<p class="pref-group" id="pref-group-{{ $loop->index }}">{{ $name }}</p>@endif
          <div class="pref-services" @if ($name !== '') role="group" aria-labelledby="pref-group-{{ $loop->index }}" @endif>
            @foreach ($members as $component)
              <label><input type="checkbox" name="component_ids[]" value="{{ $component->id }}" @checked(in_array($component->id, $chosen))><span>{{ $component->name }}</span></label>
            @endforeach
          </div>
        @endforeach
        <button type="button" class="pref-all" data-all hidden>{{ __('Select all') }}</button>
      </div></div></div>
    </fieldset>
  </section>
  @if ($mail)
  <section class="pref-row">
    <div><h2>{{ __('What arrives') }}</h2><p class="pref-why">{{ __('One mail per moment.') }}</p></div>
    <div>
      <ol class="pref-line">
        <li class="r"><i></i><b>{{ __('Something breaks') }}</b></li>
        <li class="b"><i></i><b>{{ __('There is news') }}</b></li>
        <li class="g"><i></i><b>{{ __('It is solved') }}</b></li>
      </ol>
      <p class="pref-also">{{ __('You also hear about planned maintenance before it starts.') }}</p>
    </div>
  </section>
  @endif
  @if ($leave)
  <section class="pref-row">
    <div><h2>{{ __('Stop') }}</h2></div>
    <div><a class="pref-leave" href="{{ $leave }}">{{ $mail ? __('Unsubscribe from all mail') : __('Unsubscribe') }}</a><p class="pref-why">{{ __('You can sign up again on the status page whenever you like.') }}</p></div>
  </section>
  @endif
  <div class="pref-save{{ $errors->any() ? ' on' : '' }}"><div><p aria-live="polite"></p><button type="button" class="pref-undo" data-undo hidden>{{ __('Undo') }}</button><button type="submit" class="btn">{{ __('Save preferences') }}</button></div></div>
</form>
@endsection
