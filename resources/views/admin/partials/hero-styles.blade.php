{{-- The headline style of this page (HeroStyle), as four cards with a small drawing each. --}}
<div class="hero-styles" role="radiogroup" aria-labelledby="hero-style-h">
  <div class="hero-styles-hd"><b id="hero-style-h">{{ __('Headline style') }}<span class="new">{{ __('New') }}</span></b><span>{{ __('Each page has its own') }}</span></div>
  <div class="opts">
    @foreach (\App\Services\HeroStyle::STYLES as $value => $style)
      <label class="opt">
        <input type="radio" name="hero" value="{{ $value }}" @checked(old('hero', $heroStyle) === $value)>
        @switch ($value)
          @case (\App\Services\HeroStyle::LINE)
            <svg viewBox="0 0 200 64" aria-hidden="true"><rect class="t" x="14" y="12" width="92" height="11" rx="3"/><path class="g" d="M14 44H140"/><circle class="gd" cx="142" cy="44" r="4.5"/><path class="bd" d="M152 44H180"/><circle class="bc" cx="184" cy="44" r="3.5"/></svg>
            @break
          @case (\App\Services\HeroStyle::HORIZON)
            <svg viewBox="0 0 200 64" aria-hidden="true"><rect class="t" x="14" y="10" width="92" height="11" rx="3"/><path class="ga" d="M0 48C30 40 50 52 80 46S130 40 160 47 190 44 200 45V64H0Z"/><path class="g" d="M0 48C30 40 50 52 80 46S130 40 160 47 190 44 200 45"/></svg>
            @break
          @case (\App\Services\HeroStyle::CORE)
            <svg viewBox="0 0 200 64" aria-hidden="true"><circle class="gr" cx="20" cy="16" r="8"/><circle class="gd" cx="20" cy="16" r="3"/><rect class="t" x="12" y="34" width="62" height="9" rx="3"/><path class="gr" d="M30 16H112M96 16C112 16 108 34 124 34M96 16C114 16 106 52 124 52"/><circle class="gd" cx="118" cy="16" r="3"/><circle class="gd" cx="128" cy="34" r="3"/><circle class="gd" cx="128" cy="52" r="3"/><rect class="m" x="138" y="13" width="44" height="5" rx="2.5"/><rect class="m" x="138" y="31" width="34" height="5" rx="2.5"/><rect class="m" x="138" y="49" width="48" height="5" rx="2.5"/></svg>
            @break
          @default
            <svg viewBox="0 0 200 64" aria-hidden="true"><circle class="gr" cx="24" cy="24" r="9"/><circle class="gd" cx="24" cy="24" r="3.5"/><rect class="t" x="42" y="18" width="92" height="11" rx="3"/><rect class="m" x="42" y="38" width="120" height="5" rx="2.5"/></svg>
        @endswitch
        <strong>{{ __($style['label']) }}</strong>
        <small>{{ __($style['help']) }}</small>
        @if (isset($style['needs']) && ! $hasLatency)<em>{{ __($style['needs']) }}</em>@endif
      </label>
    @endforeach
  </div>
</div>
