{{-- CPU, RAM, disk and temperature of a server under its name on the public page. Only when its
     admin ticked "Show the numbers on the public page", and only while the agent reports. --}}
@php
  $numbersAgent = $component->source === 'agent' ? $component->serverAgent : null;
  $numbers = $numbersAgent && $numbersAgent->show_numbers && ! $numbersAgent->isSilent()
    ? array_values(array_filter(app(\App\Services\ServerStrip::class)->server($numbersAgent) ?? [], fn (array $cell) => ! $cell['off']))
    : [];
@endphp
@if ($numbers !== [])
  <span class="desc mx">@foreach ($numbers as $cell)<span class="p">{{ $cell['key'] }} <b @class(['hi' => $cell['hi']])>{{ $cell['value'] }}</b></span>@unless ($loop->last) <span class="sep">·</span> @endunless @endforeach</span>
@endif
