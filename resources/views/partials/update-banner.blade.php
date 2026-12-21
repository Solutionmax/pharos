{{-- The update banner, first thing on every admin screen except Updates itself:
     required (red, cannot be hidden), recommended (amber) or available (blue).
     App\Services\UpdateNotice decides whether there is one and for whom. The summary
     and the version come from the release manifest and are printed escaped, as text. --}}
@php $updateBanner = app(\App\Services\UpdateNotice::class)->banner(auth()->user(), request()); @endphp
@if ($updateBanner)
  @php
    $bannerRequired = $updateBanner['level'] === \App\Services\UpdateNotice::REQUIRED;
    $bannerSecurity = $updateBanner['severity'] !== null;
    $bannerSeverity = match ($updateBanner['severity']) {
        'critical' => __('critical'),
        'high' => __('high'),
        'medium' => __('medium'),
        default => __('low'),
    };
    $bannerId = $updateBanner['dismiss_id'];
  @endphp
  <div class="upd{{ $bannerRequired ? '' : ($bannerSecurity ? ' amber' : ' blue') }}" role="{{ $bannerRequired ? 'alert' : 'status' }}"
       data-upd="{{ $updateBanner['level'] }}" @if ($bannerId) data-note="{{ $bannerId }}" @endif>
    <span class="upd-ic" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">@if ($bannerSecurity)<path d="M12 3l7 3v5c0 4.5-3 8.4-7 10-4-1.6-7-5.5-7-10V6l7-3z"/><path d="M12 8v4"/><path d="M12 15.5v.01"/>@else<path d="M20.5 12a8.5 8.5 0 1 1-2.5-6"/><path d="M20.5 4v5h-5"/>@endif</svg></span>
    <div class="upd-b">
      <span class="upd-k">{{ $bannerRequired ? __('Security update · required') : ($bannerSecurity ? __('Recommended update') : __('Update available')) }}</span>
      <strong class="upd-t">{{ $bannerSecurity
        ? __('Pharos :version closes a :severity severity issue', ['version' => $updateBanner['version'], 'severity' => $bannerSeverity])
        : __('Pharos :version is available', ['version' => $updateBanner['version']]) }}</strong>
      <p class="upd-s">@if ($bannerSecurity){{ $updateBanner['summary'] }} @endif{{ __('You are running :current.', ['current' => $updateBanner['current']]) }}@if ($updateBanner['managed']) {{ __('Update on the Docker host:') }} <span class="mono">{{ \App\Services\UpdateNotice::DOCKER_COMMAND }}</span>@endif</p>
    </div>
    <a class="btn{{ $bannerRequired ? ' danger' : ($bannerSecurity ? '' : ' ghost') }}" href="{{ route('admin.updates') }}">{{ ! $bannerSecurity
      ? __('See what is new')
      : ($updateBanner['self_update'] ? __('Install :version', ['version' => $updateBanner['version']]) : __('How to update')) }}</a>
    @if ($bannerId)
      {{-- The same form and script as a note's "Got it": stored with the user, not in the browser. --}}
      @push('deferred-forms')
        <form id="note-dismiss-{{ $bannerId }}" method="POST" action="{{ route('admin.notes.dismiss', $bannerId) }}" hidden>@csrf</form>
      @endpush
      <button type="submit" form="note-dismiss-{{ $bannerId }}" class="callout-x" aria-label="{{ __('Hide until the next release') }}" title="{{ __('Hide until the next release') }}">×</button>
    @endif
  </div>
@endif
@if (! $updateBanner)
  {{-- Once security support has ended (CRA art. 13(19)): amber, and it can be hidden. The month comes
       from the signed manifest (App\Services\UpdateNotice::support). --}}
  @php $supportBanner = app(\App\Services\UpdateNotice::class)->supportBanner(auth()->user(), request()); @endphp
  @if ($supportBanner)
    <div class="upd amber" role="status" data-upd="support-ended" data-note="{{ $supportBanner['dismiss_id'] }}">
      <span class="upd-ic" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5c0 4.5-3 8.4-7 10-4-1.6-7-5.5-7-10V6l7-3z"/><path d="M12 8v4"/><path d="M12 15.5v.01"/></svg></span>
      <div class="upd-b">
        <span class="upd-k">{{ __('Security support ended') }}</span>
        <strong class="upd-t">{{ __('Pharos no longer receives security fixes') }}</strong>
        <p class="upd-s">{{ __('Security support for Pharos ended in :month.', ['month' => $supportBanner['month']]) }} {{ __('You are running :current.', ['current' => $supportBanner['current']]) }}</p>
      </div>
      @push('deferred-forms')
        <form id="note-dismiss-{{ $supportBanner['dismiss_id'] }}" method="POST" action="{{ route('admin.notes.dismiss', $supportBanner['dismiss_id']) }}" hidden>@csrf</form>
      @endpush
      <button type="submit" form="note-dismiss-{{ $supportBanner['dismiss_id'] }}" class="callout-x" aria-label="{{ __('Hide') }}" title="{{ __('Hide') }}">×</button>
    </div>
  @endif
@endif
