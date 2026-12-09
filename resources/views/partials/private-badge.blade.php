{{-- Private pages wear violet: no status uses it, so the badge never reads as a warning. --}}
@if ($badgePage->is_private)
  <span class="priv-badge" title="{{ __('Private: only people with the password can open it') }}">@include('partials.icon', ['name' => 'lock', 'size' => 11]){{ __('Private') }}</span>
@endif
