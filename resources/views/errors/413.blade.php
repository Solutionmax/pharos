{{-- A form above PHP's post_max_size: PHP drops all of it before Pharos runs, so
     nothing was saved and there is no session to send a message back with. --}}
@php
  $previous = url()->previous();
  // Back to the form, only when it was on this site.
  $sameSite = str_starts_with($previous, request()->getSchemeAndHttpHost().'/');
@endphp
@include('errors.shell', [
  'code' => 413,
  'title' => __('Upload too large'),
  'heading' => __('That upload is too large'),
  'lede' => __('This server accepts files up to :size, so nothing was saved. Go back and choose a smaller file.', ['size' => \App\Support\UploadLimit::human(\App\Support\UploadLimit::server())]),
  'caption' => [__('Nothing was saved.'), __('Try a smaller file.')],
  ...($sameSite ? ['back' => ['url' => $previous, 'label' => __('Go back')]] : []),
])
