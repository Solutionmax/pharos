{{-- One header of an HTTP check. A stored value never comes back: it is kept, replaced or removed. --}}
<div class="ck-hd" data-header @if ($saved) data-saved="{{ mb_strtolower($name) }}" @endif>
  <input class="ck-name" type="text" name="header_names[]" value="{{ $name }}" maxlength="{{ \App\Services\CheckRequest::MAX_NAME_BYTES }}" placeholder="{{ __('Name') }}" aria-label="{{ __('Header name') }}" autocomplete="off" autocapitalize="off" spellcheck="false">
  <span class="ck-val ck-saved" data-stored hidden><span aria-hidden="true">••••••••••••</span><button type="button" class="linkbtn" data-replace-value>{{ __('Replace') }}</button></span>
  <input class="ck-val" type="text" name="header_values[]" maxlength="{{ \App\Services\CheckRequest::MAX_VALUE_BYTES }}" placeholder="{{ $saved ? __('Stored, leave empty to keep') : __('Value') }}" aria-label="{{ __('Header value') }}" autocomplete="off" autocapitalize="off" spellcheck="false">
  <button type="button" class="ck-x" data-remove-header aria-label="{{ __('Remove this header') }}" hidden>×</button>
</div>
