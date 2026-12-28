{{-- "Get notified" by text: a number, the code sent to it, done. Three steps on the server, so it
     works without a script. A number is never refilled or shown whole: "phone" is not flashed
     (bootstrap/app.php), and the later steps have its last four digits only. --}}
@php
  $textDone = session('text_done');
  $textWaiting = $textDone ? null : app(\App\Services\TextSignUp::class)->masked();
  $textAction = \App\Services\PageUrls::route('subscribe.text');
  $textToken = \App\Services\PageUrls::route('subscribe.token');
@endphp
<div class="sub-text">
@if ($textDone)
  <div class="tx" role="status">
    <p class="yes"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg><b>{{ __('You are subscribed') }}</b></p>
    <p>{{ __(':number gets a text when an incident is reported, and when it is resolved.', ['number' => $textDone['number']]) }}</p>
    <span class="fine">{{ __('Answer STOP to any text to end it.') }}@if ($modules['page.show_services'] && $textDone['services']) <a class="lk" href="{{ $textDone['services'] }}">{{ __('Choose services') }}</a>@endif</span>
  </div>
@elseif ($textWaiting)
  <form class="tx" method="POST" action="{{ \App\Services\PageUrls::route('subscribe.text.confirm') }}" data-token-url="{{ $textToken }}">
    @csrf
    <p>{{ __('We sent a code to :number.', ['number' => $textWaiting]) }}</p>
    <label for="sub-code">{{ __('Code from the text') }}</label>
    <span class="field">
      <input id="sub-code" name="text_code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" title="{{ __('6 digits') }}" placeholder="{{ __('6 digits') }}" required @error('text_code') aria-invalid="true" aria-describedby="sub-code-error" @enderror>
      <button class="go" type="submit">{{ __('Confirm') }}</button>
    </span>
    @error('text_code')<span class="err" id="sub-code-error" role="alert">{{ $message }}</span>@enderror
  </form>
  <form class="tx" method="POST" action="{{ $textAction }}" data-token-url="{{ $textToken }}">
    @csrf
    <span class="fine">{!! __('The code works for :minutes minutes. :again or :other.', [
      'minutes' => \App\Services\TextSignUp::MINUTES,
      'again' => session('text_again') ? '<span role="status">'.e(__('New code sent')).'</span>' : '<button type="submit" class="lk" name="do" value="again">'.e(__('Send a new code')).'</button>',
      'other' => '<button type="submit" class="lk" name="do" value="other">'.e(__('use another number')).'</button>',
    ]) !!}</span>
  </form>
@else
  <form class="tx" method="POST" action="{{ $textAction }}" data-token-url="{{ $textToken }}">
    @csrf
    <p>{{ __('Get a text when an incident is reported, and when it is resolved.') }}</p>
    <label for="sub-phone">{{ __('Mobile number, with country code') }}</label>
    <span class="field">
      <input id="sub-phone" name="phone" type="tel" required maxlength="32" autocomplete="tel" placeholder="+31 6 12345678" @error('phone') aria-invalid="true" aria-describedby="sub-phone-error" @enderror>
      <button class="go" type="submit">{{ __('Send code') }}</button>
    </span>
    <input class="hp" name="website" type="text" tabindex="-1" autocomplete="off" aria-hidden="true">
    @error('phone')<span class="err" id="sub-phone-error" role="alert">{{ $message }}</span>@enderror
    @error('component_ids')<span class="err" role="alert">{{ $message }}</span>@enderror
    <input type="hidden" name="all_services" value="0">
    <label><input type="checkbox" name="all_services" value="1" checked> {{ __('All services') }}</label>
    @if ($modules['page.show_services'])
    <details><summary>{{ __('Choose services') }}</summary>
    @foreach (\App\Services\PublicComponents::query()->orderBy('position')->orderBy('id')->get() as $subscriptionComponent)
      <label><input type="checkbox" name="component_ids[]" value="{{ $subscriptionComponent->id }}"> {{ $subscriptionComponent->name }}</label>
    @endforeach
    </details>
    @endif
    <span class="fine">{{ __('We text you a code first.') }}</span>
  </form>
@endif
</div>
