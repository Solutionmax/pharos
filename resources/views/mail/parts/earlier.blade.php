{{-- The messages before this one, newest first, as rows. --}}
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-top:1px solid #e8edf4;margin:12px 0 0">
<tr><td colspan="3" height="9" style="height:9px;font-size:0;line-height:9px">&nbsp;</td></tr>
@foreach ($rows as $row)
<tr class="row"><td class="st" width="112" valign="top" style="white-space:nowrap;padding:11px 12px 11px 0;font-size:14px;line-height:1.55;font-weight:700;color:{{ $row['ink'] }}">{{ $row['status'] }}</td>
<td class="tm" valign="top" style="padding:12px 16px 0 0;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px;line-height:1.6;color:#667085;white-space:nowrap">{{ $row['time'] }}</td>
<td class="ms" valign="top" style="padding:11px 0;font-size:14px;line-height:1.55;color:#475467;word-break:break-word">{!! nl2br(e($row['message']), false) !!}</td></tr>
@endforeach
@if ($more !== '')<tr><td colspan="3" style="padding:11px 0;font-size:14px;line-height:1.55;color:#667085">{{ $more }}</td></tr>@endif
</table>
