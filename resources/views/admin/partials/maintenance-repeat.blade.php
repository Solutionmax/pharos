{{-- Repeat, under the start and end of the maintenance form. What belongs to the choice shows by CSS, so it works
     without JavaScript; the list of next windows needs it, and asks the server, which has the only copy of the rule. --}}
<div class="mr" id="repeat" data-url="{{ \App\Support\BrowserUrl::route('admin.maintenance.windows', $maintenance->exists ? ['maintenance' => $maintenance->id] : []) }}"
     data-skip="{{ __('Skip this one') }}" data-back="{{ __('Put it back') }}" data-none="{{ __('The last day is before the first window.') }}">
  <div><span class="lab" id="repeat-label">{{ __('Repeat') }}</span>
    <div class="pp-seg" role="radiogroup" aria-labelledby="repeat-label">
      @foreach (['no' => 'Does not repeat', 'week' => 'Every week', 'month' => 'Every month'] as $value => $label)
        <label><input type="radio" name="repeat" value="{{ $value }}" @checked($repeat === $value)><span>{{ __($label) }}</span></label>
      @endforeach
    </div>
  </div>
  <div class="mr-more">
    <div class="ix-row">
      <div class="field mr-week"><label for="every">{{ __('Which weeks') }}</label>
        <select id="every" name="every">
          @foreach (\App\Models\MaintenanceSeries::WEEKS as $weeks => $label)
            <option value="{{ $weeks }}" @selected((int) old('every', $series->every ?? 1) === $weeks)>{{ __($label) }}</option>
          @endforeach
        </select>
      </div>
      <div class="field mr-month"><label for="month_day">{{ __('On which day') }}</label>
        <select id="month_day" name="month_day">
          @foreach ($monthDays as $value => $words)
            <option value="{{ $value }}" @selected(old('month_day', $series->month_day ?? 'day') === $value)>{{ $words }}</option>
          @endforeach
        </select>
      </div>
      <div class="field"><label for="stop">{{ __('Stops') }}</label>
        <select id="stop" name="stop">
          <option value="never" @selected($stops !== 'date')>{{ __('Never') }}</option>
          <option value="date" @selected($stops === 'date')>{{ __('On a date') }}</option>
        </select>
      </div>
    </div>
    <div class="field mr-until"><label for="until">{{ __('Last day') }}</label><input id="until" name="until" type="date" value="{{ old('until', $series->until ?? $maintenance->starts_at->addMonths(3)->endOfMonth()->format('Y-m-d')) }}"></div>
    <div class="mr-next" hidden><span class="lab">{{ __('Next windows') }}</span><ol aria-live="polite"></ol></div>
    <p class="help mr-help">{{ __('The clock time stays the same when summer time starts or ends. Every window is announced with the same lead time.') }}</p>
  </div>
  @foreach ($skipped as $date)
    @if (is_string($date))<input type="hidden" name="skip[]" value="{{ $date }}">@endif
  @endforeach
</div>
<script @nonce>
(function () {
  var box = document.getElementById('repeat'), form = box.closest('form'), next = box.querySelector('.mr-next'), list = next.querySelector('ol');
  var asked = 0, names = ['starts_at', 'ends_at', 'repeat', 'every', 'month_day', 'stop', 'until'];
  function skip(date) { return box.querySelector('input[name="skip[]"][value="' + date + '"]'); }
  function row(entry) {
    var item = document.createElement('li'), text = document.createElement('span'), button = document.createElement('button');
    function paint() { item.className = skip(entry[0]) ? 'off' : ''; button.textContent = skip(entry[0]) ? box.dataset.back : box.dataset.skip; }
    text.textContent = entry[1];
    button.type = 'button';
    button.className = 'linkbtn';
    button.addEventListener('click', function () {
      var input = skip(entry[0]);
      if (input) { input.remove(); } else {
        input = document.createElement('input');
        input.type = 'hidden'; input.name = 'skip[]'; input.value = entry[0];
        box.append(input);
      }
      paint();
    });
    paint();
    item.append(text, button);
    return item;
  }
  function empty() {
    var item = document.createElement('li'), text = document.createElement('small');
    text.textContent = box.dataset.none;
    item.append(text);
    return item;
  }
  function draw() {
    var data = new FormData(form), query = new URLSearchParams(), turn = ++asked;
    if (data.get('repeat') === 'no') { return; }
    names.forEach(function (name) { if (data.get(name)) { query.set(name, data.get(name)); } });
    fetch(box.dataset.url + (box.dataset.url.indexOf('?') < 0 ? '?' : '&') + query, {credentials: 'same-origin', headers: {Accept: 'application/json'}})
      .then(function (response) { return response.ok ? response.json() : null; })
      .catch(function () { return null; })
      .then(function (plan) {
        if (turn !== asked) { return; }
        next.hidden = !plan;
        if (!plan) { return; }
        var month = document.getElementById('month_day'), chosen = month.value;
        month.replaceChildren.apply(month, plan.month_days.map(function (day) { return new Option(day[1], day[0], false, day[0] === chosen); }));
        list.replaceChildren.apply(list, plan.windows.length ? plan.windows.map(row) : [empty()]);
        box.querySelector('.mr-help').textContent = plan.help;
      });
  }
  form.addEventListener('change', function (event) { if (names.indexOf(event.target.name) >= 0) { draw(); } });
  draw();
})();
</script>
