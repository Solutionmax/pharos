@extends('layouts.admin')
@section('title', __('Subscribers'))
@section('content')
@php $canEditPage = auth()->user()->canEditPage(app(\App\Services\PageContext::class)->id()); $switchPage = app(\App\Services\PageContext::class)->page()->name; @endphp
@include('partials.pagehead', [
  'title' => __('Subscribers'),
  'sub' => __('Who hears it when an incident is reported or resolved, or maintenance is planned'),
])

@include('partials.page-context', [
  'contextTitle' => __('Subscribers for'),
  'contextHelp' => __('The switches and the addresses below belong only to this page. Every page has its own subscribers and its own switches.'),
])

<div class="op-kpis">
  <div class="op-kpi good"><span class="k">{{ __('Active') }}</span><span class="v">{{ $summary['active'] }}</span><span class="n">@if ($summary['active_webhooks'] > 0){{ __(':email email · :webhook webhook', ['email' => $summary['active'] - $summary['active_webhooks'], 'webhook' => $summary['active_webhooks']]) }}@else{{ __('confirmed, receiving mail') }}@endif</span></div>
  <div class="op-kpi {{ $summary['pending'] > 0 ? 'warn' : '' }}"><span class="k">{{ __('Pending confirmation') }}</span><span class="v">{{ $summary['pending'] }}</span><span class="n">{{ __('forgotten after :days days', ['days' => \App\Models\Subscriber::PENDING_DAYS]) }}</span></div>
  <div class="op-kpi"><span class="k">{{ __('Unsubscribed') }}</span><span class="v">{{ $summary['unsubscribed'] }}</span><span class="n">{{ __('kept so they are not mailed again') }}</span></div>
</div>

@php
  $channelCopy = [
    'email' => [
      'name' => __('Email'),
      'on' => __('Visitors subscribe with an address and confirm it from a mail. Every public incident update, and every maintenance announcement, is mailed.'),
      'off' => __('No sign ups by email and no new mail. Existing addresses are kept, anything queued before still goes out, and unsubscribe links keep working.'),
    ],
    'webhook' => [
      'name' => __('Webhook'),
      'on' => __('Visitors subscribe an https address of their own system. After a signed test call, every public incident update and maintenance announcement is posted to it.'),
      'off' => __('Off by default. Switched on, visitors can subscribe their own system the way a person subscribes by email. Existing addresses are kept while it is off.'),
    ],
  ];
@endphp
<section class="op-card" id="switch" aria-labelledby="switch-title">
  <header><h3 id="switch-title">{{ __('Channels') }}</h3><span class="hint">{{ __('Every way this page sends news, each with its own switch') }}</span></header>
  <div class="bd" style="display:grid;gap:10px">
    @foreach ($channels as $channel => $on)
      <div class="switchrow" id="channel-{{ $channel }}">
        <span class="t" style="flex:1 1 300px">
          <strong>{{ $channelCopy[$channel]['name'] }} <span class="ix-state {{ $on ? 'ok' : 'off' }}">{{ $on ? __('On for :page', ['page' => $switchPage]) : __('Off for :page', ['page' => $switchPage]) }}</span></strong>
          <span class="s">{{ $channelCopy[$channel][$on ? 'on' : 'off'] }}</span>
        </span>
        @if ($canEditPage)
          <form method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.toggle') }}" style="margin-left:auto">
            @csrf
            <input type="hidden" name="channel" value="{{ $channel }}">
            <input type="hidden" name="enabled" value="{{ $on ? '0' : '1' }}">
            <button class="btn {{ $on ? 'ghost' : '' }}" type="submit" aria-label="{{ ($on ? __('Switch off') : __('Switch on')).': '.$channelCopy[$channel]['name'] }}">{{ $on ? __('Switch off') : __('Switch on') }}</button>
          </form>
        @endif
      </div>
    @endforeach
  </div>
</section>

