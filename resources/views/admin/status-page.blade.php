@extends('layouts.admin')
@section('title', __('Layout'))
@section('content')
<style>
.split{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px;align-items:start}
@media(max-width:1180px){.split{grid-template-columns:1fr}}
.preview-col{position:sticky;top:26px}
@media(max-width:1180px){.preview-col{position:static}}
.viewport{border:1px solid var(--line);border-radius:var(--radius);overflow:hidden;background:var(--card);box-shadow:var(--shadow-sm)}
.viewport-bar{display:flex;align-items:center;gap:10px;padding:10px 14px;background:var(--bg-tint);border-bottom:1px solid var(--line);flex-wrap:wrap}
.viewport-bar .dots{display:flex;gap:5px}
.viewport-bar .dots i{width:9px;height:9px;border-radius:50%;background:var(--line);display:block}
.viewport-bar .live{display:flex;align-items:center;gap:7px;font-family:var(--mono);font-size:10px;letter-spacing:.11em;text-transform:uppercase;color:var(--ink-3)}
.viewport-bar .live .dot{width:7px;height:7px;border-radius:50%;background:currentColor;color:var(--green);position:relative;transition:opacity .2s}
.viewport-bar .live .dot::after{content:"";position:absolute;inset:0;border-radius:50%;background:currentColor;opacity:.55;animation:pulse 2.2s ease-out infinite}
@media (prefers-reduced-motion:reduce){.viewport-bar .live .dot::after{animation:none;opacity:0}}
.viewport-bar .live.busy .dot{opacity:.25}
.widths{margin-left:auto;display:flex;border:1px solid var(--line);border-radius:9px;overflow:hidden;background:var(--card)}
.widths button{padding:5px 11px;font-size:11.5px;font-weight:600;color:var(--ink-3);border-right:1px solid var(--line)}
.widths button:last-child{border-right:0}
.widths button[aria-pressed="true"]{background:var(--brand-soft);color:var(--brand)}
.stage{background:var(--bg-tint);padding:14px;display:flex;justify-content:center}
.stage iframe{width:100%;max-width:100%;height:640px;border:0;border-radius:10px;background:var(--bg);
  box-shadow:0 1px 3px #10182818;transition:max-width .25s var(--ease)}
.stage.phone iframe{max-width:390px}
.hint-row{padding:12px 16px;border-top:1px solid var(--line);font-size:12.5px;color:var(--ink-3);line-height:1.6}
.viewport-bar .states{margin-left:auto}
.viewport-bar .states+.widths{margin-left:0}
/* The headline style, inside the row of the headline it shapes */
.hero-row{display:block;padding:0}
.hero-row .hero-switch{display:flex;align-items:center;gap:12px;padding:12px 14px;cursor:pointer}
.hero-styles{margin:0 14px;padding:14px 0;border-top:1px solid var(--line);transition:opacity .2s}
.hero-row:has(.hero-switch input:not(:checked)) .hero-styles{opacity:.45}
.hero-styles-hd{display:flex;justify-content:space-between;align-items:baseline;gap:12px;margin-bottom:12px;font-size:13.5px}
.hero-styles-hd span{font-size:12.5px;color:var(--ink-3)}
.hero-styles .new{font:500 10px/1 var(--mono);letter-spacing:.1em;text-transform:uppercase;color:var(--brand);border:1px solid currentColor;border-radius:4px;padding:3px 5px;margin-left:8px;vertical-align:2px}
.opts{display:grid;grid-template-columns:1fr 1fr;gap:10px}
@media(max-width:560px){.opts{grid-template-columns:1fr}}
.opt{position:relative;display:grid;align-content:start;gap:3px;padding:12px;border:1px solid var(--line);border-radius:10px;background:var(--card);cursor:pointer;transition:border-color .15s,box-shadow .15s}
.opt:hover{border-color:var(--unknown)}
.opt input{position:absolute;opacity:0;pointer-events:none}
.opt:has(input:checked){border-color:var(--brand);box-shadow:0 0 0 1px var(--brand)}
.opt:has(input:focus-visible){outline:2px solid var(--brand);outline-offset:2px}
.opt svg{width:100%;height:64px;border-radius:6px;background:var(--bg);margin-bottom:8px}
.opt strong{font-size:13.5px;font-weight:700;display:flex;align-items:center;gap:8px}
.opt strong::before{content:"";width:13px;height:13px;border-radius:50%;border:1.5px solid var(--unknown);background:var(--card);box-sizing:border-box;flex:none}
.opt:has(input:checked) strong::before{border:4px solid var(--brand)}
.opt small{font-size:12.5px;line-height:1.4;color:var(--ink-3)}
.opt em{font-style:normal;font-size:12px;color:var(--orange-ink)}
.opt .t{fill:var(--ink);opacity:.82}.opt .m{fill:var(--unknown)}.opt .g{stroke:var(--green);fill:none;stroke-width:2;stroke-linecap:round}.opt .gd{fill:var(--green)}.opt .gr{stroke:var(--unknown);fill:none;stroke-width:1.2}.opt .bd{stroke:var(--blue);fill:none;stroke-width:2;stroke-dasharray:1 4;stroke-linecap:round}.opt .bc{stroke:var(--blue);fill:none;stroke-width:1.8}.opt .ga{fill:var(--green);opacity:.16}
@media (prefers-reduced-motion:reduce){.opt,.hero-styles{transition:none}}
</style>

@include('partials.pagehead', [
  'crumbs' => ['Appearance', 'Layout'],
  'title' => __('Layout'),
  'sub' => __('What the status page shows, and how it looks'),
])

@include('partials.page-context', [
  'contextTitle' => __('Layout for'),
  'contextHelp' => __('Layout, theme and modules apply only to this page.'),
])

<div class="split">
  <div>
    <form method="POST" action="{{ \App\Services\PageUrls::route('admin.status-page.update') }}" id="settings-form">
      @csrf @method('PUT')

      <div class="panel">
        <div class="panel-hd"><h3>{{ __('Sections') }}</h3><span class="hint">{{ __('The preview follows as you tick') }}</span></div>
        <div class="panel-bd">
          <div class="modules" style="grid-template-columns:1fr">
            @foreach ($modules as $key => $module)
              @if ($key === 'page.show_overall')
                {{-- The headline and its style in one card: the style only matters while the headline shows. --}}
                <div class="switchrow hero-row">
                  <label class="hero-switch">
                    <span class="t">
                      <strong>{{ __($module['label']) }}</strong>
                      <span class="s">{{ __($module['help']) }}</span>
                    </span>
                    <span class="check">
                      <input type="checkbox" name="modules[{{ $key }}]" value="1" @checked($enabled[$key])>
                    </span>
                  </label>
                  @include('admin.partials.hero-styles')
                </div>
              @else
              <label class="switchrow" style="cursor:pointer">
                <span class="t">
                  <strong>{{ __($module['label']) }}</strong>
                  <span class="s">{{ __($module['help']) }}</span>
                </span>
                <span class="check">
                  <input type="checkbox" name="modules[{{ $key }}]" value="1" @checked($enabled[$key])>
                </span>
              </label>
              @endif
            @endforeach
          </div>
        </div>
      </div>

      <div class="panel">
        <div class="panel-hd">
          <h3>{{ __('Services') }}</h3>
          <span class="hint"><a href="{{ \App\Services\PageUrls::route('admin.groups', ['from' => 'status-page']) }}">{{ __('Rename or add') }}</a></span>
        </div>
        <div class="panel-bd">
          @forelse ($groups as $group)
            <label class="switchrow" style="cursor:pointer">
              <span class="t">
                <strong>{{ $group->name }}</strong>
                <span class="s">{{ $group->components_count }} {{ \App\Services\Localization::plural('component', $group->components_count) }}</span>
              </span>
              <span class="check">
                <input type="checkbox" name="groups[{{ $group->id }}]" value="1"
                       data-group="{{ $group->id }}" @checked($group->visible)>
              </span>
            </label>
          @empty
            <x-note id="status-page.no-services">
              {{ __('No services yet.') }} <a href="{{ \App\Services\PageUrls::route('admin.groups', ['from' => 'status-page']) }}">{{ __('Add one') }}</a> {{ __('and it appears here
              as its own switch.') }}
            </x-note>
          @endforelse
        </div>
      </div>

      <div class="panel">
        <div class="panel-hd"><h3>{{ __('Appearance and history') }}</h3></div>
        <div class="panel-bd">
          <div class="fields">
            <div class="field">
              <label for="page-locale">{{ __('Public page language') }}</label>
              <select id="page-locale" name="locale">
                @foreach (\App\Services\Localization::LANGUAGES as $code => $label)
                  <option value="{{ $code }}" @selected(old('locale', $locale) === $code)>{{ __($label) }}</option>
                @endforeach
              </select>
              <span class="help">{{ __('Used by this status page, subscriber emails and automatic incidents.') }}</span>
              @error('locale')<span class="err">{{ __($message) }}</span>@enderror
            </div>
            <div class="field">
              <label for="theme">{{ __('Default theme') }}</label>
              <select id="theme" name="theme">
                <option value="system" @selected($theme === 'system')>{{ __('Follow the visitor\'s device') }}</option>
                <option value="light" @selected($theme === 'light')>{{ __('Always light') }}</option>
                <option value="dark" @selected($theme === 'dark')>{{ __('Always dark') }}</option>
              </select>
              <span class="help">{{ __('A visitor can still switch; their choice is remembered in their browser.') }}</span>
            </div>
            <div class="field">
              <label for="incident_days">{{ __('Days of incident history') }}</label>
              <input id="incident_days" name="incident_days" type="number" min="1" max="30" value="{{ $incidentDays }}">
              <span class="help">{{ __('Days per page. Visitors reach earlier days through the Older incidents link at the bottom of the page.') }}</span>
            </div>
          </div>
          <div class="actions">
            <button class="btn" type="submit">{{ __('Save status page') }}</button>
            <button class="btn ghost" type="reset" id="reset-settings">{{ __('Undo my changes') }}</button>
          </div>
        </div>
      </div>
    </form>
  </div>

  <div class="preview-col">
    <div class="viewport">
      <div class="viewport-bar">
        <span class="dots" aria-hidden="true"><i></i><i></i><i></i></span>
        <span class="live" id="live"><span class="dot"></span> {{ __('Live preview') }}</span>
        {{-- Shows the headline as it looks in trouble, with an example that is never saved. --}}
        <span class="widths states" role="group" aria-label="{{ __('Preview as') }}">
          <button type="button" data-state="" aria-pressed="true">{{ __('Operational') }}</button>
          <button type="button" data-state="incident" aria-pressed="false">{{ __('Incident') }}</button>
          <button type="button" data-state="maintenance" aria-pressed="false">{{ __('Maintenance') }}</button>
        </span>
        <span class="widths" role="group" aria-label="{{ __('Preview width') }}">
          <button type="button" data-width="full" aria-pressed="true">{{ __('Desktop') }}</button>
          <button type="button" data-width="phone" aria-pressed="false">{{ __('Phone') }}</button>
        </span>
      </div>
      <div class="stage" id="stage">
        <iframe id="preview" title="{{ __('Preview of the status page') }}" loading="lazy"></iframe>
      </div>
      <p class="hint-row">
        {{ __('This is the real page, rendered from the values above.') }}
        {{ __('Times are in :zone, the zone customers see.', ['zone' => \App\Services\Clock::installationTimezone()]) }}
        {!! __('Nothing is saved until you press :button.', ['button' => '<b>'.e(__('Save status page')).'</b>']) !!}
      </p>
    </div>
  </div>
</div>

<script @nonce>
(function () {
  var form = document.getElementById('settings-form');
  var frame = document.getElementById('preview');
  var live = document.getElementById('live');
  var stage = document.getElementById('stage');
  var base = {{ \Illuminate\Support\Js::from(\App\Support\BrowserUrl::route('admin.status-page.preview', [])) }};
  var timer = null;
  var sample = '';

  function url() {
    var params = new URLSearchParams();
    form.querySelectorAll('input[type=checkbox][name^="modules["]').forEach(function (box) {
      var key = box.name.slice('modules['.length, -1);
      params.set('m[' + key + ']', box.checked ? '1' : '0');
    });
    form.querySelectorAll('input[type=checkbox][data-group]').forEach(function (box) {
      params.set('g[' + box.dataset.group + ']', box.checked ? '1' : '0');
    });
    params.set('theme', form.querySelector('#theme').value);
    params.set('days', form.querySelector('#incident_days').value || '5');
    var hero = form.querySelector('input[name="hero"]:checked');
    if (hero) params.set('hero', hero.value);
    if (sample) params.set('state', sample);
    return base + '?' + params.toString();
  }

  function refresh() {
    live.classList.add('busy');
    frame.src = url();
  }

  frame.addEventListener('load', function () { live.classList.remove('busy'); });

  // Debounced: typing a number should not fire a render per keystroke.
  function scheduleRefresh() {
    clearTimeout(timer);
    timer = setTimeout(refresh, 250);
  }
  form.addEventListener('input', scheduleRefresh);
  form.addEventListener('change', scheduleRefresh);

  // A reset restores the inputs but fires no input event, so the preview would
  // keep showing the abandoned state.
  form.addEventListener('reset', function () {
    setTimeout(refresh, 0);
  });

  document.querySelectorAll('.states button').forEach(function (button) {
    button.addEventListener('click', function () {
      document.querySelectorAll('.states button').forEach(function (other) {
        other.setAttribute('aria-pressed', String(other === button));
      });
      sample = button.dataset.state;
      refresh();
    });
  });

  document.querySelectorAll('.widths:not(.states) button').forEach(function (button) {
    button.addEventListener('click', function () {
      document.querySelectorAll('.widths:not(.states) button').forEach(function (other) {
        other.setAttribute('aria-pressed', String(other === button));
      });
      stage.classList.toggle('phone', button.dataset.width === 'phone');
    });
  });

  refresh();
})();
</script>
@endsection
