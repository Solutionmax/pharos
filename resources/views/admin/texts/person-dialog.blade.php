{{-- Add a person to a group, or change one. A number is typed, never shown: editing has its last four digits as a hint. --}}
@php
  $topics = \App\Support\TextTopics::options();
  $about = old('about', \App\Support\TextTopics::of($person));
@endphp
<dialog class="modal txt-dialog" open aria-labelledby="person-title"><div class="panel">
  <form method="POST" action="{{ $person ? \App\Services\PageUrls::route('admin.subscribers.texts.people.update', ['textRecipient' => $person->id]) : \App\Services\PageUrls::route('admin.subscribers.texts.people.store') }}">
    @csrf @if ($person) @method('PUT') @endif
    <h3 id="person-title">{{ $person ? $person->name : __('Add a person to :group', ['group' => $addTo->name]) }}</h3>
    <div class="field"><label for="person-name">{{ __('Name') }}</label><input id="person-name" name="name" type="text" required maxlength="80" autocomplete="off" value="{{ old('name', $person?->name) }}">
      @error('name')<span class="help txt-bad" role="alert">{{ $message }}</span>@enderror</div>
    <div class="field"><label for="person-phone">{{ __('Mobile number') }}</label><input id="person-phone" name="phone" type="tel" maxlength="32" autocomplete="off" pattern="\s*(\+|00)[\d\s.\(\)\/\-]{7,}" title="{{ __('Start with the country code, for example +31.') }}" @if ($person) placeholder="{{ $person->masked() }}" @else required placeholder="+31 6 12345678" @endif @error('phone') aria-invalid="true" aria-describedby="person-phone-error" @enderror>
      @error('phone')<span class="help txt-bad" id="person-phone-error" role="alert">{{ $message }}</span>@enderror</div>
    <div class="field"><label for="person-group">{{ __('Group') }}</label><select id="person-group" name="group">@foreach ($groups as $choice)<option value="{{ $choice->id }}" @selected((int) old('group', $person->text_group_id ?? $addTo?->id) === $choice->id)>{{ $choice->name }}</option>@endforeach</select>
      @error('group')<span class="help txt-bad" role="alert">{{ $message }}</span>@enderror</div>
    <div class="field"><label for="person-about">{{ __('Texts about') }}</label><select id="person-about" name="about">@foreach ($topics as $value => $label)<option value="{{ $value }}" @selected($about === $value)>{{ $label }}</option>@endforeach
      @if ($about === \App\Support\TextTopics::KEEP)<option value="{{ $about }}" selected>{{ trans_choice(':count service|:count services', $person?->components->count() ?? 0) }}</option>@endif</select>
      @error('about')<span class="help txt-bad" role="alert">{{ $message }}</span>@enderror</div>
    @if (! $person)<p class="help">{{ __('They get a welcome text, and can answer STOP at any time.') }}</p>@endif
    <div class="modal-act"><button class="btn" type="submit">{{ $person ? __('Save') : __('Add') }}</button><a class="btn ghost" href="{{ $list }}" data-cancel>{{ __('Cancel') }}</a>@if ($person)<button class="txt-link" type="submit" form="person-remove" style="margin-left:auto">{{ __('Remove') }}</button>@endif</div>
  </form>
  @if ($person)<form id="person-remove" method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.texts.people.destroy', ['textRecipient' => $person->id]) }}" hidden>@csrf @method('DELETE')</form>@endif
</div></dialog>
