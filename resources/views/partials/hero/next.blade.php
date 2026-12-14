@if ($nextWork)
  @php $toGo = \App\Services\StatusTimeline::daysUntil($nextWork->starts_at, $now); @endphp
  <a class="next" href="#maintenance-{{ $nextWork->id }}">
    <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 17v5M9 3h6l-1 6 3 3v2H7v-2l3-3-1-6Z"/></svg>
    <span class="when">{{ match ($toGo) { 0 => __('Coming up today:'), 1 => __('Coming up tomorrow:'), default => __('Coming up in :n days:', ['n' => $toGo]) } }}</span>
    <b>{{ $nextWork->title }}</b>
  </a>
@endif
