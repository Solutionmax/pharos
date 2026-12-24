{{-- The terms a backup can stay for, as one row of buttons. $chosen is the one that is on. --}}
<fieldset class="bk-days">
  <legend>{{ $legend }}</legend>
  @foreach ($choices ?? array_map(fn (int $days) => ['days' => $days, 'label' => \App\Services\BackupRetention::label($days)], \App\Services\BackupRetention::DAYS) as $choice)
    <label><input type="radio" name="keep_days" value="{{ $choice['days'] }}" @checked($choice['days'] === $chosen) @isset($choice['text']) data-text="{{ $choice['text'] }}" data-now="{{ $choice['now'] }}" @endisset><span>{{ $choice['label'] }}@if ($choice['days'] === \App\Services\BackupRetention::ADVISED) <em>{{ __('Recommended') }}</em>@endif</span></label>
  @endforeach
</fieldset>
