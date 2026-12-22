{{-- A new group, or another name for one. Only an empty group can go. --}}
<dialog class="modal txt-dialog" open aria-labelledby="group-title"><div class="panel">
  <form method="POST" action="{{ $group ? \App\Services\PageUrls::route('admin.subscribers.texts.groups.update', ['textGroup' => $group->id]) : \App\Services\PageUrls::route('admin.subscribers.texts.groups.store') }}">
    @csrf @if ($group) @method('PUT') @endif
    <h3 id="group-title">{{ $group ? __('Edit group') : __('New group') }}</h3>
    <div class="field"><label for="group-name">{{ __('Name') }}</label><input id="group-name" name="name" type="text" required maxlength="60" autocomplete="off" placeholder="{{ __('SLA customers') }}" value="{{ old('name', $group?->name) }}" @error('name') aria-invalid="true" aria-describedby="group-name-error" @enderror>
      @error('name')<span class="help txt-bad" id="group-name-error" role="alert">{{ $message }}</span>@enderror</div>
    <div class="modal-act"><button class="btn" type="submit">{{ $group ? __('Save') : __('Create group') }}</button><a class="btn ghost" href="{{ $list }}" data-cancel>{{ __('Cancel') }}</a>@if ($group && $group->people_count === 0)<button class="txt-link" type="submit" form="group-remove" style="margin-left:auto">{{ __('Remove') }}</button>@endif</div>
  </form>
  @if ($group && $group->people_count === 0)<form id="group-remove" method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.texts.groups.destroy', ['textGroup' => $group->id]) }}" hidden>@csrf @method('DELETE')</form>@endif
</div></dialog>
