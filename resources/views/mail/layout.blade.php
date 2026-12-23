{{-- One frame for every mail: the logo above the card, the ways out below it. Tables and
     inline styles on purpose: mail clients ignore most of what a browser honours, so the
     style block only holds what a phone needs. The accent colour and the logo are the
     install's own; $head is the coloured panel of an incident, maintenance or postmortem. --}}
@php $table = 'role="presentation" cellpadding="0" cellspacing="0" border="0"'; @endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $brand }}</title>
<style>
@media (max-width:520px){
.pad{padding-left:20px!important;padding-right:20px!important}
.big{font-size:23px!important}
.row td{display:block!important;width:auto!important;padding:0!important}
.row td.st{padding-top:14px!important}.row td.tm{float:right;margin-top:-20px}.row td.ms{padding:3px 0 14px!important}
.btn{display:block!important;text-align:center!important}
}
</style>
</head>
<body style="margin:0;padding:0;background:#f2f6fb;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0e1726">
@if (($preheader ?? '') !== '')<div style="display:none;max-height:0;overflow:hidden;mso-hide:all">{{ $preheader }}{!! str_repeat('&#8199;&#65279;&#847; ', 40) !!}</div>@endif
<table {!! $table !!} width="100%" style="background:#f2f6fb">
  <tr><td align="center" style="padding:28px 12px 36px">
    <!--[if mso]><table {!! $table !!} width="600"><tr><td><![endif]-->
    <table {!! $table !!} width="100%" style="max-width:600px">
      <tr><td class="pad" style="padding:0 33px 18px"><table {!! $table !!} width="100%"><tr><td>
        @if ($logo)
          <img src="{{ $logo }}" alt="{{ $brand }}" height="34" style="height:34px;width:auto;max-width:220px;display:block">
        @else
          <span style="font-size:18px;font-weight:800;letter-spacing:-.02em;color:{{ $accent }}">{{ $brand }}</span>
        @endif
      </td>@if (($date ?? '') !== '')<td align="right" style="font-size:13px;color:#667085;white-space:nowrap">{{ $date }}</td>@endif</tr></table></td></tr>
      <tr><td style="background:#ffffff;border:1px solid #e8edf4;border-radius:16px;overflow:hidden">
        <table {!! $table !!} width="100%">
          @if ($head ?? null)
          <tr><td class="pad" bgcolor="{{ $head['ground'] }}" style="padding:27px 32px 25px;background:{{ $head['ground'] }};border-radius:15px 15px 0 0">
            <p class="big" style="margin:0 0 6px;font-size:27px;line-height:1.2;font-weight:800;letter-spacing:-.025em;color:{{ $head['ink'] }}">{!! $head['line'] !!}</p>
            <h1 style="margin:0;font-size:16px;line-height:1.5;font-weight:600;color:#0e1726">{!! $head['title'] !!}@if ($head['elapsed'] !== '') <span style="font-weight:400;color:#475467;white-space:nowrap">{{ $head['elapsed'] }}</span>@endif</h1>
          </td></tr>
          @endif
          <tr><td class="pad" style="padding:28px 32px 14px;font-size:16px;line-height:1.6;word-break:break-word">
            @yield('body')
          </td></tr>
        </table>
      </td></tr>
      <tr><td class="pad" style="padding:20px 33px 0;font-size:12.5px;line-height:1.6;color:#667085">
        @if (($why ?? '') !== '')<p style="margin:0 0 6px">{{ $why }}</p>@endif
        <p style="margin:0">@if ($preferences ?? null)<a href="{{ $preferences }}" style="color:#475467">{{ __('Email preferences') }}</a> &nbsp;&middot;&nbsp; @endif
        @isset($unsubscribe)<a href="{{ $unsubscribe }}" style="color:#475467">{{ __('Unsubscribe') }}</a> &nbsp;&middot;&nbsp; @endisset
        <a href="{{ $link }}" style="color:#475467">{{ __('Status page') }}</a></p>
      </td></tr>
    </table>
    <!--[if mso]></td></tr></table><![endif]-->
  </td></tr>
</table>
</body>
</html>
