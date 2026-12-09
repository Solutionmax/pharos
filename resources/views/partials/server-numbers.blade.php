{{-- Under the name of a server whose admin ticked "Show the numbers on the public page": disk and
     temperature while the agent reports, then the span of the chart beside it. CPU and RAM are in the
     key of the chart (partials/server-lines). "when": the live refresh brings it up to date in place. --}}
<span class="desc mx when">@foreach ($notes as $cell)<span class="p">{{ $cell['key'] }} <b @class(['hi' => $cell['hi']])>{{ $cell['value'] }}</b></span> <span class="sep">·</span> @endforeach<span class="p">{{ __('Last 24 hours') }}</span></span>
