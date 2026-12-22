{{-- The third channel. Texts have screens of their own: a Twilio account, and people to choose.
     Off with people on the list the way in stays, so they can still be removed. --}}
@php
  $mayAdminister = auth()->user()->canAdministerPage(app(\App\Services\PageContext::class)->id());
  $toPeople = $texts['on'] || $texts['kept'];
@endphp
<div class="switchrow" id="channel-text">
  <span class="t" style="flex:1 1 300px">
    <strong>{{ __('Text message') }} <span class="ix-state {{ $texts['on'] ? 'ok' : 'off' }}">{{ $texts['on'] ? __('On') : __('Off') }}</span>
      @if (! $texts['on'])@if ($texts['available'])<span class="pro">{{ \App\Support\LicencePlan::PLANS['supported']['name'] }}</span>@else<a class="pro" href="{{ route('admin.branding') }}#plan">{{ \App\Support\LicencePlan::PLANS['supported']['name'] }}</a>@endif @endif</strong>
    <span class="s">@if ($texts['on']){{ trans_choice(':count person.|:count people.', $texts['people']) }} {{ __(':used of :limit texts this month.', ['used' => $texts['used'], 'limit' => $texts['limit']]) }}@else{{ __('Only when an incident is reported, and when it is resolved.') }}@endif</span>
    @if ($texts['on'] && ! $texts['available'])<span class="s" style="color:var(--amber-ink)">{{ __('Your plan no longer includes text messages. Texts keep going out; once you switch them off they cannot be switched on again.') }}</span>@endif
  </span>
  @if ($toPeople)
    <a class="btn ghost" style="margin-left:auto" href="{{ \App\Services\PageUrls::route('admin.subscribers.texts') }}" aria-label="{{ __('Manage text messages') }}">{{ __('Manage') }}</a>
  @elseif ($texts['available'] && $mayAdminister)
    <a class="btn" style="margin-left:auto" href="{{ \App\Services\PageUrls::route('admin.subscribers.texts.settings') }}" aria-label="{{ __('Set up text messages') }}">{{ __('Set up') }}</a>
  @endif
</div>
