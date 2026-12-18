@extends('mail.layout')
@section('body')
<p style="margin:0 0 14px;font-size:20px;font-weight:700;letter-spacing:-.02em">{{ __('Mail works') }}</p>
<p style="margin:0 0 14px">{{ __('Hi :name, this is the test message from :source on :brand.', ['name' => $user->name, 'source' => $source, 'brand' => $brand]) }}
  {{ $sent }}</p>
<p style="margin:0;font-size:13px;color:#667085">{{ __('Nothing else to do.') }}</p>
@endsection
