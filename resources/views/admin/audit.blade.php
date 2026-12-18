@extends('layouts.admin')
@section('title', __('Audit log'))
@section('content')
@include('partials.pagehead', [
  'title' => __('Audit log'),
  'sub' => __('Who changed what, and when'),
])
@php
  $filtered = collect($filters)->filter(fn ($value) => $value !== '' && $value !== null)->isNotEmpty();
  $exportQuery = array_filter($filters, fn ($value) => $value !== '' && $value !== null);
@endphp

<section class="op-card" aria-labelledby="activity-title">
  <header>
    <h3 id="activity-title">{{ __('Activity') }}</h3>
    <span class="hint">{{ __(':count recorded · kept :days days', ['count' => $entries->total(), 'days' => $retentionDays]) }}</span>
  </header>

  <form class="op-filters" method="GET" action="{{ route('admin.audit') }}" role="search">
    <label class="sr-only" for="actor">{{ __('Who, by name, email or token') }}</label>
    <input id="actor" name="actor" type="text" value="{{ $actor }}" placeholder="{{ __('Name, email or token') }}">
    <label class="sr-only" for="audit-user">{{ __('Person') }}</label>
    <select id="audit-user" name="user">
      <option value="">{{ __('Everyone') }}</option>
      @foreach ($people as $person)<option value="{{ $person->id }}" @selected($filters['user'] === $person->id)>{{ $person->name }}</option>@endforeach
    </select>
    <label class="sr-only" for="audit-page">{{ __('Status page') }}</label>
    <select id="audit-page" name="page_id">
      <option value="">{{ __('Every page') }}</option>
      @foreach ($pages as $page)<option value="{{ $page->id }}" @selected($filters['page_id'] === $page->id)>{{ $page->name }}</option>@endforeach
    </select>
    <label class="sr-only" for="audit-action">{{ __('Action') }}</label>
    <select id="audit-action" name="action">
      <option value="">{{ __('Every action') }}</option>
      @foreach ($subjects as $option)
        <optgroup label="{{ __(\App\Models\AuditEntry::words($option)) }}">
          @foreach ($actionOptions->filter(fn ($a) => str_starts_with($a, $option.'.') || $a === $option) as $fullAction)
            <option value="{{ $fullAction }}" @selected($filters['action'] === $fullAction)>{{ (new \App\Models\AuditEntry(['action' => $fullAction]))->actionLabel() }}</option>
          @endforeach
        </optgroup>
      @endforeach
    </select>
    @if ($subject !== '')<input type="hidden" name="subject" value="{{ $subject }}">@endif
    <button class="btn op-sm" type="submit">{{ __('Filter') }}</button>
    @if ($filtered)<a class="btn ghost op-sm" href="{{ route('admin.audit') }}">{{ __('Clear') }}</a>@endif
    @unless ($entries->isEmpty())
      <a class="btn ghost op-sm push" href="{{ route('admin.audit.export', $exportQuery) }}" title="{{ __('Every line that matches the filter, as CSV') }}">{{ __('Download CSV') }}</a>
    @endunless
  </form>

  @if ($entries->isEmpty())
    <div class="bd"><p class="op-dim">
      @if ($filtered)
        {{ __('No lines match this filter.') }} {!! __(':link to see everything.', ['link' => '<a class="integration-link" href="'.e(route('admin.audit')).'">'.e(__('Clear the filter')).'</a>']) !!}
      @else
        {{ __('Nothing recorded yet. Changes made here or through the API appear on this page;
        the automatic checks do not, because nobody made them.') }}
      @endif
    </p></div>
  @else
    <div class="scroll">
      <table class="op-table">
        <thead><tr><th>{{ __('When') }}</th><th>{{ __('Who') }}</th><th>{{ __('What') }}</th><th>{{ __('Change') }}</th></tr></thead>
        <tbody>
        @foreach ($entries as $entry)
          <tr>
            <td class="num" style="white-space:nowrap">
              {{ $entry->created_at->translatedFormat('j M H:i') }}
              <div class="sub">{{ $entry->created_at->diffForHumans() }}</div>
            </td>
            <td>
              <span class="op-actor">
                <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr(str_starts_with($entry->actor, 'API token') ? 'T' : $entry->actor, 0, 1)) }}</span>
                <span>{{ $entry->actor }}@if ($entry->ip)<span class="sub mono" style="display:block">{{ $entry->ip }}</span>@endif</span>
              </span>
            </td>
            <td>
              <span class="op-verb">{{ $entry->actionLabel() }}</span>
              @if ($entry->subject_label)<div style="font-weight:600;font-size:13px">{{ $entry->subjectText() }}</div>@endif
              @if ($entry->statusPage)<div class="sub">{{ $entry->statusPage->name }}</div>@endif
            </td>
            <td>
              <div class="op-change">
                {{-- A sign-in, a create or a delete has no fields: the cell stays empty, so real changes stand out. --}}
                @foreach ($entry->changeLines() as $line)
                  <span><code>{{ $line['field'] }}</code>
                    @if ($line['plain'])
                      {{ $line['to'] }}
                    @else
                      @if ($line['from'] === null)<em class="op-dim">{{ __('empty') }}</em>@else<del>{{ $line['from'] }}</del>@endif
                      <span aria-hidden="true">→</span><span class="sr-only">{{ __('changed to') }}</span>
                      @if ($line['to'] === null)<em class="op-dim">{{ __('empty') }}</em>@else<ins>{{ $line['to'] }}</ins>@endif
                    @endif
                  </span>
                @endforeach
              </div>
            </td>
          </tr>
        @endforeach
        </tbody>
      </table>
    </div>
    <div class="bd">{{ $entries->links('vendor.pagination.pharos', ['previousLabel' => __('Newer'), 'nextLabel' => __('Older')]) }}</div>
  @endif
</section>

<x-note id="audit.record" style="margin-top:18px">
  <p><b>{{ __('This page is the record, not a backup.') }}</b> {{ __('Nothing here is edited or deleted from the interface.') }}
  {!! __('Lines are pruned once they pass :days days; change that under :link.', ['days' => e($retentionDays), 'link' => '<a href="'.e(route('admin.settings')).'">'.e(__('Settings → General')).'</a>']) !!}</p>

  <p>{{ __('Anyone who can open this page can read it, so treat it as what it is: a list of your components,
  your integrations, and your colleagues\' addresses.') }}</p>
</x-note>
@endsection
