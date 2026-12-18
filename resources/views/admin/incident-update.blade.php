@extends('layouts.admin')
@section('title', __('Add update'))
@section('content')
@include('partials.pagehead', [
  'title' => $incident->name,
  'sub' => __('Started :time', ['time' => $incident->occurred_at->translatedFormat('j M Y H:i')]).' · '.__($incident->status->label()).' · '.__($incident->impact->label().' impact'),
  'back' => ['url' => \App\Services\PageUrls::route('admin.incidents'), 'label' => __('Incidents')],
])

<div class="op-cols">
 <div class="op-stack">
  <div class="op-card composer-panel">
    <header class="panel-hd"><h3>{{ __('Post an update') }}</h3><span class="hint">{{ __('Mailed to subscribers when the incident is public') }}</span></header>
    <div class="bd">
      <form method="POST" action="{{ \App\Services\PageUrls::route('admin.incidents.update', $incident) }}" style="display:flex;flex-direction:column;gap:16px">
        @csrf
        <div class="field">
          @include('partials.incident-status-choice', ['selectedStatus' => $incident->status->value])
          <span class="help">{{ __('Choosing Resolved also puts the affected components back to operational, unless another open incident still affects them.') }}</span>
        </div>
        <div class="field">
          <label for="message">{{ __('Message') }}</label>
          @include('partials.editor', ['for' => 'message'])
          <textarea id="message" name="message" rows="4" required>{{ old('message') }}</textarea>
        </div>
        <div class="actions">
          <button class="btn" type="submit">{{ __('Post update') }}</button>
          <a class="btn ghost" href="{{ \App\Services\PageUrls::route('admin.incidents') }}">{{ __('Back') }}</a>
        </div>
      </form>
    </div>
  </div>
  @if (! $incident->isOpen())
  @php $written = $incident->postmortem() !== []; $names = $incident->components->pluck('name')->join(', ', __(' and ')); @endphp
  <div class="op-card" id="postmortem">
    <header class="panel-hd"><h3>{{ __('Postmortem') }}</h3><span class="hint">{{ $incident->postmortem_published_at ? __('Published :date', ['date' => $incident->postmortem_published_at->translatedFormat('j M')]) : ($written ? __('Draft, only shown here') : __('Shown under the incident once you publish it')) }}</span></header>
    <div class="bd">
      <form method="POST" action="{{ \App\Services\PageUrls::route('admin.incidents.postmortem', $incident) }}" style="display:flex;flex-direction:column;gap:16px">
        @csrf
        <div class="field"><label for="pm-happened">{{ __('What happened') }}</label><textarea id="pm-happened" name="happened" rows="3">{{ old('happened', $incident->postmortem_happened) }}</textarea>@error('happened')<span class="help err" role="alert">{{ __($message) }}</span>@enderror</div>
        <div class="field"><label for="pm-cause">{{ __('Root cause') }}</label><textarea id="pm-cause" name="cause" rows="2">{{ old('cause', $incident->postmortem_cause) }}</textarea></div>
        <div class="field"><label for="pm-changes">{{ __('What we change') }}</label><textarea id="pm-changes" name="changes" rows="3">{{ old('changes', $incident->postmortem_changes) }}</textarea><span class="help">{{ __('One per line. Leave a part empty and it is left out.') }}</span></div>
        <div class="switchrow">
          <span class="t"><strong>{{ __('Publish on the incident page') }}</strong><span class="s">{{ __('Also in the RSS feed, the monthly report and the API.') }}</span></span>
          <label class="check"><input type="checkbox" name="published" value="1" @checked(old('published', $incident->postmortem_published_at !== null))> {{ __('Published') }}</label>
        </div>
        @if ($incident->postmortem_mailed_at)
          <p class="help">{{ __('Sent to subscribers on :date.', ['date' => $incident->postmortem_mailed_at->translatedFormat('j M Y')]) }}</p>
        @elseif ($incident->visibility === 'public')
          <label class="check"><input type="checkbox" name="mail" value="1" @checked(old('mail'))> {{ $names !== '' ? __('Send it once to subscribers of :services', ['services' => $names]) : __('Send it once to subscribers') }}</label>
        @endif
        <div class="actions"><button class="btn" type="submit">{{ __('Save postmortem') }}</button></div>
      </form>
    </div>
  </div>
  @endif
 </div>

  <div class="op-side">
    <section class="op-card" aria-labelledby="timeline-title">
      <header><h3 id="timeline-title">{{ __('Timeline') }}</h3><span class="hint">{{ __(':count so far', ['count' => $incident->updates->count()]) }}</span></header>
      <div class="bd">
        <ol class="op-tl">
          @foreach ($incident->updates as $update)
            <li class="update-entry-lite">
              <span class="t"><b>{{ __($update->status->label() ?? '') }}</b>{{ $update->created_at->translatedFormat('j M H:i') }}@if ($update->automatic) · {{ __('automatic') }} @endif</span>
              <div class="md">{!! $update->messageHtml() !!}</div>
            </li>
          @endforeach
        </ol>
      </div>
    </section>
    @if ($incident->components->isNotEmpty())
      <section class="op-card">
        <header><h3>{{ __('Affected components') }}</h3></header>
        <div class="bd"><span class="op-chips">
          @foreach ($incident->components as $component)
            <span class="op-chip st-{{ $component->status->tone() }}"><i></i>{{ $component->name }} · {{ __($component->status->label() ?? '') }}</span>
          @endforeach
        </span></div>
      </section>
    @endif
  </div>
</div>
@endsection
