{{-- The course in table cells: a dot and a stretch per state, words above, times below. A mail runs no
     script and Outlook knows no positioning, so the widths are the only thing that carries the time. --}}
@php
  $table = 'role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%"';
  $label = 'font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px;line-height:16px;white-space:nowrap';
  $ink = fn (?string $tone) => $tone ? \App\Services\MailMarkup::LABELS[$tone][1] : '#667085';
  $final = count($columns) - 1;
@endphp
<table {!! $table !!} style="margin:0 0 24px">
<tr>@foreach ($columns as $i => $c)
@if ($i < $final)<td width="{{ $c['width'] }}%" style="{{ $label }};padding-bottom:7px;font-weight:600;color:{{ $ink($c['tone']) }}">{{ $c['above'] }}</td>
@else<td width="{{ $c['width'] }}%" style="padding-bottom:7px"><table {!! $table !!}><tr><td style="{{ $label }};font-weight:600;color:{{ $ink($c['tone']) }}">{{ $c['above'] }}</td><td align="right" style="{{ $label }};font-weight:600;color:{{ $ink($close['tone']) }}">{{ $close['above'] }}</td></tr></table></td>@endif
@endforeach</tr>
<tr>@foreach ($columns as $i => $c)<td width="{{ $c['width'] }}%"><table {!! $table !!}><tr><td width="1" style="padding-right:4px;line-height:20px;font-size:0">@include('mail.parts.dot', ['tone' => $c['tone'], 'current' => $c['current']])</td><td style="padding-right:4px"><table {!! $table !!}><tr>@if ($c['ahead'])<td height="0" style="height:0;line-height:0;font-size:0;border-top:3px dotted {{ $c['ahead'] }}">&nbsp;</td>@else<td height="6" bgcolor="{{ \App\Services\MailTemplates::TONES[$c['tone']] }}" style="height:6px;line-height:6px;font-size:0;border-radius:3px">&nbsp;</td>@endif</tr></table></td>@if ($i === $final)<td width="1" style="line-height:20px;font-size:0">@include('mail.parts.dot', ['tone' => $close['tone'], 'current' => $close['current']])</td>@endif</tr></table></td>
@endforeach</tr>
<tr>@foreach ($columns as $i => $c)
@if ($i < $final)<td style="{{ $label }};padding-top:7px;color:#667085">{{ $c['below'] }}</td>
@else<td style="padding-top:7px"><table {!! $table !!}><tr><td style="{{ $label }};color:#667085">{{ $c['below'] }}</td><td align="right" style="{{ $label }};color:#667085">{{ $close['below'] }}</td></tr></table></td>@endif
@endforeach</tr>
</table>
