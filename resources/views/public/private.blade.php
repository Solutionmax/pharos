{{--
  The lock screen of a private page (PrivatePageController), in the shell of the
  error pages: the card on one side, the wall on the other. It names nothing of
  the page, not its name, logo or favicon: the brand of a page made for one
  customer names that customer. Theme and colour are the page's own; with the
  credit hidden nothing names Pharos either. Works without JavaScript.

  Takes: $inside (this browser holds a pass), $to, $action, $home.
--}}
@php
  $lockTheme = $branding->theme();
  $whiteLabel = $branding->creditHidden();
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @if ($lockTheme !== 'system') data-theme="{{ $lockTheme }}" @endif>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
@include('partials.theme-early', ['theme' => $lockTheme])
<title>{{ __('Private status page') }}</title>
@unless ($whiteLabel)<link rel="icon" href="{{ $branding->builtInAssetUrl('pharos-favicon.svg') }}">@endunless
<link rel="stylesheet" href="{{ asset('fonts/fonts.css') }}">
@include('partials.tokens')
<style>
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:var(--sans);font-size:15px;line-height:1.6;-webkit-font-smoothing:antialiased}
h1,p{margin:0}
:focus-visible{outline:2px solid var(--brand);outline-offset:3px;border-radius:6px}
/* A closed wall: every cell off, the line flat. */
.pa-grid{--pa-cell:var(--pa-cell-off)}
.pa .flash{background:var(--green-soft);color:var(--green-ink)}
.pa-err{background:var(--red-soft);color:var(--red-ink)}
.pv-actions{display:flex;flex-direction:column;gap:12px}
.pa-brand img{height:26px;width:auto}
.pa-brand .pv-dark{display:none}
:root[data-theme="dark"] .pa-brand .pv-light{display:none}
:root[data-theme="dark"] .pa-brand .pv-dark{display:block}
</style>
<link rel="stylesheet" href="{{ asset('assets/pharos-auth.css') }}?v={{ @filemtime(public_path('assets/pharos-auth.css')) }}">
</head>
<body>
<div class="pa" data-private-lock>
  <main class="pa-side">
    <div class="pa-body">
      <div class="pa-brand">
        @unless ($whiteLabel)
          <img class="pv-light" src="{{ $branding->builtInAssetUrl('pharos-logo.svg') }}" alt="Pharos" width="86" height="26">
          <img class="pv-dark" src="{{ $branding->builtInAssetUrl('pharos-logo-white.svg') }}" alt="Pharos" width="86" height="26">
        @endunless
        <svg class="pa-trace" viewBox="0 0 120 28" aria-hidden="true" focusable="false"><path d="M0 14h34l6-10 8 20 7-14 5 4h60"/></svg>
      </div>
      <p class="pa-kicker"><i aria-hidden="true"></i>{{ __('Private status page') }}</p>

      @if ($inside)
        <h1 class="pa-h1">{{ __('You are in') }}</h1>
        <p class="pa-lede">{{ __('This browser has the password for this status page. Sign out to close the page again on this device.') }}</p>
        <form class="pa-form pv-actions" method="POST" action="{{ $action }}">
          @csrf
          @method('DELETE')
          <a class="pa-ghost" href="{{ $home }}">{{ __('Open the status page') }}</a>
          <button class="pa-btn" type="submit"><span class="pa-btn-lbl">{{ __('Sign out') }}</span></button>
        </form>
      @else
        <h1 class="pa-h1">{{ __('Enter the password') }}</h1>
        <p class="pa-lede">{{ __('Only invited people can open this status page. The password comes from whoever invited you.') }}</p>
        @if (session('status'))<div class="flash" role="status">{{ session('status') }}</div>@endif
        @error('password')<div class="pa-err" role="alert" id="page-password-error">{{ __($message) }}</div>@enderror
        <form class="pa-form" method="POST" action="{{ $action }}">
          @csrf
          <input type="hidden" name="to" value="{{ $to }}">
          <div @class(['pa-fl', 'pa-fl-pw', 'is-bad' => $errors->has('password')])>
            <input id="page-password" name="password" type="password" placeholder=" " required autofocus maxlength="255" autocomplete="current-password" @error('password') aria-invalid="true" aria-describedby="page-password-error" @enderror>
            <label for="page-password">{{ __('Password') }}</label>
          </div>
          <button class="pa-btn" type="submit"><span class="pa-btn-lbl">{{ __('Open the status page') }}</span></button>
        </form>
      @endif
    </div>
    <footer class="pa-foot">
      @unless ($whiteLabel)
        <a href="{{ config('pharos.docs_url') }}" target="_blank" rel="noopener">{{ __('Documentation') }}</a>
        <span>{{ __('Powered by Pharos') }}</span>
      @endunless
    </footer>
  </main>

  {{-- The wall: cells drawn by CSS, a flat line, and the host that was asked for. --}}
  <aside class="pa-wall" aria-hidden="true" data-nf-scene>
    <div class="pa-grid"></div>
    <svg class="pa-ekg" viewBox="0 0 1200 140" preserveAspectRatio="none" focusable="false">
      <path class="pa-ekg-glow" d="M0 70L404 70L410 64L416 58L422 68L428 86L434 70L1200 70"/>
      <path class="pa-ekg-line" d="M0 70L404 70L410 64L416 58L422 68L428 86L434 70L1200 70"/>
    </svg>
    <div class="pa-cap">
      <p class="pa-cap-line">{{ __('Every check runs.') }} <em>{{ __('For invited people only.') }}</em></p>
      <p class="pa-cap-kinds"><b class="nf-path">{{ \Illuminate\Support\Str::limit(request()->getHost(), 60) }}</b><span>{{ __('private page') }}</span></p>
    </div>
  </aside>
</div>
</body>
</html>
