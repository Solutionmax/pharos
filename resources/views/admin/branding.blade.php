@extends('layouts.admin')
@section('title', __('Branding'))
@push('head-assets')
<link rel="stylesheet" href="{{ asset('assets/pharos-branding.css') }}?v={{ @filemtime(public_path('assets/pharos-branding.css')) }}">
@endpush
@section('content')
@php
  $page = app(\App\Services\PageContext::class)->page();
  $isAdmin = auth()->user()->isAdmin();
  $buyUrl = config('pharos.buy_url');
  $licensed = $plan->brandPack;

  // The limits printed next to each drop zone come from the validator's own table.
  $typeNames = ['png' => 'PNG', 'jpg' => 'JPG', 'jpeg' => 'JPG', 'webp' => 'WebP', 'ico' => 'ICO'];
  $typeMimes = ['png' => ['image/png'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'webp' => ['image/webp'], 'ico' => ['image/x-icon', 'image/vnd.microsoft.icon', '.ico']];
  $hint = function (array $spec) use ($typeNames): string {
      $names = array_values(array_unique(array_map(fn ($ext) => $typeNames[$ext] ?? strtoupper($ext), $spec['mimes'])));
      $last = array_pop($names);
      $types = $names === [] ? $last : __(':list or :last', ['list' => implode(', ', $names), 'last' => $last]);

      return __(':types. Up to :kb KB, at most :width × :height pixels.', ['types' => $types, 'kb' => $spec['max_kb'], 'width' => $spec['max_width'], 'height' => $spec['max_height']]);
  };
  $accept = fn (array $spec): string => implode(',', array_values(array_unique(array_merge(...array_map(fn ($ext) => $typeMimes[$ext] ?? [], $spec['mimes'])))));

  $multiUsed = $plan->pageLimit
      ? __(':active of :limit pages in use', ['active' => $plan->activePages, 'limit' => $plan->pageLimit])
      : trans_choice(':count page in use, no limit|:count pages in use, no limit', $plan->activePages);
  $termEnds = $plan->expiresAt?->translatedFormat('j F Y');
  $keepsBrand = $plan->signed(\App\Services\License::FEATURE_BRAND_PACK);
  // What stands under a plan this installation has.
  $yearly = ($termEnds && ! $plan->expired ? __('Until :date', ['date' => $termEnds]).' · ' : '').$multiUsed;
  $owned = [
      'free' => __('Included'),
      'brand_pack' => $plan->expired ? __('Active, kept') : __('Active').' · '.__('no end date'),
      'supported' => $yearly,
      'commercial' => $yearly,
  ];
@endphp

@include('partials.pagehead', [
  'crumbs' => ['Appearance', 'Branding'],
  'title' => __('Branding'),
  'sub' => __('How this status page introduces itself: in the browser, on the page and in email'),
])

@include('partials.page-context', [
  'contextTitle' => __('Branding for'),
  'contextHelp' => __('Name, colour and images apply to this page only. Nothing is inherited from the default page: a new page starts with the Pharos defaults.'),
])

<script @nonce type="application/json" id="bx-config">{!! json_encode([
  'licensed' => $licensed,
  'defaults' => $defaults,
  'current' => ['logo' => $brand['logo'], 'logo_dark' => $brand['logo_dark'], 'favicon' => $brand['favicon_custom'] ? $brand['favicon'] : null],
  'uploads' => $uploads,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) !!}</script>

<div class="bx">
  {{-- ============ live preview ============ --}}
  <aside class="bx-aside" aria-labelledby="bx-pv-title">
    <div class="bx-pv">
      <div class="bx-pv-hd">
        <span class="bx-live"><span class="dot" aria-hidden="true"></span> {{ __('Live preview') }}</span>
        <h2 id="bx-pv-title" class="sr-only">{{ __('Live preview of :page', ['page' => $page->name]) }}</h2>
        <span class="bx-pv-note" data-pv-dirty>{{ __('Showing what is saved') }}</span>
      </div>

      <figure class="bx-shot">
        <figcaption>{{ __('Browser tab') }}</figcaption>
        <div class="bx-browser" aria-hidden="true">
          <div class="bx-tabs">
            <span class="bx-tab"><img data-pv="favicon" src="{{ $brand['favicon'] }}" alt="" width="16" height="16"><span data-pv="title">{{ \App\Services\Branding::withStatus($brand['name']) }}</span><i>×</i></span>
            <span class="bx-tab ghost"></span>
          </div>
          <div class="bx-url"><span class="bx-padlock"></span><span class="mono">{{ preg_replace('~^https?://~', '', $page->publicUrl()) }}</span></div>
        </div>
      </figure>

      @foreach (['light' => 'Status page, light theme', 'dark' => 'Status page, dark theme'] as $tone => $caption)
        <figure class="bx-shot">
          <figcaption>{{ __($caption) }}</figcaption>
          <div class="bx-site {{ $tone }}" aria-hidden="true">
            <div class="bx-site-top">
              <span class="bx-site-logo">
                <img data-pv="logo-{{ $tone }}" src="" alt="">
                <span data-pv="logo-name" hidden>{{ $brand['name'] }}</span>
              </span>
              <span class="bx-site-sub">{{ __('Get notified') }}</span>
            </div>
            <div class="bx-site-banner"><i></i> {{ __('All systems operational') }}</div>
            <div class="bx-site-foot"><span>{{ __('API') }}</span><span data-pv="credit">{{ __('Powered by Pharos') }}</span></div>
          </div>
        </figure>
      @endforeach

      <figure class="bx-shot">
        <figcaption>{{ __('Subscriber email') }}</figcaption>
        <div class="bx-mail" aria-hidden="true">
          <div class="bx-mail-meta"><b data-pv="name">{{ $brand['name'] }}</b><span>[<span data-pv="name">{{ $brand['name'] }}</span>{{ __('] API latency: Investigating') }}</span></div>
          <div class="bx-mail-card">
            <div class="bx-mail-head">
              <img data-pv="email-logo" src="" alt="" hidden>
              <span data-pv="email-name" hidden>{{ $brand['name'] }}</span>
            </div>
            <div class="bx-mail-lines"><i></i><i></i><i class="short"></i></div>
          </div>
        </div>
      </figure>

      <p class="bx-pv-foot">{{ __('Picked files are shown from your own computer. Nothing is uploaded until you press') }} <b>{{ __('Save branding') }}</b>.</p>
    </div>
  </aside>

  <div class="bx-main">
    {{-- ============ plan ============ --}}
    <section class="panel bx-plan" id="plan" aria-labelledby="bx-plan-title">
      <div class="panel-hd">
        <h3 id="bx-plan-title">{{ __('Your plan') }}</h3>
        <span class="bx-planname">{{ $plan->name() }}</span>
      </div>
      <div class="panel-bd">
        <div class="bx-term {{ $plan->expired ? 'warn' : '' }}">
          @if (! $plan->hasKey)
            <p><b>{{ __('No licence key yet.') }}</b> {{ __('Everything on this screen marked Free works without one.') }}</p>
          @else
            <p>
              <b>{{ $plan->issuedTo ? __('Licensed to :name.', ['name' => $plan->issuedTo]) : __('Licensed.') }}</b>
              @if ($plan->boundTo) {{ __('Tied to :domain.', ['domain' => $plan->boundTo]) }} @endif
              @if (! $plan->expiresAt)
                {{ __('This key has no end date.') }}
              @elseif ($plan->expired)
                {{ __('The term ended on :date.', ['date' => $termEnds]) }}
              @else
                {{ __('The term runs until :date.', ['date' => $termEnds]) }}
              @endif
            </p>
            @if ($plan->expiresAt)
              <p>
                @if ($keepsBrand) {{ __('The Brand pack is yours to keep.') }} @endif
                @if ($plan->extraPages > 0)
                  {{ __($plan->expired ? 'The page limit is now :pages.' : 'After that the page limit becomes :pages.', ['pages' => \App\Support\LicencePlan::split(1, $plan->extraPages)]) }}
                @elseif ($plan->signed(\App\Services\License::FEATURE_MULTI_PAGES))
                  {{ $plan->expired ? __('Extra pages keep running, but new pages cannot be created and archived pages cannot be reactivated.') : __('After that extra pages keep running, but new pages cannot be created and archived pages cannot be reactivated.') }}
                @endif
                {{ $plan->expired ? __('Support has ended.') : __('Support ends on that day.') }}
              </p>
            @endif
          @endif
        </div>

        @error('order')<p class="bx-term warn" role="alert">{{ __($message) }}</p>@enderror
        @if ($orderWaiting)
          <div class="bx-term bx-waiting" role="status">
            <span><b>{{ __('Payment received.') }}</b> {{ __('Waiting for your new key; this usually takes a few seconds. It is sent to you by email as well.') }}</span>
            <a class="btn ghost" href="{{ \App\Services\PageUrls::route('admin.branding') }}#plan">{{ __('Check again') }}</a>
          </div>
        @endif

        {{-- One ladder: what this installation has, where it stands, what the next step adds. --}}
        <div class="pl" role="list" aria-label="{{ __('Plans') }}">
          @foreach (\App\Support\LicencePlan::PLANS as $key => $option)
            @php($isCurrent = $plan->current() === $key)
            @php($has = ! $plan->isUpgrade($key))
            <div class="pl-c {{ $has ? 'has' : '' }} {{ $isCurrent ? 'at' : '' }}" role="listitem" data-plan="{{ $key }}" @if ($isCurrent) aria-current="true" @endif>
              @if ($isCurrent)<span class="pl-now">{{ __('Current') }}</span>@endif
              <strong>{{ $option['name'] }}</strong>
              <span class="pl-term">{{ __($option['term']) }}</span>
              <ul>
                @foreach ($option['includes'] as $line)<li>{{ __($line) }}</li>@endforeach
              </ul>
              @if ($has)
                <span class="pl-own">{{ $owned[$key] }}</span>
              @else
                @if ($key === 'supported' && $plan->multiPageEnded())
                  <span class="pl-ended">{{ __('Ended') }}</span>
                @endif
                @if ($canOrder && isset(\App\Services\PortalOrders::PLANS[$key]))
                  {{-- Ordered from here: the shop answers with the price, the key comes back by itself. --}}
                  @if ($key === 'supported' && $plan->current() === 'brand_pack')
                    <span class="pl-note">{{ __('Your Brand pack counts towards the first year') }}</span>
                  @endif
                  <form method="POST" action="{{ route('admin.order.quote', $key) }}" class="pl-order">@csrf
                    <button class="btn {{ $key === $plan->next() ? '' : 'ghost' }}" type="submit">{{ __('Order :plan', ['plan' => $option['name']]) }}</button>
                  </form>
                @elseif ($key === 'commercial' && $canQuote)
                  <button class="btn {{ $key === $plan->next() ? '' : 'ghost' }}" type="button" data-quote-open aria-haspopup="dialog" aria-controls="quote-dialog">{{ __('Request a quote') }}</button>
                @elseif ($url = \App\Support\LicencePlan::buyUrl($key))
                  <a class="btn {{ $key === $plan->next() ? '' : 'ghost' }}" href="{{ $url }}" target="_blank" rel="noopener">{{ match ($key) { 'brand_pack' => __('Buy the brand pack'), 'commercial' => __('Request a quote'), default => __('Get :plan', ['plan' => $option['name']]) } }}</a>
                @endif
              @endif
            </div>
          @endforeach
        </div>

        {{-- Bought beside the ladder, not a step on it: three more pages on any plan with a ceiling. --}}
        @if ($plan->pageLimit !== null)
          @php($pack = \App\Support\LicencePlan::PAGES_PACK)
          <div class="pk" data-item="pages_pack">
            <div class="pk-txt">
              <p class="pk-hd"><strong>{{ $pack['name'] }}</strong><span class="pl-term">{{ __($pack['term']) }}</span></p>
              <p>{{ __($pack['includes'][0]) }}</p>
              @if ($split = $plan->pagesSplit())
                <span class="pl-own">{{ __('Status pages: :pages, :n in use', ['pages' => $split, 'n' => $plan->activePages]) }}</span>
              @endif
            </div>
            @if ($canOrder)
              <form method="POST" action="{{ route('admin.order.quote', 'pages_pack') }}" class="pk-order">@csrf
                <button class="btn ghost" type="submit">{{ __('Order :plan', ['plan' => $pack['name']]) }}</button>
              </form>
            @elseif ($url = \App\Support\LicencePlan::buyUrl('pages_pack'))
              <a class="btn ghost" href="{{ $url }}" target="_blank" rel="noopener">{{ __('Order :plan', ['plan' => $pack['name']]) }}</a>
            @endif
          </div>
        @endif

        {{-- Its own screen has the offer; only an installation administrator can open that. --}}
        @if ($isAdmin && filled(config('pharos.watch_order_url')))
          <div class="pk" data-item="outside_watch">
            <div class="pk-txt">
              <p class="pk-hd"><strong>{{ __('Outside watch') }}</strong><span class="pl-term">{{ $plan->multiPage ? __('Included in your plan') : __(':price a month', ['price' => \App\Support\LicencePlan::OUTSIDE_WATCH['month']]) }}</span></p>
              <p>{{ __('Mail from outside when this server goes quiet. Included with Supported.') }}</p>
            </div>
            <a class="btn ghost" href="{{ route('admin.outside-watch') }}">{{ __('See Outside watch') }}</a>
          </div>
        @endif

        @if ($plan->extraPages > 0)
          @if ($plan->pageLimit !== null && $plan->activePages > $plan->pageLimit)
            <p class="bx-fine">{{ __('This installation has :n active status pages, more than its limit of :limit. They keep running, but no page can be added or reactivated.', ['n' => $plan->activePages, 'limit' => $plan->pageLimit]) }}</p>
          @endif
        @elseif ($plan->multiPageEnded())
          <p class="bx-fine">{{ __('Ended with the term. Existing pages keep running (:count in use); new pages cannot be created and archived pages cannot be reactivated.', ['count' => $plan->activePages]) }}</p>
        @elseif (! $plan->multiPage && $plan->activePages > 1)
          <p class="bx-fine">{{ __('This installation has :n active status pages. They keep running, but without Supported no page can be added or reactivated.', ['n' => $plan->activePages]) }}</p>
        @endif

        <div class="bx-plan-act">
          <a class="linkbtn" href="{{ $buyUrl }}" target="_blank" rel="noopener">{{ __('Compare plans') }}</a>
          @if ($isAdmin)
            <a class="btn ghost" href="#licence">{{ $plan->hasKey ? __('Change the licence key') : __('Enter a licence key') }}</a>
          @else
            <span class="bx-fine">{{ __('Only an installation administrator can add or change the licence key.') }}</span>
          @endif
        </div>
      </div>
    </section>

    {{-- ============ the form ============ --}}
    <form method="POST" action="{{ \App\Services\PageUrls::route('admin.branding.update') }}" enctype="multipart/form-data" id="bx-form" novalidate>
      @csrf @method('PUT')

      <section class="panel bx-sec" aria-labelledby="bx-name-title">
        <div class="panel-hd"><h3 id="bx-name-title">{{ __('Name and colour') }}</h3><span class="bx-free">{{ __('Free') }}</span></div>
        <div class="panel-bd">
          <div class="fields">
            <div class="field">
              <label for="name">{{ __('Name on the page') }}</label>
              <input id="name" name="name" type="text" value="{{ old('name', $brand['name']) }}" required maxlength="60" aria-describedby="name-help" autocomplete="organization">
              <span class="help" id="name-help">{{ __('Shown in the browser tab, the page header and every email. Up to 60 characters.') }}</span>
            </div>
            <div class="field">
              <label for="accent">{{ __('Accent colour') }}</label>
              <span class="bx-colour">
                <input id="accent" name="accent" type="color" value="{{ old('accent', $brand['accent']) }}" aria-describedby="accent-help">
                <output for="accent" class="mono" data-pv="accent-hex">{{ old('accent', $brand['accent']) }}</output>
              </span>
              <span class="help" id="accent-help">{{ __('Used for the mark, links and buttons, on both themes.') }}</span>
            </div>
          </div>
        </div>
      </section>

      {{-- Logo, light and dark --}}
      <section class="panel bx-sec {{ $licensed ? '' : 'locked' }}" aria-labelledby="bx-logo-title">
        <div class="panel-hd"><h3 id="bx-logo-title">{{ __('Logo') }}</h3><span class="pro">{{ __('Brand pack') }}</span></div>
        <div class="panel-bd">
          @if ($licensed)
            <div class="bx-drops">
              @foreach (['logo' => ['Logo for the light theme', 'light', 'Replaces the Pharos mark and the name.'], 'logo_dark' => ['Logo for the dark theme', 'dark', 'Optional. Without it the light logo is used on both themes.']] as $field => [$label, $tone, $say])
                @include('admin.partials.branding-drop', [
                  'field' => $field, 'label' => $label, 'tone' => $tone, 'say' => $say,
                  'current' => $brand[$field], 'remove' => 'remove_'.$field,
                  'hint' => $hint($uploads[$field]), 'accept' => $accept($uploads[$field]),
                ])
              @endforeach
            </div>
          @else
            @include('admin.partials.branding-lock', [
              'what' => 'Show your own logo instead of the Pharos mark, with a second version for dark mode.',
              'saved' => $saved['logo'] || $saved['logo_dark'] ? 'A logo is saved for this page. It shows again as soon as a key with the Brand pack is active.' : null,
            ])
          @endif
        </div>
      </section>

      {{-- Favicon --}}
      <section class="panel bx-sec {{ $licensed ? '' : 'locked' }}" aria-labelledby="bx-fav-title">
        <div class="panel-hd"><h3 id="bx-fav-title">{{ __('Favicon') }}</h3><span class="pro">{{ __('Brand pack') }}</span></div>
        <div class="panel-bd">
          @if ($licensed)
            @include('admin.partials.branding-drop', [
              'field' => 'favicon', 'label' => __('Icon in the browser tab'), 'tone' => 'icon', 'say' => 'Square works best. Without one the Pharos icon is used.',
              'current' => $brand['favicon_custom'] ? $brand['favicon'] : null, 'remove' => 'remove_favicon', 'fallback' => $defaults['favicon'],
              'hint' => $hint($uploads['favicon']), 'accept' => $accept($uploads['favicon']),
            ])
          @else
            @include('admin.partials.branding-lock', [
              'what' => 'Put your own icon in the browser tab instead of the Pharos icon.',
              'saved' => $saved['favicon'] ? 'A favicon is saved for this page. It shows again as soon as a key with the Brand pack is active.' : null,
            ])
          @endif
        </div>
      </section>

      {{-- Email header --}}
      <section class="panel bx-sec {{ $licensed ? '' : 'locked' }}" aria-labelledby="bx-mail-title">
        <div class="panel-hd"><h3 id="bx-mail-title">{{ __('Email header') }}</h3><span class="pro">{{ __('Brand pack') }}</span></div>
        <div class="panel-bd">
          @if ($licensed)
            <div class="bx-mailnote">
              <p>{!! __('Subscriber emails from this page open with the :logo, on a white card. Without a logo the name is set in your accent colour. There is no separate email logo to upload.', ['logo' => '<b>'.e(__('logo for the light theme')).'</b>']) !!}</p>
              <p class="bx-uses">{{ __('Now used:') }} <b data-pv="email-source">{{ $brand['logo'] ? __('your logo for the light theme') : __('the name in your accent colour') }}</b></p>
              <p><a href="{{ \App\Services\PageUrls::route('admin.mail-templates') }}">{{ __('Change the wording in Email, Templates') }}</a></p>
            </div>
          @else
            @include('admin.partials.branding-lock', [
              'what' => 'Open subscriber emails with your logo instead of the Pharos one, and change their wording.',
              'saved' => null,
            ])
          @endif
        </div>
      </section>

      {{-- Footer credit --}}
      <section class="panel bx-sec {{ $licensed ? '' : 'locked' }}" aria-labelledby="bx-credit-title">
        <div class="panel-hd"><h3 id="bx-credit-title">{{ __('Footer credit') }}</h3><span class="pro">{{ __('Brand pack') }}</span></div>
        <div class="panel-bd">
          @if ($licensed)
            <label class="switchrow" for="credit_hidden">
              <span class="t">
                <strong>{{ __('Hide "Powered by Pharos"') }}</strong>
                <span class="s">{{ __('The small credit in the footer of the public page and the sign in screen.') }} {{ __('Hidden from the moment the Brand pack is active; untick to show it again.') }}</span>
              </span>
              <span class="check"><input type="checkbox" id="credit_hidden" name="credit_hidden" value="1" @checked($brand['credit_hidden'])></span>
            </label>
          @else
            @include('admin.partials.branding-lock', [
              'what' => 'Every page shows Powered by Pharos in its footer. The Brand pack lets you remove it.',
              'saved' => null,
            ])
          @endif
        </div>
      </section>

      <div class="bx-savebar">
        <span class="bx-dirty" data-pv-state aria-live="polite">{{ __('No changes yet') }}</span>
        <button class="btn ghost" type="reset">{{ __('Undo my changes') }}</button>
        <button class="btn" type="submit">{{ __('Save branding') }}</button>
      </div>
    </form>

    {{-- ============ licence key ============ --}}
    @if ($isAdmin)
      <section class="panel bx-licence" id="licence" aria-labelledby="bx-licence-title">
        <div class="panel-hd">
          <h3 id="bx-licence-title">{{ __('Licence key') }}</h3>
          <span class="hint">{{ $plan->hasKey ? __('Active for the whole installation') : __('Not activated') }}</span>
        </div>
        <div class="panel-bd">
          @if ($plan->hasKey)
            @if ($expiringSoon)
              <x-note id="branding.expiring" warn>
                <b>{{ $daysLeft === 0 ? __('Runs out today.') : trans_choice('Runs out in :count day.|Runs out in :count days.', $daysLeft) }}</b>
                {{ __('The term ends on :date.', ['date' => $expiresAt->translatedFormat('j F Y')]) }}
                @if ($plan->signed(\App\Services\License::FEATURE_BRAND_PACK)) {{ __('The Brand pack is yours to keep.') }} @endif
                @if ($plan->extraPages > 0)
                  {{ __('After that the page limit becomes :pages.', ['pages' => \App\Support\LicencePlan::split(1, $plan->extraPages)]) }}
                @elseif ($plan->signed(\App\Services\License::FEATURE_MULTI_PAGES))
                  {{ __('After that no new pages can be created or reactivated.') }}
                @endif
                {{ __('Renew and paste the new key below.') }}
              </x-note>
            @endif

            <x-note id="branding.activated">
              <b>{{ __('Activated.') }}</b> {{ __('Licensed to :name.', ['name' => $issuedTo ?? __('this installation')]) }}
              @if ($expiresAt)
                @php($termDate = ['date' => '<b>'.e($expiresAt->translatedFormat('j F Y')).'</b>'])
                @if ($plan->expired)
                  {!! $keepsBrand ? __('The term ended on :date; the Brand pack has no end date.', $termDate) : __('The term ended on :date.', $termDate) !!}
                @else
                  {!! $keepsBrand ? __('The term runs until :date; the Brand pack has no end date.', $termDate) : __('The term runs until :date.', $termDate) !!}
                @endif
              @else
                {{ __('This key has no end date.') }}
              @endif
              {{ __('It is checked on this server, so it keeps working whether or not you can reach us.') }}
              @if ($boundTo)
                {!! __('Tied to :domain.', ['domain' => '<b>'.e($boundTo).'</b>']) !!}
              @endif
            </x-note>
          @endif

          <form method="POST" action="{{ route('admin.branding.activate') }}" class="bx-keyform">
            @csrf
            <div class="field">
              <label for="key">{{ $plan->hasKey ? __('Paste a new key') : __('Already have a key?') }}</label>
              <textarea id="key" name="key" rows="3" class="mono" placeholder="{{ __('eyJwcm9kdWN0Ijo…') }}" aria-describedby="key-help" @error('key') aria-invalid="true" @enderror>{{ old('key') }}</textarea>
              <span class="help" id="key-help">{{ $plan->hasKey ? __('A renewal or upgrade replaces the current key.').' ' : '' }}{{ __('Paste the key from your purchase email. It is verified here; nothing is sent anywhere.') }}</span>
            </div>
            <div class="actions">
              <button class="btn {{ $plan->hasKey ? 'ghost' : '' }}" type="submit">{{ __('Activate') }}</button>
            </div>
          </form>

          @if ($plan->hasKey)
            <form method="POST" action="{{ route('admin.branding.deactivate') }}" class="bx-remove-key"
                  data-confirm-title="{{ __('Remove the key?') }}"
                  data-confirm="{{ __('Your logo, favicon and mail wording stay saved; they show again the moment you paste a key.') }}"
                  data-confirm-action="{{ __('Remove key') }}">
              @csrf
              <button class="linkbtn" type="submit">{{ __('Remove key') }}</button>
              <span class="help">{{ __('Uploads stay saved and come back when a key is pasted again.') }}</span>
            </form>
          @endif
        </div>
      </section>
    @endif
  </div>
</div>

{{-- ============ order window ============ --}}
@if ($canOrder && is_array($order = session('order')) && isset(\App\Services\PortalOrders::PLANS[$order['key'] ?? '']))
  {{-- Inline on purpose: a block @php after the inline ones above would be read as one long block. --}}
  @php($ordered = \App\Support\LicencePlan::item($order['key']))
  @php($currency = strtolower((string) $order['currency']))
  @php($money = fn ($cents) => ($currency === 'eur' ? '€ ' : strtoupper($currency).' ').number_format(((int) $cents) / 100, 2))
  @php($yearlyOrder = is_int($order['renews'] ?? null))
  @php($shop = \App\Services\PortalOrders::shopHost())
  <dialog class="ow" id="order-dialog" aria-labelledby="order-title">
    <form class="box" method="POST" action="{{ route('admin.order.start', $order['key']) }}">@csrf
      <div class="get">
        <span class="lbl">{{ __('Order') }} · {{ __($ordered['term']) }}</span>
        <h3 class="route" id="order-title" aria-label="{{ __('Order :plan', ['plan' => $ordered['name']]) }}">
          <span class="chip">{{ $plan->name() }}</span><span class="line" aria-hidden="true"></span><span class="chip to">{{ $ordered['name'] }}</span>
        </h3>
        @include('partials.plan-changes', ['rows' => $plan->changes($order['key'])])
        <p class="for">{{ __('Key for') }}<b>{{ \App\Services\License::thisHost() }}</b>{{ __('Licensed to') }}<b>{{ is_string($order['issued_to'] ?? null) ? $order['issued_to'] : __('The email address you give on the payment page') }}</b></p>
      </div>
      <div class="pay">
        <span class="lbl">{{ __('Your order') }}</span>
        <button type="button" class="x" data-ow-close aria-label="{{ __('Close') }}">×</button>
        <div class="rows">
          <div><span>{{ $yearlyOrder ? __(':plan, first year', ['plan' => $ordered['name']]) : $ordered['name'] }}</span><b>{{ $money($order['price']) }}</b></div>
          @foreach ($order['deductions'] as $line)
            <div class="m"><span>{{ __(':plan you already own', ['plan' => (string) ($line['name'] ?? '')]) }}</span><b>− {{ $money($line['amount'] ?? 0) }}</b></div>
          @endforeach
        </div>
        <div class="tot">
          <span class="lbl">{{ __('To pay today') }}</span>
          <div class="sum"><b>{{ $money($order['total']) }}</b>@if ($order['deductions'] !== [])<span class="was">{{ $money($order['price']) }}</span>@endif</div>
        </div>
        <p class="fine">
          {{ $yearlyOrder ? __('Renews at :price a year from :date, until you cancel.', ['price' => $money($order['renews']), 'date' => now()->addYear()->translatedFormat('j F Y')]) : __('One payment, no renewal.') }}
          {{ __('Your total, with any VAT, is shown on the payment page before you pay.') }}
        </p>
        <div class="act">
          <button class="btn" type="submit" autofocus>{{ __('Continue to payment') }}</button>
          <button type="button" class="btn ghost" data-ow-close>{{ __('Cancel') }}</button>
        </div>
        <p class="fine sent">
          {{ $plan->hasKey ? __('To work out this price, Pharos sent your licence key and this address to :shop.', ['shop' => $shop]) : __('To prepare this order, Pharos sent this address to :shop.', ['shop' => $shop]) }}
          {{ __('You pay on the payment page of Stripe. After payment the new key is activated here by itself, and you get it by email too.') }}
        </p>
      </div>
    </form>
  </dialog>
@endif

{{-- ============ quote window ============ --}}
@if ($canQuote && $plan->isUpgrade('commercial'))
  @php($quoteContext = \App\Http\Controllers\Admin\FeedbackController::context(app(\App\Services\License::class), (string) config('pharos.version')))
  <dialog class="ow" id="quote-dialog" aria-labelledby="quote-title" @if ($errors->has('quote') || old('organisation') !== null) data-open @endif>
    <form class="box" method="POST" action="{{ route('admin.quote') }}">@csrf
      <div class="get">
        <span class="lbl">{{ __('Quote') }} · {{ __('Yearly') }}</span>
        <h3 class="route" id="quote-title" aria-label="{{ __('Request a quote') }}">
          <span class="chip">{{ $plan->name() }}</span><span class="line" aria-hidden="true"></span><span class="chip to">{{ \App\Support\LicencePlan::PLANS['commercial']['name'] }}</span>
        </h3>
        @include('partials.plan-changes', ['rows' => $plan->changes('commercial')])
        <p class="note">{{ __('A commercial licence is quoted per organisation. We answer by email, usually within a working day.') }}</p>
        <p class="for">{{ __('Quote for') }}<b>{{ $quoteContext['address'] }}</b></p>
      </div>
      <div class="pay">
        <span class="lbl">{{ __('Your request') }}</span>
        <button type="button" class="x" data-ow-close aria-label="{{ __('Close') }}">×</button>
        @error('quote')<p class="fine" role="alert" style="color:var(--red-ink);margin-top:12px">{{ __($message) }}</p>@enderror
        <div class="f">
          <label for="quote-organisation">{{ __('Organisation') }}</label>
          <input id="quote-organisation" name="organisation" type="text" maxlength="120" required value="{{ old('organisation', $brand['name']) }}">
          @error('organisation')<span class="fine" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
        <div class="two-f">
          <div class="f">
            <label for="quote-email">{{ __('We answer at') }}</label>
            <input id="quote-email" name="email" type="email" maxlength="190" required value="{{ old('email', auth()->user()->email) }}">
          </div>
          <div class="f">
            <label for="quote-pages">{{ __('Status pages') }}</label>
            <input id="quote-pages" name="pages" type="number" min="1" max="9999" required value="{{ old('pages', max(1, $plan->activePages)) }}">
          </div>
        </div>
        @error('email')<span class="fine" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        @error('pages')<span class="fine" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        <div class="f">
          <label for="quote-message">{{ __('Anything we should know') }} <small>({{ __('optional') }})</small></label>
          <textarea id="quote-message" name="message" rows="3" maxlength="4000">{{ old('message') }}</textarea>
        </div>
        <label class="ctx">
          <input type="checkbox" name="with_context" value="1" @checked(old('organisation') === null || old('with_context'))>
          <span><b>{{ __('Add version, plan and address') }}</b>Pharos {{ $quoteContext['version'] }}, {{ $quoteContext['plan'] }}, {{ $quoteContext['address'] }}. {{ __('Helps us find your licence and reproduce a problem.') }}</span>
        </label>
        <div class="act">
          <button class="btn" type="submit">{{ __('Send request') }}</button>
          <button type="button" class="btn ghost" data-ow-close>{{ __('Cancel') }}</button>
        </div>
        <p class="fine sent">{{ __('Only what you see here is sent, and only when you press Send.') }}</p>
      </div>
    </form>
  </dialog>
@endif

<script @nonce>
(function () {
  var order = document.getElementById('order-dialog'), quote = document.getElementById('quote-dialog');
  if (order) order.showModal();
  if (quote && quote.hasAttribute('data-open') && !order) quote.showModal();
  document.addEventListener('click', function (event) {
    if (quote && event.target.closest('[data-quote-open]')) { quote.showModal(); quote.querySelector('input:not([type=hidden])').focus(); }
    var close = event.target.closest('[data-ow-close]');
    if (close) close.closest('dialog').close();
  });
})();
</script>

<script @nonce defer src="{{ asset('assets/pharos-branding.js') }}?v={{ @filemtime(public_path('assets/pharos-branding.js')) }}"></script>
@endsection
