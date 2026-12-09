{{-- One header for every admin screen, so "how do I get out of here" has the
     same answer everywhere. $back is optional; pages without a parent omit it.
     $crumbs (optional) adds the breadcrumb above the title; see
     partials/breadcrumb.blade.php. $actions (optional) is a list of extra
     buttons: ['url' => ..., 'label' => ..., 'ghost' => bool, 'external' => bool],
     or ['dialog' => 'element-id', 'label' => ...] for a button that opens a
     data-modal dialog or drawer (see public/assets/pharos-ui.js), or
     ['post' => url, 'label' => ...] for a button that sends a small form. --}}
<div class="head">
  <div style="min-width:0">
    @isset($crumbs)
      @include('partials.breadcrumb', ['crumbs' => $crumbs, 'crumbScope' => $crumbScope ?? 'page'])
    @endisset
    @isset($back)
      <a href="{{ $back['url'] }}" class="backlink">← {{ __($back['label']) }}</a>
    @endisset
    <h1>{{ __($title) }}</h1>
    @isset($sub)<span class="sub">{{ __($sub) }}</span>@endisset
  </div>
  <span class="act">
    @foreach ($actions ?? [] as $extra)
      @if (isset($extra['dialog']))
      <button type="button" class="btn{{ ($extra['ghost'] ?? false) ? ' ghost' : '' }}" data-dialog="{{ $extra['dialog'] }}" aria-haspopup="dialog">{{ __($extra['label']) }}</button>
      @continue
      @endif
      @if (isset($extra['post']))
      <form method="POST" action="{{ $extra['post'] }}" style="display:contents">@csrf<button type="submit" class="btn{{ ($extra['ghost'] ?? false) ? ' ghost' : '' }}">{{ __($extra['label']) }}</button></form>
      @continue
      @endif
      <a class="btn{{ ($extra['ghost'] ?? false) ? ' ghost' : '' }}" href="{{ $extra['url'] }}" @if ($extra['external'] ?? false) target="_blank" rel="noopener" @endif>{{ __($extra['label']) }}</a>
    @endforeach
    @isset($action)
      <a class="btn" href="{{ $action['url'] }}">{{ __($action['label']) }}</a>
    @endisset
    @auth @include('partials.layout-toggle') @endauth
    @include('partials.theme-toggle')
  </span>
</div>
