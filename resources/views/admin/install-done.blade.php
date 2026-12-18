@extends('layouts.install', ['current' => 7])
@section('title', __('Installed'))

@section('content')
<div class="pi-kicker pi-kicker-ok">{{ __('Installed') }}</div>
<h1>{{ __(':site is live.', ['site' => $site]) }}</h1>
<p class="pi-lede">{{ __('Pharos is installed and you are signed in. Add your first service next; the overview walks you through it.') }}</p>

{{-- Decoration only: a wall of uptime cells turning green, column by column. --}}
<div class="pi-wall" data-pi-wall aria-hidden="true">@for ($i = 0; $i < 200; $i++)<i></i>@endfor</div>

<dl class="pi-facts">
  <div><dt>{{ __('Version') }}</dt><dd>{{ $version }}</dd></div>
  <div><dt>{{ __('Address') }}</dt><dd>{{ $address }}</dd></div>
  <div><dt>{{ __('Database') }}</dt><dd>{{ $database }}</dd></div>
  <div><dt>{{ __('Scheduler') }}</dt><dd @class(['pi-wait' => ! $schedulerRunning])>{{ $schedulerRunning ? __('Running') : __('Waiting for the first run') }}</dd></div>
</dl>

@unless ($schedulerRunning)
  <div class="pi-note pi-note-warn"><b aria-hidden="true">!</b><span>{{ __('The scheduler has not run yet. Until the cron line from step 5 runs every minute, nothing is checked. The overview reminds you until it does.') }}</span></div>
@endunless
<div class="pi-note pi-note-warn"><b aria-hidden="true">!</b><span>{{ __('Keep your installation key somewhere safe. You need it only if you ever reinstall on this hosting.') }}</span></div>

@includeWhen($registration, 'partials.registration-install')

<div class="pi-actions">
  @php $skipping = $registration && $registration['status'] === 'none'; @endphp
  <a @class(['pi-btn', 'ghost' => $skipping]) href="{{ route('admin.overview') }}">{{ $skipping ? __('Skip and open Pharos') : __('Open Pharos') }}</a>
</div>
@endsection
