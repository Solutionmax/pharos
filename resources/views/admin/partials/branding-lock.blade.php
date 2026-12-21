{{-- A Brand pack section on an installation without it: what it does and what
     unlocks it, instead of a greyed out form. Expects: $what, $saved (or null). --}}
<div class="bx-lock">
  <span class="bx-lock-ic" aria-hidden="true">@include('partials.icon', ['name' => 'key', 'size' => 18])</span>
  <div>
    <p class="bx-lock-what">{{ __($what) }}</p>
    @if ($saved)<p class="bx-lock-saved">{{ __($saved) }}</p>@endif
    <p class="bx-lock-how">{!! __('Unlocked by the :pack, also included in Supported.', ['pack' => '<b>'.e(__('Brand pack')).'</b>']) !!} <a href="#plan">{{ __('See what this installation has') }}</a></p>
  </div>
</div>
