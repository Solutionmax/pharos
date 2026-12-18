{{-- How a mail would leave right now, as one line: the database wins, .env fills the gaps. --}}
@php
  $server = $effective['host'] !== '' ? $effective['host'].($effective['port'] !== '' ? ':'.$effective['port'] : '') : '';
  $words = ['mailer' => $effective['mailer'], 'server' => $server, 'name' => $effective['from_name'], 'from' => $effective['from']];
@endphp
<span class="mono" style="font-size:13px">{{ $server !== '' ? __(':mailer via :server as :name <:from>', $words) : __(':mailer as :name <:from>', $words) }}</span>
