{{-- Refused: a role that may not do this, or a limit. Our own abort() reasons are written for people; the framework's default is not. --}}
@php
  $reason = isset($exception) ? trim((string) $exception->getMessage()) : '';
@endphp
@include('errors.shell', [
  'code' => 403,
  'title' => __('Not allowed'),
  'heading' => __('This is not open to you'),
  'lede' => $reason !== '' && $reason !== 'This action is unauthorized.' ? __($reason) : __('You do not have access to this address.'),
  'caption' => [__('The page is there.'), __('Just not for this account.')],
])
