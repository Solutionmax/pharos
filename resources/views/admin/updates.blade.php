@extends('layouts.admin')
@section('title', __('Updates'))
@section('content')

@if ($versionPinned)
  <x-note id="updates.pinned" warn>
    <b>{{ __('The version is pinned in .env.') }}</b> <span class="mono">{{ __('PHAROS_VERSION') }}</span> {{ __('is set there, and
    an update never replaces') }} <span class="mono">{{ __('.env') }}</span>{{ __(', so after installing a release this
    screen would keep reporting the old version and offer the same update again. Remove that line;
    the version then comes from the code, which is what an update actually replaces.') }}
  </x-note>
@endif

@if ($olderImage)
  <x-note id="updates.image" warn>
    {{ __('This server runs the :old container image. Pull :image to get its server settings (Apache hardening).', ['old' => $olderImage, 'image' => 'ghcr.io/solutionmax/pharos:'.$current]) }}
  </x-note>
@endif

@include('partials.pagehead', [
  'title' => __('Updates'),
  'sub' => __('What you are running, and what is available'),
  'action' => ['url' => route('admin.updates', ['refresh' => 1]), 'label' => __('Check again')],
])

@php
  $state = $check['state'];
  // "Up to date" is a claim; it is only made when the server was actually asked.
  $confirmedCurrent = $state === 'ok' && ! $available;
  $stateText = match ($state) {
    'no_release' => 'No release published yet',
    'unreachable' => 'Release server not reachable',
    'invalid' => 'Manifest refused: not signed by our key',
    'stale' => 'Manifest refused: older than a release this installation already saw',
    'disabled' => 'Checking is switched off',
    default => 'No release information',
  };
  // A security fix this installation does not have yet (App\Services\UpdateNotice): required or recommended.
  $security = $notice['security'] ?? null;
  $required = $security !== null && $security['level'] === \App\Services\UpdateNotice::REQUIRED;
@endphp

<div class="op-kpis">
  <div class="op-kpi {{ $available ? ($required ? 'bad' : 'warn') : ($confirmedCurrent ? 'good' : '') }}">
    <span class="k">{{ __('Installed') }}</span>
    <span class="v">{{ $current }}</span>
    <span class="n">@if ($security){{ $required ? __('Security update available') : __('Recommended update available') }}@else{{ $available ? __('An update is available') : ($confirmedCurrent ? __('Up to date') : __('No newer release known')) }}@endif</span>
    {{-- The one place Pharos asks for something: a small badge, no sentence. --}}
    <a class="gh-badge" href="https://github.com/Solutionmax/pharos" target="_blank" rel="noopener"><span class="gh-l"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27.68 0 1.36.09 2 .27 1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.013 8.013 0 0016 8c0-4.42-3.58-8-8-8z"/></svg><span class="t">{{ __('Open source') }}</span></span><span class="gh-r">★ {{ __('Star on GitHub') }}</span></a>
  </div>
  <div class="op-kpi">
    <span class="k">{{ __('Available') }}</span>
    <span class="v">{{ $state === 'ok' ? $latest['version'] : __('Unknown') }}</span>
    <span class="n">
      @if ($state === 'ok')
        @php $releasedAt = \App\Services\Updater::releasedAt($latest); @endphp
        {{ $releasedAt !== null ? __('Released ').\Carbon\CarbonImmutable::createFromTimestampUTC($releasedAt)->toDateString() : __('Release date unknown') }}@if ($security) {{ __('· security release') }}@endif
      @else
        {{ __($stateText) }}@if ($check['error'])<br><span class="mono" style="font-size:11px">{{ $check['error'] }}</span>@endif
      @endif
    </span>
  </div>
  <div class="op-kpi">
    <span class="k">{{ __('How this install updates') }}</span>
    <span class="v" style="font-size:19px">{{ $managed ? __('From the host') : ($writable ? __('By itself') : __('By hand')) }}</span>
    <span class="n">{{ $managed ? ($hostReady ? __('Docker image, pulled by the updater service') : __('Docker image, pulled outside the app')) : ($writable ? __('Downloads and replaces its own files') : __('The directory is not writable')) }}@if ($autoCheck && $manifestHost) {{ __('· Checks') }} {{ $manifestHost }} {{ __('every hour') }} @endif</span>
  </div>
</div>

<p class="note" style="margin:-4px 0 16px">
  @if ($checkedAt)
    {{ __('Last checked') }} {{ $checkedAt->gt(now()->subMinute()) ? __('just now') : $checkedAt->diffForHumans() }}@if ($autoCheck) {{ __('· next automatic check in') }} {{ $nextCheckAt->diffForHumans(['parts' => 1, 'syntax' => \Carbon\Carbon::DIFF_ABSOLUTE]) }}@endif
  @else
    {{ __('Never checked yet') }}
  @endif
</p>

@if ($security)
  {{-- What the update closes. Every cell comes from the signed manifest and is printed as text, escaped. --}}
  <section class="op-card" id="security-fixes" aria-labelledby="security-fixes-title" style="margin-bottom:18px">
    <header>
      <h3 id="security-fixes-title">{{ __('Security fixes in :fixed_in', ['fixed_in' => $security['fixed_in']]) }}</h3>
      <span class="hint">{{ __('You run :current · closed in :fixed_in', ['current' => $current, 'fixed_in' => $security['fixed_in']]) }}</span>
    </header>
    <div class="scroll">
      <table class="op-table">
        <thead><tr><th>{{ __('Advisory') }}</th><th>{{ __('What it is') }}</th><th>{{ __('What it means for this installation') }}</th><th>{{ __('Severity') }}</th></tr></thead>
        <tbody>
          @foreach ($security['advisories'] as $advisory)
            <tr>
              <td style="white-space:nowrap"><b class="mono">{{ $advisory['id'] }}</b>@if ($advisory['package'])<br><span class="sub mono">{{ $advisory['package'] }}</span>@endif</td>
              <td>{{ $advisory['title'] }}</td>
              <td>{{ $advisory['impact'] }}</td>
              <td><span class="ix-state {{ in_array($advisory['severity'], ['critical', 'high'], true) ? 'b' : 'w' }}">{{ match ($advisory['severity']) {
                'critical' => __('Critical'),
                'high' => __('High'),
                'medium' => __('Medium'),
                default => __('Low'),
              } }}</span></td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </section>
@endif

@if ($available && ($latest['notes'] ?? false))
  <div class="op-card" style="margin-bottom:18px">
    <header><h3>{{ __('What is in') }} {{ $latest['version'] }}</h3></header>
    {{-- Same rules as an incident update: Markdown in, HTML escaped, no javascript: links. --}}
    <div class="panel-bd"><div class="md note">{!! Str::markdown($latest['notes'], ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}</div></div>
  </div>
@endif

<section class="op-card" style="margin-bottom:18px">
  <header><h3>{{ __('Install') }}</h3>@if ($security)<span class="ix-state {{ $required ? 'b' : 'w' }}" style="margin-left:auto">{{ $required ? __('Security update') : __('Recommended update') }}</span>@elseif ($available)<span class="ix-state w" style="margin-left:auto">{{ $latest['version'] }} {{ __('available') }}</span>@else<span class="ix-state ok" style="margin-left:auto">{{ __('Nothing to install') }}</span>@endif</header>
  <div class="bd" style="display:flex;flex-direction:column;gap:14px">
    @if (! $available)
      @if ($autoCheck)
        <p class="note">{{ __('Nothing to do. Pharos checks once an hour, and you can force it with') }} <b>{{ __('Check again') }}</b>.</p>
      @else
        <p class="note">{{ __('Nothing to do. Automatic checks are off, so Pharos only checks when you press') }} <b>{{ __('Check again') }}</b>.</p>
      @endif
    @elseif ($managed && $hostReady)
      <x-note id="updates.host-updater">
        {{ __('Install hands the release number to the updater service on the Docker host. It pulls') }}
        <span class="mono">{{ $hostUpdater['image'] }}:{{ $latest['version'] }}</span>{{ __(', restarts the app and the scheduler, and starts the version you run now again if the new one does not come up healthy.') }}
        @if ($sqlite) {{ __('Your SQLite database is copied to') }} <span class="mono">storage/app/backups</span> {{ __('first.') }} @else {{ __('Your database is copied to storage/app/backups first when it is MySQL; take a dump yourself for any other database, because the update runs migrations.') }} @endif
      </x-note>
      @if (($hostProgress['state'] ?? '') === 'failed' && ($hostProgress['target'] ?? '') === $latest['version'])
        <x-note id="updates.host-failed" warn>
          <b>{{ __('The last attempt to install :version did not work.', ['version' => $latest['version']]) }}</b> {{ $hostProgress['message'] }}
        </x-note>
      @endif
      <form method="POST" action="{{ route('admin.updates.apply') }}"
            data-job="host" data-progress="{{ route('admin.updates.host') }}" data-target="{{ $latest['version'] }}"
            data-confirm-title="Install {{ $latest['version'] }}?"
            data-confirm="{{ __('The updater service pulls the new image and restarts the app and the scheduler: Pharos is <strong>unavailable for about a minute</strong>. Your settings and data stay on their volumes, and a copy of the database is made first.') }}"
            data-confirm-action="{{ __('Install update') }}"
            data-confirm-safe="1">
        @csrf
        <button class="btn" type="submit">{{ __('Install') }} {{ $latest['version'] }}</button>
      </form>
    @elseif ($managed)
      <x-note id="updates.managed">
        <b>{{ __('Update on the Docker host.') }}</b> {{ __('This installation has no connected host updater.
        The app cannot pull or restart its own container.') }}
      </x-note>
      @if ($hostUpdater && $hostUpdater['problem'] !== '')
        <x-note id="updates.host-problem" warn>
          <b>{{ __('The updater service runs, but cannot update this installation:') }}</b> {{ $hostUpdater['problem'] }}
        </x-note>
      @else
        <p class="note"><b>{{ __('One step, once, and Install works here too.') }}</b> {{ __('The updater service in the current compose.yaml installs a release when you press Install. To add it on the Docker host:') }}</p>
        <ul class="note">
          <li>{{ __('Installed with the installer: run it again.') }} <span class="mono">{{ 'curl -fsSL https://pharos.solutionmax.net/get | sh' }}</span></li>
          <li>{{ __('Installed from a clone of the repository: in that directory run') }} <span class="mono">{{ 'git pull && docker compose pull && docker compose up -d' }}</span></li>
          <li>{{ __('Only compose.yaml and .env: in their directory run') }} <span class="mono">{{ 'curl -fsSLo compose.yaml '.\App\Services\HostUpdater::COMPOSE_URL.' && docker compose pull && docker compose up -d' }}</span></li>
        </ul>
      @endif
      <p class="note">{{ __('Or update by hand, as before.') }} {{ __('On the Docker host, open the directory containing') }} <span class="mono">{{ __('compose.yaml') }}</span> {{ __('and run:') }}</p>
      <p class="note mono">{{ __('docker compose pull && docker compose up -d') }}</p>
      <p class="note">{{ __('If') }} <span class="mono">{{ __('PHAROS_VERSION') }}</span> {{ __('is pinned in your Compose environment or') }} <span class="mono">{{ __('.env') }}</span>{{ __(', change it to') }} <b>{{ $latest['version'] }}</b> {{ __('first. After the containers restart, return here and check the installed version.') }}</p>
    @elseif ($writable)
      <x-note id="updates.how-it-installs">
        {{ __('The archive is downloaded, checked against a signature made with our key, and only then
        unpacked. Your') }} <b>{{ __('.env') }}</b>{{ __(', database and uploads are left alone, and the version you are
        running now is copied to') }} <span class="mono">{{ __('storage/app/backups') }}</span> {{ __('first.') }}
        @if ($sqlite) {{ __('Your SQLite database is copied into the backup as well.') }} @else {{ __('Your database is') }} <b>{{ __('not') }}</b> {{ __('in that backup: take a dump before installing, because the update runs migrations.') }} @endif
      </x-note>
      <form method="POST" action="{{ route('admin.updates.apply') }}"
            data-job="update" data-progress="{{ route('admin.updates.backup.progress') }}"
            data-confirm-title="Install {{ $latest['version'] }}?"
            data-confirm="{{ __('Pharos replaces its own files and is <strong>briefly unavailable</strong> while it does. Your settings, uploads and database are kept, and the current version is backed up first.') }}"
            data-confirm-action="{{ __('Install update') }}"
            data-confirm-safe="1">
        @csrf
        <button class="btn" type="submit">{{ __('Install') }} {{ $latest['version'] }}</button>
      </form>
    @else
      <x-note id="updates.not-writable">
        <b>{{ __('The application directory is not writable') }}</b>{{ __(', so Pharos cannot update itself. Either give
        the web user write access, or update over SSH:') }}
      </x-note>
<pre>cd {{ base_path() }}
php artisan pharos:update</pre>
    @endif
  </div>
</section>

<x-note id="updates.safe" style="margin-bottom:16px">
  {{ __('Every release manifest is signed with the key that also signs licences, with a different purpose
  field so one can never be replayed as the other. An unsigned or tampered manifest, or an archive
  whose checksum does not match, is refused before anything is written. A failed check reads as') }}
  <b>{{ __('no news') }}</b>{{ __(', never as an error on your status page.') }}
</x-note>

@if ($managed)
<x-note id="updates.managed-backups" style="margin-top:18px">
  <b>{{ __('No code backups in Docker.') }}</b> {{ __('The code comes from the image, so there is no copy of it to roll back to. Keep your data safe with') }}
  <a href="{{ route('admin.system-monitoring') }}">{{ __('Remote backups') }}</a>{{ __('.') }}
  @if ($backups)
    {{ __('Before an update through the updater service the database is copied to') }} <span class="mono">storage/app/backups</span>{{ __('; the newest copy:') }}
    <a href="{{ route('admin.updates.backup.download', $backups[0]['name']) }}">{{ $backups[0]['name'] }}</a>{{ __('.') }}
  @endif
</x-note>
@else
<section class="op-card" aria-labelledby="backups-title">
  <header>
    <h3 id="backups-title">{{ __('Backups kept') }}</h3><span class="hint mono">{{ __('storage/app/backups') }}</span>
    <form method="POST" action="{{ route('admin.updates.backup') }}" id="backup-form" data-job="backup" data-progress="{{ route('admin.updates.backup.progress') }}">
      @csrf
      <button class="btn op-sm" type="submit">{{ __('Back up now') }}</button>
    </form>
  </header>
  @if ($backups)
    <div class="scroll">
      <table class="op-table">
        <thead><tr><th>{{ __('Version') }}</th><th>{{ __('Taken') }}</th><th>{{ __('Size') }}</th><th></th></tr></thead>
        <tbody>
          @foreach ($backups as $backup)
            <tr>
              <td><b>{{ $backup['version'] }}</b> <span class="sub mono">{{ $backup['name'] }}</span></td>
              <td>{{ $backup['created_at']->copy()->setTimezone(\App\Services\Clock::timezone())->translatedFormat('j M Y H:i') }} <span class="sub">{{ $backup['created_at']->diffForHumans() }}</span></td>
              <td class="num">{{ \App\Support\Bytes::human($backup['size']) }}</td>
              <td>
                <span class="rowacts">
                  <a href="{{ route('admin.updates.backup.download', $backup['name']) }}">{{ __('Download') }}</a>
                  <form method="POST" action="{{ route('admin.updates.backup.rollback', $backup['name']) }}"
                        data-job="rollback" data-progress="{{ route('admin.updates.backup.progress') }}" data-after="{{ route('admin.login', ['after' => 'rollback']) }}"
                        data-confirm-title="Roll back to {{ $backup['version'] }}?"
                        data-confirm="Pharos replaces its own files with the copy taken on {{ $backup['created_at']->copy()->setTimezone(\App\Services\Clock::timezone())->translatedFormat('j M Y H:i') }} and, on SQLite, puts that copy of the database back too. Everything entered since then is lost from the app, but not from the safety backup Pharos makes first. The page is briefly unavailable."
                        data-confirm-action="{{ __('Roll back') }}">
                    @csrf
                    <button type="submit">{{ __('Roll back') }}</button>
                  </form>
                  <form method="POST" action="{{ route('admin.updates.backup.destroy', $backup['name']) }}"
                        data-confirm-title="Remove backup {{ $backup['name'] }}?"
                        data-confirm="This is the copy of {{ $backup['version'] }} taken on {{ $backup['created_at']->copy()->setTimezone(\App\Services\Clock::timezone())->translatedFormat('j M Y H:i') }}. Once removed, there is nothing to put back."
                        data-confirm-action="{{ __('Remove backup') }}">
                    @csrf @method('DELETE')
                    <button type="submit">{{ __('Delete') }}</button>
                  </form>
                </span>
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
  @if (! $backups)
    <div class="bd">
      <p class="note">{{ __('No backups yet. The first update creates one, or press') }} <b>{{ __('Back up now') }}</b>.</p>
    </div>
  @endif
</section>

<x-note id="updates.backups" style="margin-top:18px">
  @if ($sqlite){{ __('The SQLite database is copied into the backup, so putting a folder back puts the data of that moment back too.') }} @else {{ __('Your database is not in these backups: dump it before an update; the update runs migrations.') }} @endif
  {{ __('Each update copies the version it replaces into') }} <span class="mono">{{ __('storage/app/backups') }}</span>
  {{ __('before writing anything. Pharos keeps the newest') }} {{ \App\Services\InstallSettings::keepBackups() ?: 'all' }} {{ __('(set under') }} <a href="{{ route('admin.settings') }}">{{ __('Settings → General') }}</a>{{ __('); older ones go when a new one is made.') }} <b>{{ __('Roll back') }}</b> {{ __('puts a folder back, after copying what it replaces into a
  backup of its own, so a rollback can be undone too.') }}
</x-note>
@endif


{{-- One dialog for the three jobs that rewrite the install: update, backup, rollback.
     Each shows its steps as the server reports them; without JS the forms post as before. --}}
<dialog class="modal job" id="job-dialog" aria-labelledby="job-title">
  <div class="panel">
    <div class="panel-hd"><span class="job-dot" aria-hidden="true"></span><h3 id="job-title">{{ __('Working…') }}</h3><span class="hint mono" data-pct></span></div>
    <div class="panel-bd">
      <ol class="job-steps" data-steps></ol>
      <progress class="bar" data-bar></progress>
      <p class="job-say mono" data-say>{{ __('Starting…') }}</p>
      <div class="modal-act"><button type="button" class="btn ghost" data-close disabled>{{ __('Close') }}</button></div>
    </div>
  </div>
</dialog>

<script @nonce>
(function () {
  var dialog = document.getElementById('job-dialog');
  if (!dialog || !window.fetch || !dialog.showModal) return;
  var q = function (sel) { return dialog.querySelector(sel); };
  var title = q('#job-title'), steps = q('[data-steps]'), bar = q('[data-bar]'), say = q('[data-say]'), pct = q('[data-pct]'), close = q('[data-close]');
  // Stage order per job, as the server reports them; the words are what the operator reads.
  var jobs = {
    update:   {title: 'Installing the update', steps: [['download', 'Downloading the release'], ['verify', 'Checking the signed checksum'], ['unpack', 'Unpacking'], ['backup', 'Backing up the current version'], ['install', 'Installing the new files'], ['migrate', 'Running migrations'], ['finishing', 'Clearing caches']]},
    // Docker: the updater service does the work on the host, this screen only follows it.
    host:     {title: 'Installing the update', steps: [['backup', 'Copying the database'], ['request', 'Handing over to the updater service'], ['check', 'Checking the release'], ['pull', 'Pulling the new image'], ['restart', 'Restarting app and scheduler'], ['health', 'Waiting for the new version to answer']]},
    backup:   {title: 'Making a backup', steps: [['counting', 'Counting files'], ['code', 'Copying code'], ['vendor', 'Copying vendor'], ['database', 'Copying the database'], ['finishing', 'Finishing']]},
    rollback: {title: 'Rolling back', steps: [['safety', 'Keeping a safety copy of now'], ['code', 'Restoring code'], ['vendor', 'Restoring vendor'], ['database', 'Restoring the database'], ['finishing', 'Clearing caches']]}
  };
  var fmt = function (n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u202f'); };
  var running = false;

  function open(job) {
    title.textContent = jobs[job].title;
    steps.innerHTML = '';
    jobs[job].steps.forEach(function (st) {
      var li = document.createElement('li'); li.dataset.stage = st[0]; li.innerHTML = '<i></i><span></span>'; li.querySelector('span').textContent = st[1]; steps.appendChild(li);
    });
    bar.hidden = false; bar.removeAttribute('value'); say.textContent = 'Starting…'; pct.textContent = '';
    dialog.classList.remove('bad', 'ok'); close.disabled = true; running = true;
    dialog.showModal();
  }
  function mark(stage) {
    var seen = false;
    steps.querySelectorAll('li').forEach(function (li) {
      if (seen) { li.className = ''; return; }
      if (li.dataset.stage === stage) { li.className = 'now'; seen = true; return; }
      li.className = 'done';
    });
  }
  function show(s) {
    if (s.state === 'idle' || s.state === 'failed') return;
    mark(s.stage);
    if (s.total) { bar.max = s.total; bar.value = s.done; pct.textContent = Math.floor(100 * s.done / s.total) + '%'; say.textContent = fmt(s.done) + ' / ' + fmt(s.total) + ' files'; }
    else { bar.removeAttribute('value'); say.textContent = ''; }
  }
  function finish(text, bad) {
    running = false; bar.hidden = true; pct.textContent = '';
    steps.querySelectorAll('li').forEach(function (li) { if (bad) { if (li.className === 'now') li.className = 'bad'; } else { li.className = 'done'; } });
    say.textContent = text; dialog.classList.add(bad ? 'bad' : 'ok'); close.disabled = false; close.focus();
  }
  close.addEventListener('click', function () { dialog.close(); });
  // Escape closes the dialog; while a job runs it must not, the server is still busy.
  dialog.addEventListener('cancel', function (event) { if (running) event.preventDefault(); });

  // The POST only hands the release to the updater service and answers at once. The app is
  // replaced while this runs, so a poll that fails is the restart, not an error; the dialog
  // ends when the new version answers, when the updater reports a failure, or after 8 minutes.
  function host(form, btn) {
    var target = form.dataset.target, deadline = Date.now() + 8 * 60 * 1000;
    btn.disabled = true; open('host'); mark('backup'); say.textContent = 'Copying the database…';
    function stop(text) { finish(text, true); btn.disabled = false; }
    function tick() {
      if (Date.now() > deadline) return stop('No word from the updater service for 8 minutes. Reload this page to see which version runs; on the Docker host, docker compose logs updater says more.');
      fetch(form.dataset.progress, {credentials: 'same-origin', headers: {Accept: 'application/json'}})
        .then(function (r) {
          // A login page is not the restart: polling on would only wait out the 8 minutes.
          if (r.redirected || r.status === 401 || r.status === 403) { stop('You were signed out during the update. Sign in again and open Updates to see which version runs.'); return null; }
          return r.json();
        })
        .then(function (s) {
          if (!s) return;
          if (s.state === 'failed') { if (s.stage === 'rollback') mark('health'); return stop(s.message || 'Update failed.'); }
          if (s.state === 'done' && s.current === target) {
            finish(s.message || 'Pharos ' + target + ' runs.');
            return setTimeout(function () { location.href = location.href; }, 3000);
          }
          if (s.stage && s.stage !== 'done') mark(s.stage === 'rollback' ? 'health' : s.stage);
          if (s.message) say.textContent = s.message;
          setTimeout(tick, 1500);
        })
        .catch(function () { say.textContent = 'The app is restarting…'; setTimeout(tick, 2000); });
    }
    fetch(form.action, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name=_token]').value}})
      .then(function (r) {
        if (!/json/.test(r.headers.get('content-type') || '')) throw new Error('Update failed (HTTP ' + r.status + ').');
        return r.json();
      })
      .then(function (j) {
        if (!j.ok) throw new Error(j.message || 'Update failed.');
        mark('request'); say.textContent = j.message || '';
        setTimeout(tick, 1000);
      })
      .catch(function (err) { stop(err.message || 'Update failed.'); });
  }

  // Install, Back up now and every Roll back go the same way: POST over fetch,
  // poll the progress endpoint meanwhile, reload once the server has answered.
  document.addEventListener('submit', function (event) {
    var form = event.target.closest('form[data-progress]');
    // A guarded form first goes through the confirm dialog; it comes back with confirmed=yes.
    if (!form || (form.dataset.confirm && form.dataset.confirmed !== 'yes')) return;
    event.preventDefault();
    var job = form.dataset.job || 'backup', btn = form.querySelector('button');
    if (job === 'host') return host(form, btn);
    var failed = {update: 'Update failed', backup: 'Backup failed', rollback: 'Rollback failed'}[job];
    function poll() {
      return fetch(form.dataset.progress, {credentials: 'same-origin', headers: {Accept: 'application/json'}}).then(function (r) { return r.json(); }).then(show).catch(function () {});
    }
    btn.disabled = true; open(job);
    // `php artisan serve` is single-threaded, so there the polls queue behind the
    // POST and the steps only move at the end. Real web servers are fine.
    var timer = setInterval(poll, 500);
    fetch(form.action, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name=_token]').value}})
      .then(function (r) {
        if (!/json/.test(r.headers.get('content-type') || '')) throw new Error(failed + ' (HTTP ' + r.status + ').');
        return r.json();
      })
      .then(function (j) {
        clearInterval(timer);
        return poll().then(function () {
          if (!j.ok) throw new Error(j.message || failed + '.');
          finish(j.message || 'Backup made: ' + j.name + ' (' + j.size + ')');
          // The fresh page carries the new version, table and flash; a rollback gets a moment longer to be read.
          setTimeout(function () { location.href = form.dataset.after || location.href; }, job === 'backup' ? 1500 : 4000);
        });
      })
      .catch(function (err) { clearInterval(timer); finish(err.message || failed + '.', true); btn.disabled = false; });
  });
})();
</script>
@push('head')
<style>
.modal.job .panel-hd{display:flex;align-items:center;gap:10px}
.modal.job .panel-hd h3{flex:1}
.job-dot{width:10px;height:10px;border-radius:50%;background:var(--brand);position:relative;flex:none}
.job-dot::after{content:"";position:absolute;inset:-4px;border-radius:50%;border:2px solid var(--brand);opacity:0;animation:job-ring 1.4s ease-out infinite}
.modal.job.ok .job-dot{background:var(--green)}.modal.job.ok .job-dot::after{animation:none}
.modal.job.bad .job-dot{background:var(--red)}.modal.job.bad .job-dot::after{animation:none}
@keyframes job-ring{0%{transform:scale(.6);opacity:.9}100%{transform:scale(1.8);opacity:0}}
.job-steps{list-style:none;margin:0 0 14px;padding:0;display:grid;gap:6px;font-size:13px;color:var(--ink-3)}
.job-steps li{display:flex;align-items:center;gap:10px;transition:color .2s}
.job-steps li i{width:16px;height:16px;border-radius:50%;border:1.5px solid var(--line);flex:none;display:inline-grid;place-items:center;font:10px/1 ui-monospace,monospace;font-style:normal}
.job-steps li.now{color:var(--ink)}
.job-steps li.now i{border-color:var(--brand);border-top-color:transparent;animation:job-spin .8s linear infinite}
.job-steps li.done{color:var(--ink-2)}
.job-steps li.done i{background:var(--green);border-color:var(--green)}
.job-steps li.done i::before{content:"✓";color:#fff}
.job-steps li.bad{color:var(--red-ink)}
.job-steps li.bad i{background:var(--red);border-color:var(--red)}
.job-steps li.bad i::before{content:"!";color:#fff}
@keyframes job-spin{to{transform:rotate(360deg)}}
.job-say{margin:8px 0 0;font-size:12px;color:var(--ink-3);min-height:1.4em}
.modal.job.bad .job-say{color:var(--red-ink)}
.modal.job .bar[hidden]{display:none}
.modal.job .bar{width:100%;height:8px;border:0;border-radius:4px;overflow:hidden;background:var(--line);accent-color:var(--brand);-webkit-appearance:none;appearance:none}
.modal.job .bar::-webkit-progress-bar{background:var(--line);border-radius:4px}
.modal.job .bar::-webkit-progress-value{background:var(--brand);border-radius:4px;transition:width .3s var(--ease)}
.modal.job .bar::-moz-progress-bar{background:var(--brand);border-radius:4px}
/* No value yet: a sliding band until the first sample arrives. */
.modal.job .bar:indeterminate::-webkit-progress-bar,.modal.job .bar:indeterminate::-moz-progress-bar{background:linear-gradient(90deg,var(--line) 0 35%,var(--brand) 50%,var(--line) 65% 100%) 0 0/200% 100%;animation:bar-slide 1.2s linear infinite}
@keyframes bar-slide{to{background-position:-200% 0}}
@media (prefers-reduced-motion:reduce){.job-dot::after,.job-steps li.now i,.modal.job .bar:indeterminate::-webkit-progress-bar,.modal.job .bar:indeterminate::-moz-progress-bar{animation:none}.job-steps li.now i{border-top-color:var(--brand)}.modal.job .bar:indeterminate::-webkit-progress-bar{background:var(--brand-soft)}}
</style>
@endpush
@endsection
