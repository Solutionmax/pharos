{{-- Overview, "Get this page ready": the optional last step. Skipping it is fine, and it says so. --}}
@php $settings = route('admin.settings', ['tab' => 'general', 'registration' => 'change']).'#registration'; @endphp
@if ($registration['status'] === 'registered')
  <li class="done registered">
    <div><h4>{{ __('Register this install') }} <span class="sr-only">{{ __('(done)') }}</span></h4>
      <p>{{ __(':domain is registered. Security updates go to :email.', $registration) }}</p></div>
    <a class="btn ghost" href="{{ $settings }}">{{ __('Change') }}</a>
  </li>
@elseif ($registration['status'] === 'waiting')
  <li class="wait">
    <div><h4>{{ __('Confirm your email') }}</h4>
      <p>{{ __('We sent a link to :email. Open it and :domain is registered.', $registration) }}</p></div>
    <form method="POST" action="{{ route('admin.registration.resend') }}">@csrf<button class="btn ghost" type="submit">{{ __('Send again') }}</button></form>
  </li>
@else
  <li class="optional">
    <div><h4>{{ __('Register this install') }} <span class="reg-opt">{{ __('Optional') }}</span></h4>
      <p>{{ __('We email you when a security update is out. You can skip this: Pharos works the same without it.') }}</p></div>
    <a class="btn ghost" href="{{ $settings }}">{{ __('Register') }}</a>
  </li>
@endif
