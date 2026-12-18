{{-- Plain text: URLs go out raw, an &amp; here breaks the link in a text-only client. --}}
{!! __('Mail works') !!}

{!! __('Hi :name, this is the test message from :source on :brand.', ['name' => $user->name, 'source' => $source, 'brand' => $brand]) !!} {!! $sent !!}

{!! $link !!}
