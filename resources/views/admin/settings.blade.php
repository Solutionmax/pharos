@extends('layouts.admin')
@section('title', __('Settings'))
{{-- Every field on this screen shows its own error inline; opt out of the global list so it is not said twice. --}}
@section('own-errors', 'yes')
@section('content')
@php
  $tabLabels = ['general' => 'General', 'mail' => 'Central mail', 'sso' => 'Single sign on'];
  $tabSubs = [
      'general' => 'Time, retention and updates',
      'mail' => 'Account emails and the shared transport pages can use',
      'sso' => 'Identity provider and who may sign in with it',
  ];
@endphp
{{-- One section at a time (?tab=), picked from the Settings group in the
     sidebar, so a save or a validation error goes straight back to it. --}}
@include('partials.pagehead', [
  'crumbs' => ['Settings', $tabLabels[$tab]],
  'crumbScope' => 'installation',
  'title' => $tabLabels[$tab],
  'sub' => __($tabSubs[$tab]).($tabs[$tab] ? ' · '.$tabs[$tab] : ''),
])

@if ($tab === 'general')
<div class="panel" id="general">
  <div class="panel-hd"><h3>{{ __('General') }}</h3></div>
  <div class="panel-bd">
    <form method="POST" action="{{ route('admin.settings.update') }}">
      @csrf @method('PUT')
      <input type="hidden" name="_tab" value="general">
      {{-- Three small groups under one Save: each is a sentence or two, and a
           panel per group would be more chrome than content. --}}
      <h4 class="grouphd">{{ __('Time zone') }}</h4>
      <div class="fields">
        <div class="field wide">
          <label for="timezone">{{ __('Time zone') }}</label>
          @include('partials.timezone-select', ['selected' => $timezone])
          <span class="help"><b>{{ $timezone }}, {{ $offset }} {{ __('now.') }}</b>
            {{ __('Times on the status page, in emails, in notifications and in the admin are shown in this zone.
            Everything is stored in UTC, so you can change it any time.
            Each user can pick a zone of their own for the admin screens under Profile, Preferences; everything customers see stays in this one.') }}</span>
        </div>
      </div>

      <h4 class="grouphd">{{ __('Retention') }}</h4>
      <div class="fields">
        <div class="field">
          <label for="audit_days">{{ __('Audit log kept for') }}</label>
          <span class="inline-unit"><input id="audit_days" name="audit_days" type="number" min="7" max="3650" required
                 value="{{ old('audit_days', $general['audit_days']) }}"> {{ __('days') }}</span>
          <span class="help">{{ __('Older lines are removed nightly. 7 to 3650 days.') }}</span>
          @error('audit_days')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
        <div class="field">
          <label for="keep_backups">{{ __('Backups kept') }}</label>
          <input id="keep_backups" name="keep_backups" type="number" min="0" max="50" required
                 value="{{ old('keep_backups', $general['keep_backups']) }}">
          <span class="help">{{ __('The newest N copies an update makes of the version it replaces; the oldest go when a new one is made. 0 keeps all.') }}</span>
          @error('keep_backups')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
      </div>

      <h4 class="grouphd">{{ __('Updates') }}</h4>
      <div class="switchrow">
        <span class="t"><strong>{{ __('Check for updates automatically') }}</strong>
          <span class="s">{{ __('Once an hour, from') }} {{ $manifestHost ?? __('the release server') }}{{ __('. Off means the Updates screen only checks when you press Check again.') }} {{ __('While on, Pharos also sends one signal a day with its version and, in broad bands, how it was installed, its age and its size, so we can count installs per version and per country. Nothing in it tells one install from another.') }}</span></span>
        <label class="check"><input type="checkbox" name="update_check" value="1" @checked(old('update_check', $general['update_check']))> {{ __('On') }}</label>
      </div>

      <h4 class="grouphd">{{ __('Sign in') }}</h4>
      <div class="switchrow">
        <span class="t"><strong>{{ __('Require two factor for administrators') }}</strong>
          <span class="s">{{ __('An administrator without two factor can only open their profile until it is set up. That includes you.') }}</span></span>
        <label class="check"><input type="checkbox" name="admin_two_factor" value="1" @checked(old('admin_two_factor', $general['admin_two_factor']))> {{ __('On') }}</label>
      </div>

      <h4 class="grouphd">{{ __('Network') }}</h4>
      <div class="switchrow">
        <span class="t"><strong>{{ __('Let page editors check private network addresses') }}</strong>
          <span class="s">{{ __('Off: checks and notification destinations that page editors save must be on the public internet, so a check cannot be used to scan your own network. Installation administrators can always use private addresses. Turning this off also stops private checks and destinations an editor saved earlier; save them again as an installation administrator to keep them.') }}</span></span>
        <label class="check"><input type="checkbox" name="private_targets" value="1" @checked(old('private_targets', $general['private_targets']))> {{ __('On') }}</label>
      </div>

      <h4 class="grouphd">{{ __('Security contact') }}</h4>
      <div class="fields">
        <div class="field wide">
          <label for="security_contact">{{ __('Where to report a vulnerability') }}</label>
          <input id="security_contact" name="security_contact" type="text" maxlength="255" autocomplete="off" placeholder="security@example.com"
                 value="{{ old('security_contact', $general['security_contact']) }}">
          <span class="help">{{ __('An email address or a link that starts with https://. With one filled in, :url tells security researchers where to write; empty, there is no such file.', ['url' => url('/.well-known/security.txt')]) }}</span>
          @error('security_contact')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
      </div>

      <h4 class="grouphd">{{ __('Fallback copy') }}</h4>
      <div class="switchrow">
        <span class="t"><strong>{{ __('Keep a copy of the public page elsewhere') }}</strong>
          <span class="s">{{ __('This page goes down with this server. When something changed, each published status page is saved every minute as one static HTML file at a backup destination: index.html for the default page, status/slug/index.html for the others. Serve that place as a website, such as a bucket website or a folder another web server shares, and visitors can still read the last state. The copy has no scripts and no cookies, and says that it is a copy.') }}</span></span>
        <label class="check"><input type="checkbox" name="fallback_copy" value="1" @checked(old('fallback_copy', $fallbackOn))> {{ __('On') }}</label>
      </div>
      <div class="fields">
        <div class="field wide">
          <label for="fallback_destination">{{ __('Where') }}</label>
          @if ($destinations->isEmpty())
            <span class="help">{{ __('Add an S3 or SFTP destination under') }} <a href="{{ route('admin.system-monitoring') }}">{{ __('Scheduler and backups') }}</a> {{ __('first.') }}</span>
          @else
            <select id="fallback_destination" name="fallback_destination">
              <option value="">{{ __('Choose a destination') }}</option>
              @foreach ($destinations as $destination)
                <option value="{{ $destination->id }}" @selected((string) old('fallback_destination', $fallback['destination']?->id) === (string) $destination->id)>{{ $destination->name }} ({{ strtoupper($destination->driver) }})</option>
              @endforeach
            </select>
            <span class="help"><b>{{ __('Backups stop going to the destination chosen here, as people may be able to read it.') }}</b> {{ __('Choose none to let backups go there again.') }}</span>
            @if ($destinations->count() === 1)
              <span class="help" style="color:var(--red-ink)">{{ __('This is your only backup destination: with the copy there, no backups go anywhere else.') }}</span>
            @endif
          @endif
          @if ($fallback['destination'] && $fallback['last_at'])
            <span class="help">{{ __(':where · last copy :time · :size', [
              'where' => $fallback['destination']->name,
              'time' => $fallback['last_at']->isToday() ? $fallback['last_at']->format('H:i:s') : $fallback['last_at']->translatedFormat('j M H:i:s'),
              'size' => \App\Support\Bytes::human((int) $fallback['bytes']),
            ]) }} · <a href="#fallback_destination">{{ __('Change') }}</a></span>
          @endif
          @if ($fallbackOn && $fallback['error'])<span class="help" style="color:var(--red-ink)">{{ __($fallback['error']) }}</span>@endif
          @error('fallback_destination')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
      </div>

      <div class="actions">
        <button class="btn" type="submit">{{ __('Save settings') }}</button>
        <button class="btn ghost" type="reset">{{ __('Undo my changes') }}</button>
      </div>
    </form>
  </div>
</div>
@endif

@if ($tab === 'mail')
<div class="panel" id="mail">
  <div class="panel-hd">
    <h3>{{ __('Central mail') }}</h3>
    <span class="hint">{{ __('For the whole installation') }}</span>
  </div>
  <div class="panel-bd">
    <p class="sub" style="margin-bottom:20px">{{ __('This is the shared mail server for account recovery and all status pages using central transport.
      Pages with custom SMTP keep their own server. To change one page’s sender or SMTP, select that page and open') }} <strong>{{ __('Email, Delivery') }}</strong>{{ __('.
      Changing these central settings affects every page that inherits them.') }}</p>
    <form method="POST" action="{{ route('admin.settings.mail') }}" style="display:flex;flex-direction:column;gap:16px">
      @csrf @method('PUT')
      <input type="hidden" name="_tab" value="mail">
      <div class="fields">
        <div class="field">
          <label for="mailer">{{ __('Mailer') }}</label>
          <select id="mailer" name="mailer">
            @foreach (['smtp' => 'SMTP', 'sendmail' => 'Sendmail (local)', 'log' => 'Write to the log (testing)'] as $value => $label)
              <option value="{{ $value }}" @selected(old('mailer', $mailForm['mailer'] ?: $mail['mailer']) === $value)>{{ __($label) }}</option>
            @endforeach
          </select>
          <span class="help">{{ __('"Write to the log" puts every mail in') }} <span class="mono">{{ __('storage/logs') }}</span> {{ __('instead of sending it. Handy while you set things up.') }}</span>
        </div>
        <div class="field">
          <label for="encryption">{{ __('Encryption') }}</label>
          <select id="encryption" name="encryption">
            @foreach (['none' => 'None', 'tls' => 'TLS (STARTTLS, port 587)', 'ssl' => 'SSL (port 465)'] as $value => $label)
              <option value="{{ $value }}" @selected(old('encryption', $mailForm['encryption']) === $value)>{{ __($label) }}</option>
            @endforeach
          </select>
          <span class="help">{{ __('587 + TLS works for most providers; a few want 465 + SSL.') }}</span>
        </div>
      </div>
      <div class="fields">
        <div class="field">
          <label for="host">{{ __('SMTP host') }}</label>
          <input id="host" name="host" type="text" value="{{ old('host', $mailForm['host']) }}" placeholder="{{ __('smtp.example.net') }}" autocomplete="off">
          @error('host')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
        <div class="field">
          <label for="port">{{ __('Port') }}</label>
          <input id="port" name="port" type="number" min="1" max="65535" value="{{ old('port', $mailForm['port']) }}" placeholder="587">
          @error('port')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
      </div>
      <div class="fields">
        <div class="field">
          <label for="username">{{ __('Username') }}</label>
          <input id="username" name="username" type="text" value="{{ old('username', $mailForm['username']) }}" autocomplete="off">
        </div>
        <div class="field">
          <label for="password">{{ __('Password') }}</label>
          <input id="password" name="password" type="password" autocomplete="new-password"
                 placeholder="{{ $mailHasPassword ? __('Stored, leave empty to keep') : '' }}">
          <span class="help">{{ __('Stored encrypted and never shown again. Empty means unchanged.') }}</span>
        </div>
      </div>
      <div class="fields">
        <div class="field">
          <label for="from_address">{{ __('From address') }}</label>
          <input id="from_address" name="from_address" type="email" value="{{ old('from_address', $mailForm['from_address']) }}" placeholder="status@example.net">
          @error('from_address')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
        <div class="field">
          <label for="from_name">{{ __('From name') }}</label>
          <input id="from_name" name="from_name" type="text" value="{{ old('from_name', $mailForm['from_name']) }}" placeholder="{{ $brandName }}">
          <span class="help">{{ __('Empty signs mail with the brand name,') }} {{ $brandName }}.</span>
        </div>
      </div>
      <div class="actions">
        <button class="btn" type="submit">{{ __('Save mail settings') }}</button>
        <button class="btn ghost" type="reset">{{ __('Undo my changes') }}</button>
      </div>
    </form>

    {{-- What a mail would go out with right now: the database wins, .env fills the gaps. --}}
    <div class="field" style="margin-top:16px">
      <label>{{ __('Effective') }}</label>
      @php $where = $mail['host'] !== '' ? ' via '.$mail['host'].($mail['port'] !== '' ? ':'.$mail['port'] : '') : ''; @endphp
      <span class="mono" style="font-size:13px">{{ $mail['mailer'].$where }} {{ __('as') }} {{ $mail['from_name'] }} {{ __('<') }}{{ $mail['from'] }}{{ __('>') }}</span>
    </div>

    <form method="POST" action="{{ route('admin.settings.mail-test') }}" style="margin-top:12px">
      @csrf
      <div class="actions">
        <button class="btn" type="submit">{{ __('Send test email') }}</button>
        <span class="help" style="align-self:center">{{ __('Goes to') }} {{ auth()->user()->email }}{{ __(', with the settings as saved above.') }}</span>
      </div>
      @error('mail')<span class="help" style="color:var(--red-ink);display:block;margin-top:8px">{{ __($message) }}</span>@enderror
    </form>

    <x-note id="settings.mail-env" style="margin-top:16px">
      <b>{{ __('What is saved here wins;') }}</b> {{ __('anything left empty falls back to the') }}
      <span class="mono">{{ __('MAIL_*') }}</span> {{ __('lines in') }} <span class="mono">{{ __('.env') }}</span>{{ __('. Save, then press the
      button above to prove it works.') }}
    </x-note>

    {{-- Not an x-note: a state line must not be dismissable. --}}
    <div class="field" style="margin-top:12px">
      <label>{{ __('Subscriptions') }}</label>
      <span class="help">
        @if ($subscriptionsOn)
          <b>{{ __('Subscriptions are on.') }}</b> {{ __('Visitors can subscribe on the status page and get a mail per incident update.') }}
        @else
          <b>{{ __('Subscriptions are off.') }}</b> {{ __('No button on the status page and no new mail; existing addresses are kept.') }}
        @endif
        {{ __('The switch is on the') }} <a href="{{ \App\Services\PageUrls::route('admin.subscribers') }}">{{ __('Subscribers') }}</a> {{ __('screen.') }}
      </span>
    </div>
  </div>
</div>
@endif

@if ($tab === 'sso')
<div class="panel" id="sso">
  <div class="panel-hd">
    <h3>{{ __('Single sign on') }}</h3>
    <span class="hint">{{ $sso->enabled() ? __('On · ').$sso->providerName() : __('Off') }} {{ __('· OpenID Connect') }}</span>
  </div>
  <div class="panel-bd">
    @include('admin.partials.sso-form')

    <x-note id="sso.what-still-applies" style="margin-top:16px">
      <b>{{ __('What still applies.') }}</b> {{ __('Anyone who switched two factor on keeps it, whatever door they
      came through. If your provider already enforces MFA and you would rather not be asked twice,
      switch your own two factor off on your profile. That stays your decision, not the login
      screen\'s.') }}
    </x-note>
  </div>
</div>
@endif

<script @nonce>
// Old links say /admin/settings#mail and #sso. The hash never reaches the server,
// so when it names a tab that is not the one shown, ask for that tab instead.
(function () {
  var wanted = location.hash.replace('#', '');
  var here = @json($tab);
  if ((wanted === 'mail' || wanted === 'sso' || wanted === 'general') && wanted !== here) {
    location.replace(@json(route('admin.settings'), JSON_UNESCAPED_SLASHES) + '?tab=' + wanted + '#' + wanted);
  }
})();
</script>
@endsection
