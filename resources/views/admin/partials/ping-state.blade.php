{{-- Whether this server can ping at all, said before a check is saved that could never run. --}}
<div data-kind-for="ping" {{ $onlyKind('ping') }}>
  @if (app(\App\Services\Ping::class)->worksForChecks())
    <div class="ck-ok"><i></i>{{ __('This server can send pings. Pharos sends :count each time: one answer is enough to count as up.', ['count' => \App\Services\Ping::COUNT]) }}</div>
  @else
    <div class="ck-warn ck-noping"><span><b>{{ __('This server cannot send pings.') }}</b> {{ __('On Docker, add these two lines under app and under scheduler in compose.yaml and start Pharos again. Shared hosting usually does not allow ping: use TCP port instead, for example port 443 or 22.') }}<code>sysctls:<br>&nbsp;&nbsp;net.ipv4.ping_group_range: "0 65534"</code></span><button class="btn ghost" type="button" data-use-tcp hidden>{{ __('Use TCP port') }}</button></div>
  @endif
</div>
