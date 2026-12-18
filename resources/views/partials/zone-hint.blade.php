{{-- Where times are typed: which zone they mean. Personal zones say so, and name the zone customers read. --}}
@php
  $zoneShown = \App\Services\Clock::timezone();
  $zoneInstall = \App\Services\Clock::installationTimezone();
@endphp
<span class="{{ $class ?? 'help' }}" data-zone-hint>@php($zoneWords = ['zone' => $zoneShown, 'offset' => \App\Services\Clock::offsetLabel($zoneShown), 'install' => $zoneInstall]){{ $zoneShown !== $zoneInstall ? __('Times shown in :zone (:offset), your own zone. Customers see :install.', $zoneWords) : __('Times shown in :zone (:offset).', $zoneWords) }}</span>