<section class="op-card" aria-labelledby="addresses-title">
  <header><h3 id="addresses-title">{{ __('Addresses') }}</h3><span class="hint">{{ $subscribers->total() }} {{ \App\Services\Localization::plural('address', $subscribers->total()) }}</span></header>
  <form class="op-filters" method="GET" action="{{ \App\Services\PageUrls::route('admin.subscribers') }}" role="search">
    <label class="sr-only" for="q">{{ __('Search addresses') }}</label>
    <input id="q" name="q" type="text" value="{{ $search }}" placeholder="{{ __('Part of an email address') }}">
    <button class="btn op-sm" type="submit">{{ __('Search') }}</button>
    @if ($search !== '')<a class="btn ghost op-sm" href="{{ \App\Services\PageUrls::route('admin.subscribers') }}">{{ __('Clear') }}</a>@endif
    @if ($canEditPage && $summary['active'] > $summary['active_webhooks'])
      <a class="btn ghost op-sm push" href="{{ \App\Services\PageUrls::route('admin.subscribers.export') }}" title="{{ __('Every active address, as CSV') }}">{{ __('Export CSV') }}</a>
    @endif
    @if ($canEditPage && $summary['active_webhooks'] > 0)
      <a class="btn ghost op-sm {{ $summary['active'] > $summary['active_webhooks'] ? '' : 'push' }}" href="{{ \App\Services\PageUrls::route('admin.subscribers.export', ['channel' => 'webhook']) }}" title="{{ __('Every active webhook address, in full, as CSV') }}">{{ __('Export webhooks') }}</a>
    @endif
  </form>

  @if ($subscribers->isEmpty())
    <div class="empty">
      @include('partials.icon', ['name' => 'mail', 'size' => 28])
      <b>{{ $search !== '' ? __('No address matches') : __('Nobody has subscribed yet') }}</b>
      @if ($search === '')
        {{ __('The "Get notified" button on the status page is where visitors sign up.') }}
      @endif
    </div>
  @else
    <div class="scroll">
      <table class="op-table">
        <thead><tr><th>{{ __('Address') }}</th><th class="hide-sm">{{ __('Channel') }}</th><th>{{ __('Status') }}</th><th class="hide-sm">{{ __('Subscribed') }}</th><th class="hide-sm">{{ __('Last notification') }}</th><th><span class="sr-only">{{ __('Actions') }}</span></th></tr></thead>
        <tbody>
        @foreach ($subscribers as $s)
          <tr>
            {{-- A webhook shows its host only: the rest of the address can carry the receiver's token. --}}
            <td class="mono" style="font-size:13px;overflow-wrap:anywhere">
              {{ $s->label }}@if ($s->isWebhook()) <span class="op-dim">#{{ $s->id }}</span>@endif
              @if ($s->isWebhook() && $s->webhook_error !== null && ! $s->isActive() && $s->unsubscribed_at === null)
                <span class="op-dim" style="display:block;font-family:var(--sans);font-size:12px">{{ $s->isPaused()
                  ? __('Paused after :n failed calls in a row. Last answer: :error', ['n' => $s->webhook_failures, 'error' => $s->webhook_error])
                  : __('Last test call: :error', ['error' => $s->webhook_error]) }}</span>
              @endif
            </td>
            <td class="hide-sm">{{ $s->isWebhook() ? __('Webhook') : __('Email') }}</td>
            <td>
              @if ($s->isActive())<span class="ix-state ok">{{ __('Active') }}</span>
              @elseif ($s->isPaused() && $s->unsubscribed_at === null)<span class="ix-state b">{{ __('Paused') }}</span>
              @elseif ($s->isPending())<span class="ix-state w">{{ __('Pending') }}</span>
              @else<span class="ix-state off">{{ __('Unsubscribed') }}</span>@endif
            </td>
            <td class="num hide-sm">{{ ($s->verified_at ?? $s->created_at)->translatedFormat('j M Y') }}</td>
            <td class="num hide-sm">
              @if ($s->notifications_max_sent_at)
                {{ \Carbon\CarbonImmutable::parse($s->notifications_max_sent_at, 'UTC')->setTimezone(\App\Services\Clock::timezone())->translatedFormat('d M H:i') }}
              @else
                <span class="op-dim">{{ __('none yet') }}</span>
              @endif
            </td>
            <td class="right">
              @if ($canEditPage)<span class="rowacts">
                @if ($s->isPending())
                  <form method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.resend', $s) }}">
                    @csrf
                    <button type="submit">{{ $s->isWebhook() ? __('New test call') : __('Resend confirmation') }}</button>
                  </form>
                @endif
                @if ($s->isPaused() && $s->unsubscribed_at === null)
                  <form method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.resume', $s) }}">
                    @csrf
                    <button type="submit">{{ __('Resume') }}</button>
                  </form>
                @endif
                <form method="POST" action="{{ \App\Services\PageUrls::route('admin.subscribers.destroy', $s) }}"
                      data-confirm-title="{{ __('Remove :name?', ['name' => $s->label]) }}"
                      data-confirm="{{ __('The address and its notification history are <strong>deleted</strong>. This is how you honour a request to be forgotten.') }}"
                      data-confirm-action="{{ __('Remove address') }}">
                  @csrf @method('DELETE')
                  <button type="submit">{{ __('Delete') }}</button>
                </form>
              </span>@endif
            </td>
          </tr>
        @endforeach
        </tbody>
      </table>
    </div>
    @if ($subscribers->hasPages())<div class="bd">{{ $subscribers->links('vendor.pagination.pharos', ['previousLabel' => __('Newer'), 'nextLabel' => __('Older')]) }}</div>@endif
  @endif
</section>

@unless (app(\App\Services\MailConfig::class)->configured())
<x-note id="subscribers.no-mail" warn style="margin-top:18px">
  <b>{{ __('No mail transport yet.') }}</b> {!! __('The "Get notified" form stays off the public page, and nothing is sent, until :link has an SMTP host: a form that ends in an error helps nobody.', ['link' => '<a href="'.e(route('admin.settings', ['tab' => 'mail'])).'">'.e(__('Settings → Central mail')).'</a>']) !!}
</x-note>
@endunless
<x-note id="subscribers.how" style="margin-top:18px">
  <p><b>{{ __('How it works.') }}</b> {!! __('A visitor enters an address, confirms it from the mail they get, and from then on receives every update on a public incident and every maintenance announcement. Sending runs from the same cron line as the checks (:command), so nothing waits on an SMTP server while you post an update.', ['command' => '<span class="mono">pharos:notify</span>']) !!}</p>
  <p>{{ __('The CSV holds active addresses only. Deleting a row removes the address and everything sent
  to it: use it for a "forget me" request.') }}</p>
  @if ($channels['webhook'] || $summary['active_webhooks'] > 0)
    <p>{{ __('A webhook confirms by answering a signed test call with the code it carries. After :n failed calls in a row it is paused until you resume it. Its whole address is stored encrypted; this list shows only the host.', ['n' => \App\Services\WebhookSubscriberDelivery::PAUSE_AFTER]) }} {{ __('The webhook CSV lists paused webhooks too, with only the host of each address.') }}</p>
  @endif
</x-note>
@endsection
