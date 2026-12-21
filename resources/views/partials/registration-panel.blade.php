{{-- Settings, General: the optional registration of this install (App\Services\Registration). --}}
@php
  $status = $registration['status'];
  $editing = $status === 'none' || request()->query('registration') === 'change' || $errors->hasAny(['registration_domain', 'registration_email']);
@endphp
<div class="panel" id="registration">
  <div class="panel-hd"><h3>{{ __('Registration') }}</h3>
    @if ($status === 'registered')<span class="pill ok reg-tag">{{ __('Registered') }}</span>
    @elseif ($status === 'waiting')<span class="pill w reg-tag">{{ __('Confirm your email') }}</span>
    @else<span class="reg-opt reg-tag">{{ __('Optional') }}</span>@endif
  </div>
  <div class="panel-bd reg">
    @error('registration')<p class="reg-bad" role="alert">{{ __($message) }}</p>@enderror
    @if ($editing)
      <form method="POST" action="{{ route('admin.registration.store') }}">
        @csrf
        <p>{{ __('We email you when a security update for Pharos is out. It also shows us who uses Pharos, and where.') }}
          @if ($status === 'none')<br><b>{{ __('You can skip this.') }}</b> {{ __('Pharos works exactly the same without it.') }}@endif</p>
        <div class="fields">
          <div class="field">
            <label for="registration_domain">{{ __('Status page address') }}</label>
            <input id="registration_domain" name="registration_domain" type="text" required maxlength="253" autocomplete="off" placeholder="status.example.com"
                   value="{{ old('registration_domain', $registration['domain'] ?: $suggestedDomain) }}">
            @error('registration_domain')<span class="help reg-bad">{{ __($message) }}</span>@enderror
          </div>
          <div class="field">
            <label for="registration_email">{{ __('Email for security updates') }}</label>
            <input id="registration_email" name="registration_email" type="email" required maxlength="254" autocomplete="email"
                   value="{{ old('registration_email', $registration['email'] ?: auth()->user()->email) }}">
            @error('registration_email')<span class="help reg-bad">{{ __($message) }}</span>@enderror
          </div>
        </div>
        <span class="help">{{ __('Goes to SolutionMAX, the maker of Pharos: these two fields and your version number. Nothing is sent until you press Register.') }} {{ __('The daily version signal stays anonymous and is not linked to this.') }}</span>
        <div class="actions">
          <button class="btn" type="submit">{{ __('Register') }}</button>
          @if ($status !== 'none')<a class="btn ghost" href="{{ route('admin.settings', ['tab' => 'general']) }}#registration">{{ __('Cancel') }}</a>@endif
        </div>
      </form>
    @else
      <div class="switchrow"><span class="t"><strong>{{ $registration['domain'] }}</strong>
        <span class="s">
          @if ($status === 'waiting') {{ __('We sent a link to :email. Open it and :domain is registered.', $registration) }}
          @else {{ __('Security updates go to :email.', $registration) }} @if ($registration['since']) {{ __('Registered on :date.', ['date' => $registration['since']->translatedFormat('j F Y')]) }} @endif
          @endif
        </span></span></div>
      <span class="help">{{ __('Remove deletes the address and the email from our side right away. Pharos keeps working.') }}</span>
      <div class="actions">
        @if ($status === 'waiting')<form method="POST" action="{{ route('admin.registration.resend') }}">@csrf<button class="btn ghost" type="submit">{{ __('Send again') }}</button></form>@endif
        <a class="btn ghost" href="{{ route('admin.settings', ['tab' => 'general', 'registration' => 'change']) }}#registration">{{ __('Change') }}</a>
        <form method="POST" action="{{ route('admin.registration.destroy') }}">@csrf @method('DELETE')<button class="btn ghost reg-bad" type="submit">{{ __('Remove registration') }}</button></form>
      </div>
    @endif
  </div>
</div>
