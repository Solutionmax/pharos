{{-- The submitted value stays Markdown, preserving notifications and API compatibility. --}}
<div data-pharos-editor="{{ $for }}" hidden></div>
@once
@push('head-assets')
<link rel="stylesheet" href="{{ asset('assets/editor/editor.css') }}?v={{ @filemtime(public_path('assets/editor/editor.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/editor/dark.css') }}?v={{ @filemtime(public_path('assets/editor/dark.css')) }}">
@endpush
<script @nonce defer src="{{ asset('assets/editor/editor.js') }}?v={{ @filemtime(public_path('assets/editor/editor.js')) }}"></script>
@endonce
