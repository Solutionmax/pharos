{{-- Turns the plain fields of the request options into rows and chips, and runs "Try it now". --}}
@php $js = fn ($value) => \Illuminate\Support\Js::from($value); @endphp
<script @nonce>
(function () {
  var box = document.querySelector('[data-request-options]');
  if (!box) { return; }
  var form = box.closest('form');
  var rows = box.querySelector('[data-headers]');
  var addHeader = box.querySelector('[data-add-header]');
  var field = document.getElementById('accepted_codes');
  var chips = box.querySelector('[data-code-chips]');
  var keyword = document.getElementById('expected_keyword');

  function method() { return form.elements.request_method.value; }
  function codes() {
    return field.value.toLowerCase().split(/[\s,]+/).filter(function (code, i, all) { return code && all.indexOf(code) === i; });
  }
  function isRange(code) { return /^[1-5]xx$/.test(code); }

  function paintSummary() {
    var named = Array.prototype.filter.call(rows.querySelectorAll('.ck-name'), function (name) { return name.value.trim() !== ''; }).length;
    box.querySelector('[data-request-summary]').textContent = [
      method(),
      named === 0 ? {{ $js(__('no extra headers')) }} : (named === 1 ? {{ $js(trans_choice(':count header|:count headers', 1)) }} : {{ $js(trans_choice(':count header|:count headers', 2, ['count' => ':count'])) }}.replace(':count', named)),
      {{ $js(__('up on :codes')) }}.replace(':codes', codes().map(function (code) { return isRange(code) ? {{ $js(__('any :range')) }}.replace(':range', code) : code; }).join(', ')),
    ].join(' · ');
  }

  // ---- method: HEAD gets no page back, so there is no text to look for ----
  function paintMethod() {
    var head = method() === 'HEAD';
    keyword.disabled = head;
    keyword.closest('.field').classList.toggle('ck-off', head);
    paintSummary();
  }
  box.querySelectorAll('[name=request_method]').forEach(function (radio) { radio.addEventListener('change', paintMethod); });

  // ---- headers ------------------------------------------------------------
  function paintRow(row, replace) {
    var stored = row.querySelector('[data-stored]');
    var value = row.querySelector('[name="header_values[]"]');
    var keeps = !replace && !row.dataset.replaced && value.value === '' && !!row.dataset.saved && row.dataset.saved === row.querySelector('.ck-name').value.trim().toLowerCase();
    if (replace) { row.dataset.replaced = 'yes'; }
    stored.hidden = !keeps;
    value.hidden = keeps;
    row.querySelector('[data-remove-header]').hidden = false;
  }
  function paintRows() {
    rows.querySelectorAll('[data-header]').forEach(function (row) { paintRow(row); });
    addHeader.hidden = rows.querySelectorAll('[data-header]').length >= {{ \App\Services\CheckRequest::MAX_HEADERS }};
    paintSummary();
  }
  addHeader.addEventListener('click', function () {
    rows.append(box.querySelector('[data-header-template]').content.cloneNode(true));
    paintRows();
    rows.lastElementChild.querySelector('.ck-name').focus();
  });
  rows.addEventListener('input', function (event) { if (event.target.matches('.ck-name')) { paintRow(event.target.closest('[data-header]')); } paintSummary(); });
  rows.addEventListener('click', function (event) {
    var row = event.target.closest('[data-header]');
    if (event.target.closest('[data-replace-value]')) {
      paintRow(row, true);
      row.querySelector('[name="header_values[]"]').focus();
    }
    if (event.target.closest('[data-remove-header]')) {
      row.remove();
      paintRows();
      forget();
      addHeader.focus();
    }
  });

  // ---- status codes ---------------------------------------------------------
  function setCodes(list) { field.value = (list.length ? list : ['2xx']).join(', '); paintCodes(); forget(); }
  function paintCodes() {
    var list = codes();
    var adder = document.createElement('input');
    adder.type = 'text';
    adder.maxLength = 3;
    adder.className = 'ck-code';
    adder.placeholder = {{ $js(__('+ code')) }};
    adder.setAttribute('aria-label', {{ $js(__('Another status code')) }});
    function add(refocus) {
      var typed = adder.value.trim().toLowerCase();
      // Emptied first: painting the chips again takes this field away, which blurs it once more.
      adder.value = '';
      if (!/^[1-5](\d\d|xx)$/.test(typed) || list.indexOf(typed) > -1) { return; }
      setCodes(list.concat(typed));
      if (refocus) { chips.querySelector('.ck-code').focus(); }
    }
    adder.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); add(true); } });
    adder.addEventListener('blur', function () { add(false); });

    chips.replaceChildren.apply(chips, list.map(function (code) {
      var chip = document.createElement('span');
      var name = document.createElement('span');
      var drop = document.createElement('button');
      chip.className = 'chip';
      chip.dataset.on = 'true';
      name.className = 'pick';
      name.textContent = isRange(code) ? {{ $js(__('Any :range')) }}.replace(':range', code) : code;
      drop.type = 'button';
      drop.className = 'drop';
      drop.textContent = '×';
      drop.setAttribute('aria-label', {{ $js(__('Remove :name')) }}.replace(':name', code));
      drop.addEventListener('click', function () {
        setCodes(list.filter(function (other) { return other !== code; }));
        chips.querySelector('.ck-code').focus();
      });
      chip.append(name, drop);
      return chip;
    }).concat(adder));

    var redirects = list.filter(function (code) { return code[0] === '3'; });
    box.querySelector('[data-codes-say]').textContent = redirects.length
      ? {{ $js(__('With :codes here, Pharos stops at that redirect instead of following it.')) }}.replace(':codes', redirects.join(', '))
      : {{ $js(__('Any other answer is a failure. Add 401 for a page behind a login, or 301 to check a redirect itself.')) }};
    paintSummary();
  }
  field.hidden = true;
  chips.hidden = false;

  paintRows();
  paintCodes();
  paintMethod();

  // ---- try it now -----------------------------------------------------------
  var tryRow = document.querySelector('[data-try]');
  var button = tryRow.querySelector('button');
  var result = tryRow.querySelector('[data-try-result]');
  var idle = result.firstElementChild.cloneNode(true);
  function part(tag, text, name) { return Object.assign(document.createElement(tag), { textContent: text, className: name || '' }); }
  function say(text) { result.replaceChildren(part('span', text)); }
  tryRow.hidden = false;
  // An answer is about what was filled in then: any change to the form takes it away.
  function forget() { if (!result.firstElementChild.isEqualNode(idle)) { result.replaceChildren(idle.cloneNode(true)); } }
  form.addEventListener('input', forget);

  button.addEventListener('click', function () {
    var data = new FormData(form);
    data.delete('_method');
    @if ($component->exists) data.set('component', {{ $js((string) $component->id) }}); @endif
    button.disabled = true;
    say({{ $js(__('Checking…')) }});
    fetch(tryRow.dataset.try, { method: 'POST', headers: { 'Accept': 'application/json' }, body: data })
      .then(function (response) {
        return response.json().then(function (body) {
          if (response.ok) {
            result.replaceChildren.apply(result, [part('span', body.label, 'ix-state ' + { up: 'ok', down: 'b', unknown: 'w' }[body.state])]
              .concat(body.facts.map(function (fact) { return part('b', fact); }), body.note ? [part('span', body.note)] : []));
          } else if (response.status === 422) {
            say(Object.values(body.errors)[0][0]);
          } else {
            say({
              401: {{ $js(__('Your session has expired. Reload the page and sign in again.')) }},
              419: {{ $js(__('Your session has expired. Reload the page and sign in again.')) }},
              429: {{ $js(__('Too many attempts. Wait a moment and try again.')) }},
            }[response.status] || {{ $js(__('The check could not run. Reload the page and try again.')) }});
          }
        });
      })
      .catch(function () { say({{ $js(__('Could not reach the server. Check your connection and try again.')) }}); })
      .finally(function () { button.disabled = false; });
  });
})();
</script>
