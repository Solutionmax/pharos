{{--
  The lock of a page, inside the Page panel of the page form. Switching it on
  takes the Supported plan (multi_pages); a page that is private already keeps
  its controls when the plan ends, it just cannot come back once switched off.
  The key block needs a saved page; its button belongs to the small form after
  the main one (forms cannot nest).
--}}
@php
  $isPrivate = (bool) $statusPage->is_private;
  $available = \App\Services\PrivatePages::available();
  $hasPassword = filled($statusPage->private_password);
  $pageKey = $statusPage->exists ? \App\Services\PrivatePages::key($statusPage) : null;
@endphp
@if ($available || $isPrivate)
  <label class="switchrow">
    <span class="t"><strong>{{ __('Private page') }}</strong><span class="s">{{ __('Visitors enter a password before they see anything. Search engines are told to stay away.') }}</span></span>
    <span class="check"><input id="page-private" name="is_private" type="checkbox" value="1" @checked(old('is_private', $isPrivate))> {{ __('Private') }}</span>
  </label>
  @error('is_private')<div class="field"><span class="help" style="color:var(--red-ink)">{{ __($message) }}</span></div>@enderror
  @if (! $available)
    <div class="field"><span class="help" style="color:var(--amber-ink)">{{ __('Your plan no longer includes private pages. This page stays private; once you switch it off it cannot be switched on again.') }}</span></div>
  @endif

  <div class="pv-fields" data-private-fields>
    <div class="fields">
      <div class="field">
        <label for="page-password">{{ __('Page password') }}</label>
        <input id="page-password" name="private_password" type="password" minlength="8" maxlength="64" autocomplete="new-password"
               @if ($hasPassword) placeholder="{{ __('Unchanged') }}" @endif>
        <span class="help">{{ $hasPassword ? __('Leave empty to keep the current one. A new password signs every visitor out.') : __('At least 8 characters. Give it to the people who may see the page.') }}</span>
        @error('private_password')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
      </div>
      <div class="field">
        <label for="page-remember">{{ __('Remember a visitor for') }}</label>
        <select id="page-remember" name="private_remember">
          @foreach (['30d' => __('30 days'), '1d' => __('1 day'), 'session' => __('Until the browser closes')] as $value => $label)
            <option value="{{ $value }}" @selected(old('private_remember', $statusPage->private_remember ?? '30d') === $value)>{{ $label }}</option>
          @endforeach
        </select>
        <span class="help">{{ __('After that the password is asked again.') }}</span>
      </div>
    </div>
    <div class="field"><span class="help">{{ __('Also behind the password: incident pages, the RSS feed, badges, the widget and monthly reports. Subscribers keep getting their mail.') }}</span></div>

    @if ($isPrivate && $pageKey)
      <div class="field pv-key">
        <label>{{ __('Key for the feed, badges and widget') }}</label>
        <span class="help">{{ __('A feed reader or another website cannot type a password, so their addresses carry this key. It opens the feed, the badges and the widget, nothing else. The addresses with the key are under Reports, Share your status.') }}</span>
        <details>
          <summary>{{ __('Show the key') }}</summary>
          <code class="mono pv-key-value">{{ $pageKey }}</code>
        </details>
        <div><button class="btn ghost op-sm" type="submit" form="private-key-form">{{ __('Renew key') }}</button></div>
      </div>
    @endif
  </div>
@else
  <div class="switchrow pv-locked">
    <span class="t"><strong>{{ __('Private page') }}</strong><span class="s">{{ __('Visitors enter a password before they see anything. Part of the Supported plan.') }}</span></span>
    <a class="pro" href="{{ route('admin.branding') }}#plan">{{ \App\Support\LicencePlan::PLANS['supported']['name'] }}</a>
  </div>
  @error('is_private')<div class="field"><span class="help" style="color:var(--red-ink)">{{ __($message) }}</span></div>@enderror
@endif

@once
<style>
/* The password fields only while the switch is on. Without :has() they simply stay. */
form:has(#page-private:not(:checked)) [data-private-fields]{display:none}
.pv-fields{display:flex;flex-direction:column;gap:16px}
.pv-key details{font-size:12.5px;color:var(--ink-2)}
.pv-key summary{cursor:pointer;color:var(--brand);font-weight:600;width:max-content}
.pv-key-value{display:block;margin-top:8px;padding:8px 10px;border:1px solid var(--line);border-radius:8px;background:var(--bg-tint);overflow-wrap:anywhere;font-size:12.5px}
.pv-locked{border-style:dashed}
.pv-locked .pro{margin-left:auto;text-decoration:none}
</style>
@endonce
