{{-- One group of the list: $key (its id, or "signed-up"), $name, $people, $tickUrl. A checkbox belongs
     to a form of its own by its "form" attribute: a summary cannot hold one. --}}
@php
  $reachable = $people->reject->isStopped();
  $ticked = $people->filter->getsTexts()->count();
  $own = $key !== 'signed-up';
@endphp
@if ($mayEdit)
  <form id="tick-group-{{ $key }}" method="POST" action="{{ $tickUrl }}" hidden>@csrf @method('PUT')<input type="hidden" name="on" value="0"></form>
@endif
<details class="txt-g" id="text-group-{{ $key }}" @if ((string) $first === (string) $key) open @endif>
  <summary>
    <input type="checkbox" id="tick-group-box-{{ $key }}" name="on" value="1" form="tick-group-{{ $key }}" data-tick aria-label="{{ __('Everyone in :group', ['group' => $name]) }}"
      @checked($ticked > 0 && $ticked === $reachable->count()) @if ($ticked > 0 && $ticked < $reachable->count()) data-some @endif @disabled(! $mayEdit || $reachable->isEmpty())>
    <span>{{ $name }}@if ($mayEdit && $reachable->isNotEmpty()) <noscript><button class="txt-link" type="submit" form="tick-group-{{ $key }}">{{ __('Save') }}</button></noscript>@endif</span>
    <span class="n">{{ $people->isEmpty() ? __('empty') : __(':count of :total', ['count' => $ticked, 'total' => $people->count()]) }}</span>
  </summary>
  @foreach ($people as $someone)
    @if ($mayEdit && ! $someone->isStopped())
      <form id="tick-person-{{ $someone->id }}" method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.texts.people.tick', ['textRecipient' => $someone->id]) }}" hidden>@csrf @method('PUT')<input type="hidden" name="on" value="0"></form>
    @endif
    <div class="txt-p{{ $someone->getsTexts() ? '' : ' off' }}">
      <input type="checkbox" id="tick-person-box-{{ $someone->id }}" name="on" value="1" form="tick-person-{{ $someone->id }}" data-tick aria-label="{{ __(':name gets texts', ['name' => $someone->label]) }}" @checked($someone->getsTexts()) @disabled(! $mayEdit || $someone->isStopped())>
      <span class="who">{{ $someone->label }}@if ($mayEdit && ! $someone->isStopped()) <noscript><button class="txt-link" type="submit" form="tick-person-{{ $someone->id }}">{{ __('Save') }}</button></noscript>@endif</span>
      <span class="n">{{ $someone->isStopped() ? __('Answered STOP') : ($own ? $someone->masked() : '') }}</span>
      @if ($mayEdit && $own)
        <a class="txt-link" href="{{ $list }}?person={{ $someone->id }}" aria-label="{{ __('Edit :name', ['name' => $someone->label]) }}">{{ __('Edit') }}</a>
      @elseif ($mayEdit)
        <form method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.texts.people.destroy', ['textRecipient' => $someone->id]) }}"
          data-confirm="{{ __('The number and what was sent to it are <strong>deleted</strong>.') }}" data-confirm-title="{{ __('Remove :name?', ['name' => $someone->label]) }}" data-confirm-action="{{ __('Remove') }}">
          @csrf @method('DELETE')<button class="txt-link" type="submit" aria-label="{{ __('Remove :name', ['name' => $someone->label]) }}">{{ __('Remove') }}</button></form>
      @endif
    </div>
  @endforeach
  @if ($mayEdit && $own)
    <div class="txt-foot"><a class="txt-link" href="{{ $list }}?add={{ $key }}" aria-label="{{ __('Add a person to :group', ['group' => $name]) }}">{{ __('+ Add a person') }}</a><a class="txt-link" href="{{ $list }}?group={{ $key }}" aria-label="{{ __('Edit group :group', ['group' => $name]) }}">{{ __('Edit group') }}</a></div>
  @endif
</details>
