{{-- The last step of the installer: the same registration as under Settings, in the installer's look. --}}
@if ($registration['status'] !== 'none')
<section class="pi-card rg rg-ok" role="status"><div class="pi-bd">
  <div class="rg-hd"><h2>{{ __('Check your inbox') }}</h2></div>
  <p>{!! __('We sent a link to :email. Open it to confirm, and :domain is registered.', ['email' => '<b>'.e($registration['email']).'</b>', 'domain' => '<b>'.e($registration['domain']).'</b>']) !!} {{ __('No need to wait for it: you can open Pharos now.') }}</p>
</div></section>
@else
<section class="pi-card rg" aria-labelledby="rg-title"><form class="pi-bd" method="POST" action="{{ route('admin.registration.store') }}">
  @csrf
  <input type="hidden" name="installing" value="1">
  <div class="rg-hd"><h2 id="rg-title">{{ __('Register this install') }}</h2><span class="opt">{{ __('Optional') }}</span></div>
  <p>{{ __('We email you when a security update for Pharos is out. It also shows us who uses Pharos, and where.') }}</p>
  <p><b>{{ __('You can skip this.') }}</b> {{ __('Pharos works exactly the same without it, and you can still register later from the Overview or Settings.') }}</p>
  @error('registration')<p class="pi-err" role="alert">{{ __($message) }}</p>@enderror
  <div class="pi-grid">
    <div class="pi-field">
      <label for="registration_domain">{{ __('Status page address') }}</label>
      <input class="pi-inp" id="registration_domain" name="registration_domain" type="text" required maxlength="253" autocomplete="off" placeholder="status.example.com"
             value="{{ old('registration_domain', $suggestedDomain) }}" @error('registration_domain') aria-invalid="true" @enderror>
      @error('registration_domain')<span class="pi-err">{{ __($message) }}</span>
      @else @if ($suggestedDomain === '')<span class="pi-help">{{ __('Pharos runs on :host, so we cannot fill this in for you. Use the address your visitors open.', ['host' => $address]) }}</span>@endif
      @enderror
    </div>
    <div class="pi-field">
      <label for="registration_email">{{ __('Email for security updates') }}</label>
      <input class="pi-inp" id="registration_email" name="registration_email" type="email" required maxlength="254" autocomplete="email"
             value="{{ old('registration_email', auth()->user()->email) }}" @error('registration_email') aria-invalid="true" @enderror>
      @error('registration_email')<span class="pi-err">{{ __($message) }}</span>@enderror
    </div>
  </div>
  <div class="rg-ft">
    <span class="pi-help">{{ __('Goes to SolutionMAX, the maker of Pharos: these two fields and your version number. Nothing is sent until you press Register.') }} {{ __('You can remove it any time under Settings.') }}</span>
    <button class="pi-btn rg-btn" type="submit">{{ __('Register') }}</button>
  </div>
</form></section>
@endif
