{{-- A throttle said no: too many requests from one address in a short time. --}}
@php
  // Some limits count per hour (webhook sign ups): say the wait the throttle gave.
  $minutes = (int) ceil(((int) (isset($exception) && method_exists($exception, 'getHeaders') ? ($exception->getHeaders()['Retry-After'] ?? 60) : 60)) / 60);
@endphp
@include('errors.shell', [
  'code' => 429,
  'title' => __('Too many requests'),
  'heading' => __('Slow down for a moment'),
  'lede' => $minutes > 1
    ? __('Too many requests came from your address in a short time. Try again in :minutes minutes.', ['minutes' => $minutes])
    : __('Too many requests came from your address in a short time. Wait a minute, then try again.'),
  'caption' => [__('Still here.'), __('Just catching our breath.')],
  'retry' => true,
])
