@if ($paginator->hasPages())
  {{-- Pharos' own pager: the framework default is Tailwind markup, and without
       Tailwind its arrows render as full-width SVGs. --}}
  <nav class="pager" aria-label="{{ __('Pages') }}">
    <span class="pager-count">{{ __('Page :current of :last', ['current' => $paginator->currentPage(), 'last' => $paginator->lastPage()]) }}
      <span class="sub">· {{ __(':first to :last of :total', ['first' => $paginator->firstItem(), 'last' => $paginator->lastItem(), 'total' => $paginator->total()]) }}</span></span>
    <span class="pager-links">
      @if ($paginator->onFirstPage())
        <span class="btn ghost" aria-disabled="true">{{ __('←') }} {{ $previousLabel ?? __('Newer') }}</span>
      @else
        <a class="btn ghost" href="{{ $paginator->previousPageUrl() }}" rel="prev">{{ __('←') }} {{ $previousLabel ?? __('Newer') }}</a>
      @endif
      @if ($paginator->hasMorePages())
        <a class="btn ghost" href="{{ $paginator->nextPageUrl() }}" rel="next">{{ $nextLabel ?? __('Older') }} {{ __('→') }}</a>
      @else
        <span class="btn ghost" aria-disabled="true">{{ $nextLabel ?? __('Older') }} {{ __('→') }}</span>
      @endif
    </span>
  </nav>
@endif
