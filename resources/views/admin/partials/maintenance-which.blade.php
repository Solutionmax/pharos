{{-- Saving a window that repeats: only this one, or the later ones too. Part of the form, so the answer goes along
     with it; without JavaScript it stands open under the form. --}}
<dialog class="modal" id="which-windows" aria-labelledby="which-title">
  <div class="panel">
    <div class="panel-hd"><h3 id="which-title">{{ __('Which windows do you want to change?') }}</h3></div>
    <div class="panel-bd">
      <label class="mr-opt"><input type="radio" name="scope" value="one" @checked(old('scope', 'one') === 'one')><b>{{ __('Only :date', ['date' => $maintenance->starts_at->translatedFormat('D j M')]) }}</b><span>{{ __('The windows after it stay as they were.') }}</span></label>
      <label class="mr-opt"><input type="radio" name="scope" value="later" @checked(old('scope') === 'later')><b>{{ __('This one and all later windows') }}</b><span>{{ __(':dates and everything after that follow the change.', ['dates' => collect($later)->map(fn ($slot) => $slot['start']->translatedFormat('j M'))->join(', ')]) }}</span></label>
      <div class="modal-act"><button type="submit" class="btn">{{ __('Save') }}</button><button type="button" class="btn ghost" id="which-cancel">{{ __('Cancel') }}</button></div>
    </div>
  </div>
</dialog>
<noscript><style>#which-windows{display:block;position:static;margin:0;max-width:none;width:auto}#which-cancel{display:none}</style></noscript>
<script @nonce>
(function () {
  var dialog = document.getElementById('which-windows'), form = dialog.closest('form');
  // The rhythm and the last day are always for all later windows, a skipped one only for itself: nothing to ask then.
  var rule = ['repeat', 'every', 'month_day', 'stop', 'until'];
  function values(names) {
    var data = [];
    new FormData(form).forEach(function (value, name) { if (names ? names.indexOf(name) >= 0 : rule.concat('skip[]', 'scope').indexOf(name) < 0) { data.push(name + '=' + value); } });
    return data.join('&');
  }
  var before = {rule: values(rule), rest: values()};
  form.addEventListener('submit', function (event) {
    if (dialog.open || values(rule) !== before.rule || values() === before.rest) { return; }
    event.preventDefault();
    dialog.showModal();
  });
  document.getElementById('which-cancel').addEventListener('click', function () { dialog.close(); });
})();
</script>
