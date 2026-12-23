/* The preferences page of a subscriber: folds the list under "Every service", counts, and shows
   the save bar once something differs from what is stored. Without it the page is a plain form. */
(function () {
  var form = document.querySelector('[data-preferences]');
  if (!form) return;
  var every = form.querySelector('[name="all_services"][value="1"]');
  var some = form.querySelector('[name="all_services"][value="0"]');
  var boxes = [].slice.call(form.querySelectorAll('[name="component_ids[]"]'));
  var pick = form.querySelector('.pref-pick');
  var bar = form.querySelector('.pref-save');
  var words = bar.querySelector('p');
  var save = bar.querySelector('[type="submit"]');
  var undo = form.querySelector('[data-undo]');
  var all = form.querySelector('[data-all]');
  var flash = document.querySelector('[data-saved]');

  function state() { return { every: every.checked, boxes: boxes.map(function (box) { return box.checked; }) }; }
  function key(s) { return s.every ? 'every' : s.boxes.join(); }
  var stored = state();
  // Refused by the server: the form holds what was sent, which is not what is stored.
  var refused = bar.classList.contains('on');

  function draw() {
    var count = boxes.filter(function (box) { return box.checked; }).length;
    var none = !every.checked && count === 0;
    var changed = refused || key(state()) !== key(stored);
    pick.classList.toggle('on', !every.checked);
    bar.classList.toggle('on', changed);
    words.textContent = every.checked ? form.dataset.every : (none ? form.dataset.none : form.dataset.some.replace(':n', count));
    words.classList.toggle('bad', none);
    save.disabled = none;
    all.textContent = count === boxes.length ? form.dataset.clear : form.dataset.select;
    if (changed && flash) { flash.remove(); flash = null; }
  }

  undo.hidden = refused;
  all.hidden = boxes.length < 2;
  form.addEventListener('change', draw);
  all.addEventListener('click', function () {
    var on = boxes.some(function (box) { return !box.checked; });
    boxes.forEach(function (box) { box.checked = on; });
    draw();
  });
  undo.addEventListener('click', function () {
    (stored.every ? every : some).checked = true;
    boxes.forEach(function (box, i) { box.checked = stored.boxes[i]; });
    draw();
    (stored.every ? every : some).focus();
  });
  draw();
})();
