{{-- What an HTTP check sends and which answers count as up. Works as plain fields without JavaScript. --}}
@php
  $methods = \App\Services\CheckRequest::METHODS;
  $method = in_array(old('request_method'), $methods, true) ? old('request_method') : ($check?->httpMethod() ?? 'GET');
  $savedNames = array_map('mb_strtolower', array_column($check?->request_headers ?? [], 'name'));
  $names = array_values(array_filter((array) old('header_names', array_column($check?->request_headers ?? [], 'name')), 'is_string'));
  $codes = old('accepted_codes', implode(', ', \App\Services\CheckRequest::codes($check?->accepted_codes)) ?: \App\Services\CheckRequest::ANY_2XX);
  $codes = is_string($codes) ? $codes : \App\Services\CheckRequest::ANY_2XX;
  $named = count(array_filter($names));
  $upOn = implode(', ', array_map(fn ($code) => str_ends_with($code, 'xx') ? __('any :range', ['range' => $code]) : $code, \App\Services\CheckRequest::codes($codes)));
  $unreadable = $check !== null && ! $check->requestIsReadable();
  $isOpen = $unreadable || $errors->hasAny(['request_method', 'request_content_type', 'request_body', 'accepted_codes', 'header_names', 'header_names.*', 'header_values', 'header_values.*']);
@endphp
<details class="ck-req" data-request-options data-kind-for="http" {{ $onlyKind('http') }} @if ($isOpen) open @endif>
  <summary><strong>{{ __('Request options') }}</strong><span class="ck-sum" data-request-summary>{{ $method }} · {{ $named ? trans_choice(':count header|:count headers', $named) : __('no extra headers') }} · {{ __('up on :codes', ['codes' => $upOn]) }}</span><span class="ck-go"><span class="ck-when-closed">{{ __('Change') }}</span><span class="ck-when-open">{{ __('Close') }}</span></span></summary>
  <div class="ck-in">
    @if ($unreadable)<div class="ck-warn">{{ __('The saved request options cannot be read any more. Type the header values and the body again.') }}
      <label class="check"><input type="checkbox" name="forget_request" value="1" @checked(old('forget_request'))> {{ __('Remove the saved headers and body') }}</label></div>@endif
    <fieldset>
      <legend class="ck-lab">{{ __('Method') }}</legend>
      <div class="ck-seg">
        @foreach ($methods as $value)
          <label><input type="radio" name="request_method" value="{{ $value }}" @checked($method === $value)><span>{{ $value }}</span></label>
        @endforeach
      </div>
      <span class="help" data-say="GET">{{ __('Fetches the page. The usual choice.') }}</span>
      <span class="help" data-say="HEAD">{{ __('Asks for the headers only, so it is light on the server. There is no page to read, so Expected HTTP text does not apply.') }}</span>
      <span class="help" data-say="BODY">{{ __('Sends the body at every check. Pick an address where that changes nothing.') }}</span>
    </fieldset>
    <div class="ck-body">
      <div class="field"><label for="request_content_type">{{ __('Content type') }}</label><select id="request_content_type" name="request_content_type">@foreach (\App\Services\CheckRequest::CONTENT_TYPES as $type)<option @selected(old('request_content_type', $check?->request_content_type) === $type)>{{ $type }}</option>@endforeach</select></div>
      <div class="field"><label for="request_body">{{ __('Body') }}</label><textarea id="request_body" name="request_body" rows="4" spellcheck="false">{{ is_string(old('request_body', $check?->request_body)) ? old('request_body', $check?->request_body) : '' }}</textarea></div>
    </div>
    <fieldset>
      <legend class="ck-lab">{{ __('Headers') }}</legend>
      <div data-headers>
        @foreach ($names as $name)
          @include('admin.partials.request-header', ['name' => $name, 'saved' => in_array(mb_strtolower($name), $savedNames, true)])
        @endforeach
      </div>
      <noscript>@for ($i = 0; $i < 3; $i++)@include('admin.partials.request-header', ['name' => '', 'saved' => false])@endfor</noscript>
      <template data-header-template>@include('admin.partials.request-header', ['name' => '', 'saved' => false])</template>
      <button type="button" class="linkbtn" data-add-header hidden>{{ __('+ Add a header') }}</button>
      <span class="help">{{ __('Values are stored encrypted and not shown again. They go to the target only, never along with a redirect to another host.') }}</span>
    </fieldset>
    <div>
      <label class="ck-lab" for="accepted_codes">{{ __('Counts as up') }}</label>
      <input id="accepted_codes" name="accepted_codes" type="text" maxlength="255" value="{{ $codes }}" autocomplete="off">
      <span class="chips" data-code-chips hidden></span>
      <span class="help" data-codes-say>{{ __('Any other answer is a failure. Add 401 for a page behind a login, or 301 to check a redirect itself.') }}</span>
    </div>
  </div>
</details>
