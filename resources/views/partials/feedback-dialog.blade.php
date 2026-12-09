{{-- The Feedback button's dialog. Nothing leaves the install until Send; the context line
     shows the exact values that go along, and only with the box ticked. --}}
@php
  $feedbackContext = \App\Http\Controllers\Admin\FeedbackController::context(app(\App\Services\License::class), (string) config('pharos.version'));
  $feedbackOpen = $errors->has('feedback') || ($errors->any() && old('kind') !== null);
@endphp
<dialog class="modal" id="feedback-dialog" aria-labelledby="feedback-title" style="max-width:540px" @if ($feedbackOpen) data-open @endif>
  <form class="panel" method="POST" action="{{ route('admin.feedback') }}">@csrf
    <div class="panel-hd"><h3 id="feedback-title">{{ __('Feedback for the Pharos team') }}</h3></div>
    <div class="panel-bd">
      <p class="modal-say">{{ __('An idea, something that does not work, or a question. It reaches the people who build Pharos, and we answer by email.') }}</p>
      @error('feedback')<p class="help" style="color:var(--red-ink);margin:0 0 12px">{{ __($message) }}</p>@enderror
      <div class="fields">
        <div class="field wide">
          <label for="feedback-kind">{{ __('What is it about?') }}</label>
          <select id="feedback-kind" name="kind">
            @foreach (\App\Http\Controllers\Admin\FeedbackController::KINDS as $value => $label)
              <option value="{{ $value }}" @selected(old('kind') === $value)>{{ __($label) }}</option>
            @endforeach
          </select>
        </div>
        <div class="field wide">
          <label for="feedback-message">{{ __('Message') }}</label>
          <textarea id="feedback-message" name="message" rows="5" minlength="10" maxlength="5000" required>{{ old('message') }}</textarea>
          @error('message')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
        <div class="field wide">
          <label for="feedback-email">{{ __('We answer at') }}</label>
          <input id="feedback-email" name="email" type="email" maxlength="190" required value="{{ old('email', auth()->user()->email) }}">
          @error('email')<span class="help" style="color:var(--red-ink)">{{ __($message) }}</span>@enderror
        </div>
      </div>
      <label class="switchrow" style="cursor:pointer;margin-top:6px;display:grid;grid-template-columns:1fr auto;gap:16px;align-items:center">
        <span class="t"><strong>{{ __('Add version, plan and address') }}</strong>
          <span class="s">Pharos {{ $feedbackContext['version'] }}, {{ $feedbackContext['plan'] }}, {{ $feedbackContext['address'] }}. {{ __('Helps us find your licence and reproduce a problem.') }}</span></span>
        <span class="check"><input type="checkbox" name="with_context" value="1" @checked(old('kind') === null || old('with_context'))></span>
      </label>
      <span class="help" style="display:block;margin:10px 0 14px">{{ __('Only what you see here is sent, and only when you press Send.') }}</span>
      <div class="modal-act">
        <button type="button" class="btn ghost" data-feedback-close>{{ __('Cancel') }}</button>
        <button type="submit" class="btn">{{ __('Send feedback') }}</button>
      </div>
    </div>
  </form>
</dialog>
<script @nonce>
(function () {
  var dialog = document.getElementById('feedback-dialog');
  if (!dialog) return;
  document.addEventListener('click', function (event) {
    if (event.target.closest('[data-feedback-open]')) { dialog.showModal(); document.getElementById('feedback-message').focus(); }
    if (event.target.closest('[data-feedback-close]')) dialog.close();
  });
  // Back from a failed send: open again with the text still in it.
  if (dialog.hasAttribute('data-open')) dialog.showModal();
})();
</script>
