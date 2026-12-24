{{-- One backup destination. Also the answer to Back up now and the last poll of a running
     backup, see MonitoringSystemController::card() and public/assets/pharos-backups.js. --}}
@php
    $run = $o['panel'];
    $state = $run === null ? '' : ($o['current'] ? '' : ($run->arrived() ? 'ok' : 'bad'));
    $start = \App\Models\BackupRun::start($passphraseSet);
    $now = $run?->progress() ?? $start;
    $title = match (true) {
        $state === 'ok' => __('Delivered and checked'),
        $state === 'bad' && $run->finished_at === null => __('No result recorded'),
        $state === 'bad' => ['archive' => __('The archive could not be made'), 'encrypt' => __('Encrypting did not work'), 'upload' => __('The upload did not work')][$run->step] ?? __('The copy could not be checked'),
        default => $now['title'],
    };
@endphp
<article class="backup-destination bk" id="bk-{{ $destination->getKey() }}" aria-labelledby="bk-{{ $destination->getKey() }}-t"
  @unless ($isFallback)
    data-progress="{{ route('admin.backup-destinations.progress', $destination) }}" data-running="{{ $o['current'] ? json_encode($now) : '' }}"
    data-start="{{ json_encode($start) }}"
    data-busy="{{ __('Backing up') }}" data-wait="{{ __('Too many backups within a minute. Wait a moment, then try again.') }}"
    data-lost="{{ __('The backup did not start. Check your connection and try again.') }}"
  @endunless>
  <div class="bk-hd"><h3 id="bk-{{ $destination->getKey() }}-t">{{ $destination->name }}</h3><span class="op-pill">{{ strtoupper($destination->driver) }}</span>
    @unless ($isFallback)<span class="bk-last"><i class="{{ $o['last']['tone'] }}" aria-hidden="true"></i><span>{{ $o['last']['text'] }}</span></span>@endunless
  </div>
  @if ($isFallback)
    <p class="op-dim"><b>{{ __('Used for the fallback copy. Backups do not go here.') }}</b></p>
  @else
    <dl class="bk-facts">
      <div><dt>{{ __('Backups there') }}</dt>@if ($o['stored'] === null)<dd class="later">{{ $o['runs']->count() > $o['failed'] ? __('Could not be counted') : __('Counted with the next backup') }}</dd>@else<dd>{{ $o['stored'] }}</dd>@endif</div>
      @if ($o['stored'] !== null)<div><dt>{{ __('Together') }}</dt><dd>{{ $o['storedBytes'] }}</dd></div>@endif
      <div><dt>{{ __('Next one') }}</dt><dd>{{ $o['next'] }}</dd></div>
      <div><dt id="bk-{{ $destination->getKey() }}-k">{{ __('Keep') }}</dt><dd><button type="button" class="bk-keep" id="bk-{{ $destination->getKey() }}-kv" aria-labelledby="bk-{{ $destination->getKey() }}-k bk-{{ $destination->getKey() }}-kv" aria-expanded="false" aria-controls="bk-{{ $destination->getKey() }}-keep"><span>{{ \App\Services\BackupRetention::label((int) $destination->keep_days) }}</span><span class="bk-change">{{ __('Change') }}</span></button></dd></div>
    </dl>
    <p class="bk-plan">{{ \App\Services\BackupRetention::plan($destination) }}</p>
    @php
      $choices = \App\Services\BackupRetention::choices($destination);
      $chosen = (int) $destination->keep_days;
      $at = collect($choices)->firstWhere('days', $chosen) ?? $choices[0];
    @endphp
    <form method="post" class="bk-ask" id="bk-{{ $destination->getKey() }}-keep" action="{{ route('admin.backup-destinations.keep', $destination) }}" hidden>
      @csrf @method('PUT')
      @include('admin.partials.backup-days', ['legend' => __('How long should backups stay at this destination?')])
      <p class="bk-ask-text" aria-live="polite">{{ $at['text'] }}</p>
      <label class="check"><input type="checkbox" name="older" value="1" @checked($destination->keep_older)><span><span>{{ __('Also clean up the backups that are there already') }}</span><small><span class="bk-ask-now">{{ $at['now'] }}</span> {{ __('Leave this off when another Pharos uses the same folder.') }}</small></span></label>
      <div class="op-acts"><button class="btn op-sm">{{ __('Save') }}</button><button class="btn ghost op-sm bk-cancel" type="button">{{ __('Cancel') }}</button></div>
    </form>
    <div>
      <div class="bk-strip" role="img" aria-label="{{ $o['sentence'] }}">@foreach ($o['nights'] as $night)<span class="{{ $night['tone'] }}" data-read="{{ $night['text'] }}"><i></i></span>@endforeach</div>
      <p class="bk-read" data-rest="{{ $o['sentence'] }}">{{ $o['sentence'] }}</p>
    </div>
    @if ($o['error'])<p class="errors">{{ $o['error'] }}</p>@endif
    @if ($o['notRemoved'])<p class="bk-left"><i aria-hidden="true"></i><span>{{ __('The last backup arrived, but the destination did not let Pharos remove old backups (:n). Allow this user to delete files there, or clean them up yourself.', ['n' => $o['notRemoved']]) }}</span></p>@endif
    <div class="bk-run {{ $state }}" @if ($run === null) hidden @endif>
      <div class="bk-run-hd"><b class="bk-title" aria-live="polite">{{ $title }}</b><span class="bk-time">{{ sprintf('%d:%02d', intdiv($now['seconds'], 60), $now['seconds'] % 60) }}</span></div>
      <div class="bk-track n{{ count($now['names']) }}" role="progressbar" aria-label="{{ __('Backup') }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $state === 'ok' ? 100 : $now['percent'] }}">
        @foreach ($now['names'] as $i => $name)
          @php $at = $i === $now['step']; $done = $state === 'ok' || $i < $now['step']; @endphp
          <span class="{{ $at && $state === 'bad' ? 'stop' : ($at && $state === '' && $now['part'] === null ? 'busy' : '') }}"><i style="--p:{{ $done ? 1 : ($at ? round($now['part'] ?? 0, 3) : 0) }}"></i></span>
        @endforeach
      </div>
      <ol class="bk-steps n{{ count($now['names']) }}">@foreach ($now['names'] as $i => $name)<li @class(['at' => $i === $now['step'] && $state !== 'ok'])>{{ $name }}</li>@endforeach</ol>
      <p class="bk-note" data-note="{{ __('You can leave this page. The backup goes on, and the result is here when you come back.') }}">{{ match ($state) {
        'ok' => \App\Services\StatusTimeline::sentence(__(':size in :time. The copy at the destination is the same as the archive.', ['size' => \App\Support\Bytes::human((int) $run->bytes_total), 'time' => $run->took()])).($run->removed ? ' '.__('Old backups removed: :n.', ['n' => $run->removed]) : ''),
        'bad' => $run->reason(),
        default => __('You can leave this page. The backup goes on, and the result is here when you come back.'),
      } }}</p>
    </div>
  @endif
  @if ($destination->tested_at)
    <p class="dest-test {{ $destination->test_error ? 'bad' : 'ok' }}"><i aria-hidden="true"></i><span>
      @if ($destination->test_error)
        <b>{{ __('Test failed, :time.', ['time' => $destination->tested_at->format('H:i')]) }}</b> {{ $destination->test_error }}
      @else
        <b>{{ __('Test passed, :time.', ['time' => $destination->tested_at->format('H:i')]) }}</b> {{ __('Connected, wrote and removed a 1 KB test file in :seconds s.', ['seconds' => number_format(($destination->test_ms ?? 0) / 1000, 1)]) }}
      @endif
    </span></p>
  @endif
  <div class="op-acts bk-acts">
    @unless ($isFallback)
      <form method="post" action="{{ route('admin.backup-destinations.run', $destination) }}" data-backup>@csrf<button class="btn op-sm" @disabled($o['current'])>{{ $o['current'] ? __('Backing up') : ($state === 'bad' ? __('Try again') : __('Back up now')) }}</button></form>
    @endunless
    <form method="post" action="{{ route('admin.backup-destinations.test', $destination) }}">@csrf<button class="btn ghost op-sm" @disabled($o['current'])>{{ __('Test') }}</button></form>
    <form method="post" class="bk-rm" action="{{ route('admin.backup-destinations.destroy', $destination) }}"
          data-confirm-title="{{ __('Remove :name?', ['name' => $destination->name]) }}"
          data-confirm="{{ __('Pharos stops sending backups there and forgets this history. The backups at the destination stay where they are.') }}"
          data-confirm-action="{{ __('Remove destination') }}">@csrf @method('DELETE')<button class="linkbtn">{{ __('Remove destination') }}</button></form>
  </div>
  @if (! $isFallback && $o['rows'])
    @php
      $counts = ['n' => $o['stored'], 'ok' => $o['runs']->count() - $o['failed'], 'failed' => $o['failed']];
      $count = $destination->stored_files === null
        ? ($o['failed'] ? __(':ok delivered, :failed failed', $counts) : __(':ok delivered', $counts))
        : ($o['failed'] ? __(':n there, :failed failed', $counts) : __(':n there', $counts));
    @endphp
    <details class="beta-disclosure bk-all"><summary>{{ __('History') }}<span class="bk-count">{{ $count }}</span><span class="beta-chevron" aria-hidden="true">⌄</span></summary>
      <div class="bk-scroll"><table class="bk-table"><thead><tr><th scope="col">{{ __('When') }}</th><th scope="col">{{ __('Started') }}</th><th scope="col" class="n">{{ __('Size') }}</th><th scope="col" class="n">{{ __('Took') }}</th><th scope="col">{{ __('Result') }}</th></tr></thead><tbody>
        @foreach ($o['rows'] as ['at' => $at, 'bytes' => $bytes, 'run' => $row])
          @php $when = \Carbon\CarbonImmutable::createFromTimestamp($at, \App\Services\Clock::timezone()); @endphp
          <tr @class(['before' => $row === null, 'bad' => $row && ! $row->arrived(), 'gone' => $row?->removed_at !== null, 'new' => $state === 'ok' && $row?->is($run)])><td>{{ $when->translatedFormat($when->isCurrentYear() ? 'D j M, H:i' : 'D j M Y, H:i') }}</td><td>{{ $row === null ? '' : ($row->nightly ? __('Nightly') : __('By hand')) }}</td><td class="n">{{ $bytes === null ? '' : \App\Support\Bytes::human($bytes) }}</td><td class="n">{{ $row?->arrived() ? $row->took() : '' }}</td><td class="res"><i aria-hidden="true"></i>@if ($row === null)<span class="wide">{{ __('At the destination') }}</span><span class="slim">{{ __('There') }}</span>@elseif ($row->removed_at)<span class="wide">{{ __('Removed after :n days', ['n' => $row->lasted()]) }}</span><span class="slim">{{ __('Removed') }}</span>@elseif ($row->arrived())<span class="wide">{{ __('Delivered and checked') }}</span><span class="slim">{{ __('Delivered') }}</span>@else{{ $row->reason() }}@endif</td></tr>
        @endforeach
      </tbody></table></div>
      <p class="op-dim bk-foot"><button class="linkbtn bk-more" type="button" hidden>{{ __('Show all :n', ['n' => count($o['rows'])]) }}</button> <span>{{ $o['before'] }}</span></p>
    </details>
  @endif
</article>
