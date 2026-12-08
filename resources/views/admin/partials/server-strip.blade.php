{{-- The strip under a server (CPU, RAM, Disk, Temp) or a container (State, CPU, RAM, Restarts,
     Health) on the Components screen. Cells come from App\Services\ServerStrip. --}}
<div class="mxbar @if ($docker) dk @endif">
  @foreach ($cells as $cell)
    <div @class(['g', 'hi' => $cell['hi'], 'off' => $cell['off']])>
      <div class="t"><span class="k">{{ $cell['key'] }}</span><span class="v">{{ $cell['value'] }}</span></div>
      <div @class(['bar', 'none' => $cell['width'] === null && $docker])>@if ($cell['width'] !== null)<i style="width:{{ $cell['width'] }}%"></i>@endif @if ($cell['mark'] !== null)<s style="left:{{ $cell['mark'] }}%"></s>@endif</div>
      <span class="lim">{{ $cell['note'] !== '' ? $cell['note'] : "\u{00a0}" }}</span>
    </div>
  @endforeach
</div>
