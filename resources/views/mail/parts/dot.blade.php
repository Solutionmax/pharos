{{-- A dot on the line. Outlook for Windows draws no round span, so it gets the character. --}}
@php
  $line = $tone ? \App\Services\MailTemplates::TONES[$tone] : null;
  $soft = $tone ? \App\Services\MailMarkup::LABELS[$tone][0] : null;
  $shape = match (true) {
      $line === null => 'width:8px;height:8px;background:#ffffff;border:3px solid #c5cfdb',
      $current => "width:12px;height:12px;background:$line;border:4px solid $soft",
      default => "width:10px;height:10px;background:$line",
  };
@endphp
<!--[if mso]><span style="font-size:16px;line-height:20px;color:{{ $line ?? '#c5cfdb' }}">&#9679;</span><![endif]--><!--[if !mso]><!--><span style="display:inline-block;{{ $shape }};border-radius:50%;vertical-align:middle"></span><!--<![endif]-->
