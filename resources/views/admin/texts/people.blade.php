@extends('layouts.admin')
@section('title', __('Who gets texts'))
@section('own-errors', '1')
@push('head-assets')<link rel="stylesheet" href="{{ asset('assets/pharos-texts.css') }}?v={{ @filemtime(public_path('assets/pharos-texts.css')) }}">@endpush
@section('content')
@php
  $list = \App\Services\PageUrls::route('admin.subscribers.texts');
  $mayAdminister = auth()->user()->canAdministerPage(app(\App\Services\PageContext::class)->id());
  $first = $opened ?: ($groups->first()?->id ?? 'signed-up');
  $empty = $groups->isEmpty() && $signedUp === null;
@endphp
@include('partials.pagehead', [
  'title' => __('Who gets texts'),
  'sub' => __('Tick a group, or one person'),
  'back' => ['url' => \App\Services\PageUrls::route('admin.subscribers'), 'label' => 'Subscribers'],
])

<div class="txt-list" id="text-people">
  <div class="txt-top">
    @if (! $empty)<p aria-live="polite">@if ($on){{ trans_choice(':count person, so an incident costs about :texts texts.|:count people, so an incident costs about :texts texts.', $count, ['texts' => 2 * $count]) }} {{ __(':used of :limit used this month.', ['used' => $used, 'limit' => $limit]) }}@else{{ __('Text messages are off.') }}@endif</p>@endif
    @if ($mayAdminister)<a class="btn ghost op-sm" href="{{ \App\Services\PageUrls::route('admin.subscribers.texts.settings') }}">{{ __('Settings') }}</a>@endif
    @if ($mayEdit && ! $empty)<a class="btn op-sm" href="{{ $list }}?group=new">{{ __('New group') }}</a>@endif
  </div>
  @if ($empty)
    <div class="txt-none"><span>{{ __('Start with a group, for example SLA customers. Then add people to it.') }}</span>@if ($mayEdit)<a class="btn" href="{{ $list }}?group=new">{{ __('New group') }}</a>@endif</div>
  @endif
  @foreach ($groups as $textGroup)
    @include('admin.texts.group', ['key' => $textGroup->id, 'name' => $textGroup->name, 'people' => $textGroup->people, 'tickUrl' => \App\Services\PageUrls::route('admin.subscribers.texts.groups.tick', ['textGroup' => $textGroup->id])])
  @endforeach
  {{-- ponytail: every sign up on one screen; the monthly limit keeps the list in the hundreds. Pages when it does not. --}}
  @if ($signedUp !== null)
    @include('admin.texts.group', ['key' => 'signed-up', 'name' => __('Signed up on the page'), 'people' => $signedUp, 'tickUrl' => \App\Services\PageUrls::route('admin.subscribers.texts.groups.tick-signed-up')])
  @endif
</div>
@if ($person || $addTo)@include('admin.texts.person-dialog')@endif
@if ($group || $newGroup)@include('admin.texts.group-dialog')@endif
<script @nonce>
(function () {
  var root = document.getElementById('text-people'), busy = Promise.resolve();
  function some() { root.querySelectorAll('[data-some]').forEach(function (box) { box.indeterminate = true; }); }
  some();

  // A tick is a small form. Sent from here the list is read again in place; without a script its Save button sends it.
  root.addEventListener('change', function (event) {
    var box = event.target, form = box.form;
    if (!box.matches('[data-tick]')) return;
    var id = box.id, data = new FormData(form);
    busy = busy.then(function () {
      return fetch(form.action, {method: 'POST', body: data, credentials: 'same-origin'});
    }).then(function (answer) {
      return answer.ok ? answer.text() : Promise.reject();
    }).then(function (html) {
      var fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('text-people');
      if (!fresh) return Promise.reject();
      fresh.querySelectorAll('details').forEach(function (group) { var now = document.getElementById(group.id); group.open = !!now && now.open; });
      root.replaceChildren.apply(root, Array.from(fresh.childNodes));
      some();
      var again = document.getElementById(id);
      if (again) again.focus();
    }).catch(function () { location.reload(); });
  });

  // The dialog of this page (add, edit) comes open from the server. Here it becomes a modal one, and closing it needs no new page.
  var dialog = document.querySelector('dialog.txt-dialog');
  if (!dialog || !dialog.showModal) return;
  dialog.removeAttribute('open');
  dialog.showModal();
  dialog.addEventListener('close', function () { history.replaceState(null, '', @json($list)); });
  dialog.querySelector('[data-cancel]').addEventListener('click', function (event) { event.preventDefault(); dialog.close(); });
})();
</script>
@endsection
