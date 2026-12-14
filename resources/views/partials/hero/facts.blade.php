{{-- The sentence under the headline. $checked false leaves out "Checked at": the Line headline shows now on its line. --}}
<p class="facts">
  @if ($hero['since'])
    <b>{{ $hero['since'] }}</b>@if ($hero['rest'] === '.').@else, <span class="when">{{ $hero['rest'] }}</span>@endif
  @else
    @if ($checked ?? true){{ __('Checked at') }} <span class="when">{{ $now->format('H:i') }}</span>.@endif
    @if ($hero['ago'] !== null)
      <span class="when">{{ match (true) {
        $hero['ago'] === 0 => __('The last problem ended today and lasted :duration.', ['duration' => $hero['lasted']]),
        $hero['ago'] === 1 => __('The last problem was yesterday and lasted :duration.', ['duration' => $hero['lasted']]),
        default => __('The last problem was :n days ago and lasted :duration.', ['n' => $hero['ago'], 'duration' => $hero['lasted']]),
      } }}</span>
    @endif
  @endif
</p>
