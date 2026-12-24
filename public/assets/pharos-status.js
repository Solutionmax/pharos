// Public status page: read a day across every service, and jump from a dot on a
// course strip to its message. Listeners sit on the document, so they keep working
// after the 30 second refresh swaps the live region for a fresh copy.
(function () {
  'use strict';
  var cache = new WeakMap();

  // The selected day lives on the chart itself: a chart swapped in by the refresh starts clean.
  function selectedOf(chart) {
    return chart.dataset.day === undefined ? null : Number(chart.dataset.day);
  }

  // The notes are re-read when the refresh rewrites them (an open incident's duration grows).
  function notes(chart) {
    var source = chart.querySelector('script[data-notes]'), text = source ? source.textContent : '', seen = cache.get(chart);
    if (!seen || seen.text !== text) {
      var data = [];
      try { data = JSON.parse(text || '[]'); } catch (e) { data = []; }
      seen = {text: text, data: data};
      cache.set(chart, seen);
    }
    return seen.data;
  }

  function select(chart, i) {
    var out = chart.querySelector('.readout'), list = notes(chart);
    if (!out) return;
    out.textContent = '';
    if (i === null || !list[i]) {
      delete chart.dataset.day;
      chart.style.removeProperty('--i');
      // A finger cannot point: on a touch screen the hint says tap.
      var touch = window.matchMedia && window.matchMedia('(hover: none)').matches;
      out.textContent = (touch && chart.dataset.hintTouch) || chart.dataset.hint || '';
      return;
    }
    chart.dataset.day = i;
    chart.style.setProperty('--i', i);
    var when = document.createElement('b'), what = document.createElement('span');
    when.textContent = list[i].label;
    what.textContent = list[i].text;
    out.append(when, what);
  }

  function dayAt(chart, x) {
    var track = chart.querySelector('.track'), days = notes(chart).length;
    if (!track || !days) return null;
    var box = track.getBoundingClientRect();
    if (!box.width) return null;
    var i = Math.floor((x - box.left) / box.width * days);
    return i < 0 || i >= days ? null : i;
  }

  function flash(node) {
    node.classList.remove('flash');
    void node.offsetWidth;
    node.classList.add('flash');
  }

  function reveal(chart, i) {
    var note = i === null ? null : notes(chart)[i];
    var target = note && document.querySelector('.entry[data-day="' + note.day + '"]');
    if (!target) return;
    target.scrollIntoView({block: 'center'});
    flash(target);
  }

  document.addEventListener('pointermove', function (e) {
    var chart = e.target.closest && e.target.closest('.chart');
    if (!chart) return;
    // The response time chart under a service and a server's 24 hours have a readout of their own:
    // over them no day is pointed at.
    var i = e.target.closest('.latency-chart, .row.server') ? null : dayAt(chart, e.clientX);
    if (i !== selectedOf(chart)) select(chart, i);
  });
  document.addEventListener('pointerout', function (e) {
    var chart = e.target.closest && e.target.closest('.chart');
    if (!chart || chart.contains(e.relatedTarget) || e.pointerType !== 'mouse' || document.activeElement === chart) return;
    select(chart, null);
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest) return;
    var dot = e.target.closest('.strip .dot[data-msg]');
    if (dot) {
      var card = dot.closest('.card'), item = card && card.querySelector('li[data-msg="' + dot.dataset.msg + '"]');
      if (!item) return;
      var fold = item.closest('details.more');
      if (fold) fold.open = true;
      flash(item);
      item.scrollIntoView({block: 'nearest'});
      return;
    }
    // The Postmortem label opens the folded postmortem below before the browser jumps to it.
    var chip = e.target.closest('a.pm-chip');
    if (chip) {
      var pm = document.getElementById(chip.getAttribute('href').slice(1));
      if (pm) pm.open = true;
      return;
    }
    var chart = e.target.closest('.chart');
    if (chart && !e.target.closest('summary, a, button, .latency-chart, .row.server')) {
      // A tap sends no pointermove, so the day is picked here as well.
      var day = dayAt(chart, e.clientX);
      select(chart, day);
      reveal(chart, day);
    }
  });
  document.addEventListener('keydown', function (e) {
    var chart = e.target.classList && e.target.classList.contains('chart') ? e.target : null;
    if (!chart) return;
    var last = notes(chart).length - 1, step = {ArrowLeft: -1, ArrowRight: 1}[e.key], selected = selectedOf(chart);
    if (step) {
      e.preventDefault();
      select(chart, Math.max(0, Math.min(last, (selected === null ? last + (step > 0 ? -1 : 1) : selected) + step)));
    } else if (e.key === 'Home') { e.preventDefault(); select(chart, 0); }
    else if (e.key === 'End') { e.preventDefault(); select(chart, last); }
    else if (e.key === 'Escape') select(chart, null);
    else if (e.key === 'Enter' && selected !== null) reveal(chart, selected);
  });
  document.addEventListener('focusout', function (e) {
    if (e.target.classList && e.target.classList.contains('chart')) select(e.target, null);
  });

  // A server's CPU and RAM over 24 hours (partials/server-lines). The chart is drawn on the server and
  // is complete without this; here a pointer or the keys pick one five minute point, and a guide, a dot
  // on each line and a readout appear. Like the response time readout they live in the body, outside
  // the part of the page the refresh compares: pointing at a chart is not news.
  var lineCharts = new WeakMap(), lineTip = null, lineGuide = null, linePins = null, lineShown = null;
  var LINE_GAP = 10, LINE_HOUR = 12; // px between the guide and the readout; points per hour (Page Up/Down)

  function lineNode(cls, parent) {
    var el = document.createElement('div');
    el.className = cls;
    el.hidden = true;
    parent.appendChild(el);
    return el;
  }

  // "19:05" in the zone the page shows its times in, not the visitor's own.
  function clockIn(zone) {
    var lang = document.documentElement.lang || undefined, options = {hour: '2-digit', minute: '2-digit', hourCycle: 'h23'}, format;
    try { format = new Intl.DateTimeFormat(lang, Object.assign({timeZone: zone}, options)); }
    catch (e) { format = new Intl.DateTimeFormat(lang, options); }
    return function (date) {
      var part = {};
      format.formatToParts(date).forEach(function (p) { part[p.type] = p.value; });
      return part.hour + ':' + part.minute;
    };
  }

  // Read from the markup the first time it is touched; a chart the refresh brought in is a new one.
  function lineChartOf(svg) {
    var chart = lineCharts.get(svg);
    if (chart) return chart;
    var data = null;
    try { data = JSON.parse(svg.getAttribute('data-lines') || 'null'); } catch (e) { data = null; }
    if (!data || !data.cpu || !data.cpu.length) return null;
    chart = {svg: svg, data: data, count: data.cpu.length, active: -1, clock: clockIn(data.zone)};
    lineCharts.set(svg, chart);
    return chart;
  }

  function lineChartAt(target) {
    var svg = target && target.closest ? target.closest('svg.sl-svg') : null;
    return svg ? lineChartOf(svg) : null;
  }

  function hideLine() {
    if (!lineShown) return;
    lineShown.chart.active = -1;
    lineShown = null;
    lineTip.hidden = lineGuide.hidden = linePins.cpu.hidden = linePins.ram.hidden = true;
  }

  function showLine(chart, i, by) {
    i = Math.max(0, Math.min(chart.count - 1, i));
    if (!lineTip) {
      lineTip = lineNode('sl-tip', document.body);
      lineTip.setAttribute('role', 'status');
      lineGuide = lineNode('sl-guide', document.body);
      linePins = {cpu: lineNode('sl-pin cpu', document.body), ram: lineNode('sl-pin ram', document.body)};
    }
    if (lineShown && lineShown.chart !== chart) lineShown.chart.active = -1;
    lineShown = {chart: chart, by: by};
    chart.active = i;

    // All text is set as text, never as markup.
    var data = chart.data, text = data.text, at = data.start + i * data.step, line = document.createElement('span');
    lineTip.textContent = '';
    line.className = 'at';
    line.textContent = (at >= data.today ? text.today : text.yesterday) + ' ' + chart.clock(new Date(at * 1000));
    lineTip.appendChild(line);
    var any = false;
    ['cpu', 'ram'].forEach(function (measure) {
      if (data[measure][i] === null) return;
      any = true;
      var row = document.createElement('span'), value = document.createElement('b');
      row.className = measure;
      row.appendChild(document.createElement('i'));
      row.appendChild(document.createTextNode(text[measure] + ' '));
      value.textContent = data[measure][i] + '%';
      row.appendChild(value);
      lineTip.appendChild(row);
    });
    if (!any) {
      var none = document.createElement('span');
      none.textContent = text.none;
      lineTip.appendChild(none);
    }
    lineTip.hidden = false;

    // Page coordinates: the readout belongs to the body and scrolls with the page.
    var box = chart.svg.getBoundingClientRect(), pageX = window.pageXOffset, pageY = window.pageYOffset;
    var x = box.left + (i + 0.5) / chart.count * box.width, width = lineTip.offsetWidth;
    // Right of the guide where it fits beside the plot and its labels, else left of it.
    var left = x + LINE_GAP + width <= box.right + 40 ? x + LINE_GAP : x - LINE_GAP - width;
    lineTip.style.left = (Math.max(4, left) + pageX) + 'px';
    lineTip.style.top = (box.top + pageY - 2) + 'px';
    lineGuide.hidden = false;
    lineGuide.style.left = (x + pageX) + 'px';
    lineGuide.style.top = (box.top + pageY - 4) + 'px';
    lineGuide.style.height = (box.height + 8) + 'px';
    ['cpu', 'ram'].forEach(function (measure) {
      var pin = linePins[measure], value = data[measure][i];
      pin.hidden = value === null;
      if (value === null) return;
      pin.style.left = (x + pageX) + 'px';
      pin.style.top = (box.top + pageY + (1 - Math.max(0, Math.min(100, value)) / 100) * box.height) + 'px';
    });
  }

  function pointLine(chart, e) {
    var box = chart.svg.getBoundingClientRect();
    if (!box.width || e.clientX < box.left || e.clientX > box.right) return hideLine();
    showLine(chart, Math.floor((e.clientX - box.left) / box.width * chart.count), 'pointer');
  }

  // The newest point with a report, for a keyboard that just arrived.
  function lastReported(chart) {
    for (var i = chart.count - 1; i >= 0; i--) {
      if (chart.data.cpu[i] !== null || chart.data.ram[i] !== null) return i;
    }
    return chart.count - 1;
  }

  document.addEventListener('pointermove', function (e) {
    // The live refresh may have swapped the chart under an open readout: drop it rather than leave it hanging.
    if (lineShown && !lineShown.chart.svg.isConnected) hideLine();
    var chart = lineChartAt(e.target);
    if (chart) pointLine(chart, e);
    // A finger leaves the moment it lifts: only a mouse that moved off the plot puts the readout away.
    else if (lineShown && lineShown.by === 'pointer' && e.pointerType === 'mouse') hideLine();
  });
  document.addEventListener('pointerdown', function (e) {
    var chart = lineChartAt(e.target);
    if (chart) pointLine(chart, e); else hideLine();
  });
  document.addEventListener('pointerout', function (e) {
    if (!e.relatedTarget && e.pointerType === 'mouse') hideLine(); // the mouse left the window
  });
  // The readout is placed once; when what is under it moves, it goes.
  window.addEventListener('scroll', hideLine, true);
  window.addEventListener('resize', hideLine);

  function focusedLine(e) {
    return e.target.classList && e.target.classList.contains('sl-svg') ? lineChartOf(e.target) : null;
  }
  document.addEventListener('focusin', function (e) {
    var chart = focusedLine(e);
    // Only for the keyboard: a click focuses too, and the pointer already chose its own spot.
    if (chart && e.target.matches(':focus-visible')) showLine(chart, lastReported(chart), 'keys');
  });
  document.addEventListener('focusout', function (e) {
    if (focusedLine(e)) hideLine();
  });
  // Left and right: five minutes. Page Up and Page Down: an hour later or earlier. Home and End: the ends.
  document.addEventListener('keydown', function (e) {
    var chart = focusedLine(e);
    if (!chart) return;
    if (e.key === 'Escape') return hideLine();
    var at = lineShown && lineShown.chart === chart ? chart.active : -1, last = chart.count - 1;
    var to = {
      ArrowLeft: at < 0 ? last : at - 1, ArrowRight: at < 0 ? 0 : at + 1,
      PageUp: at < 0 ? last : at + LINE_HOUR, PageDown: at < 0 ? last : at - LINE_HOUR,
      Home: 0, End: last
    }[e.key];
    if (to === undefined) return;
    e.preventDefault();
    showLine(chart, to, 'keys');
  });

  // "Get notified": the page reaches a new visitor without a session (it may come
  // from a cache), so the form asks for its token when it opens. That request
  // starts the session the sign-up needs. A submit before the answer waits for it.
  // With a tab per channel there is a form per channel: one request fills them all,
  // as two at once would start two sessions and leave one form with a stale token.
  var pending = new WeakMap();

  function fetchToken(box) {
    var own = box.matches('form[data-token-url]'),
      form = own ? box : box.querySelector('form[data-token-url]'),
      fields = own ? box.querySelectorAll('input[name="_token"]') : box.querySelectorAll('form[data-token-url] input[name="_token"]');
    if (!form || !fields.length || !window.fetch) return Promise.resolve();
    if (pending.has(box)) return pending.get(box);
    var request = fetch(form.dataset.tokenUrl, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}})
      .then(function (response) { return response.ok ? response.json() : null; })
      .then(function (data) { if (data && data.token) fields.forEach(function (field) { field.value = data.token; }); })
      .catch(function () {})
      .then(function () { pending.delete(box); });
    pending.set(box, request);
    return request;
  }

  document.addEventListener('toggle', function (e) {
    var details = e.target;
    if (!details.matches || !details.matches('details.updates') || !details.open) return;
    fetchToken(details);
  }, true);
  // The panel closes like any other: Escape, or a click beside it.
  document.addEventListener('keydown', function (e) {
    var open = e.key === 'Escape' && document.querySelector('details.updates[open]');
    if (!open) return;
    open.open = false;
    open.querySelector('summary').focus();
  });
  document.addEventListener('click', function (e) {
    var open = document.querySelector('details.updates[open]');
    if (open && !open.contains(e.target)) open.open = false;
  });
  // "All services" and the list below it are one choice: a service unticks "All", none ticks it again.
  document.addEventListener('change', function (e) {
    var form = e.target.closest && e.target.closest('details.updates form'),
      all = form && form.querySelector('input[type="checkbox"][name="all_services"]');
    if (!all) return;
    var services = form.querySelectorAll('input[name="component_ids[]"]');
    if (e.target === all && all.checked) services.forEach(function (box) { box.checked = false; });
    else if (e.target.name === 'component_ids[]') all.checked = !form.querySelector('input[name="component_ids[]"]:checked');
  });
  document.addEventListener('submit', function (e) {
    var form = e.target.closest && e.target.closest('form[data-token-url]'), field = form && form.querySelector('input[name="_token"]');
    if (!field || field.value) return;
    e.preventDefault();
    fetchToken(form.closest('details.updates') || form).then(function () { form.submit(); });
  });
})();

// The Core headline: a line from the ring to every service, with a pulse running along it.
// Drawn in a shadow root, so the 30 second refresh, which compares the markup of the live
// region, never sees the lines and never swaps the page because of them. Colours are read
// from the dots and the page's tokens, so a theme switch only needs a redraw.
(function () {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg';
  var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var queued = false;

  function el(tag, attrs, parent) {
    var node = document.createElementNS(NS, tag);
    Object.keys(attrs).forEach(function (key) { node.setAttribute(key, attrs[key]); });
    if (parent) parent.appendChild(node);
    return node;
  }

  function token(host, name) {
    return getComputedStyle(host).getPropertyValue(name).trim();
  }

  function draw(section) {
    var host = section.querySelector('.g-lines'), ring = section.querySelector('.ring');
    if (!host || !ring || !host.attachShadow) return;
    var root = host.shadowRoot || host.attachShadow({mode: 'open'});
    root.textContent = '';
    if (getComputedStyle(host).display === 'none') return;
    var box = section.getBoundingClientRect(), r = ring.getBoundingClientRect();
    var sx = r.right - box.left + 8, sy = r.top + r.height / 2 - box.top;
    var svg = el('svg', {width: box.width, height: box.height, overflow: 'visible'}, root);
    var rail = token(host, '--unknown'), blue = token(host, '--blue');
    var fan = null;
    Array.prototype.forEach.call(section.querySelectorAll('.g-nodes .node:not(.rest)'), function (node, i) {
      var dot = node.querySelector('.dot').getBoundingClientRect();
      var ex = dot.left - box.left - 7, ey = dot.top + dot.height / 2 - box.top;
      fan = ex - 96;
      var branch = 'C' + (fan + 52) + ',' + sy + ' ' + (ex - 52) + ',' + ey + ' ' + ex + ',' + ey;
      var soon = node.classList.contains('soon'), hit = node.classList.contains('hit');
      var colour = soon ? blue : hit ? getComputedStyle(node.querySelector('.dot')).backgroundColor : rail;
      var path = el('path', {d: 'M' + fan + ',' + sy + ' ' + branch, fill: 'none', stroke: colour, 'stroke-width': hit || soon ? 2 : 1.5}, svg);
      if (soon) {
        path.setAttribute('stroke-dasharray', '1 7');
        path.setAttribute('stroke-linecap', 'round');
        return;
      }
      if (calm) return;
      var pulse = el('circle', {r: 3, fill: hit ? colour : token(host, '--green')}, svg);
      el('animateMotion', {dur: '3.6s', begin: (-i * 0.9).toFixed(1) + 's', repeatCount: 'indefinite', path: 'M' + sx + ',' + sy + ' H' + fan + ' ' + branch}, pulse);
    });
    if (fan !== null) el('path', {d: 'M' + sx + ',' + sy + ' H' + fan, fill: 'none', stroke: rail, 'stroke-width': 1.5}, svg);
  }

  function redraw() {
    if (queued) return;
    queued = true;
    requestAnimationFrame(function () {
      queued = false;
      Array.prototype.forEach.call(document.querySelectorAll('.hero-core'), draw);
    });
  }

  if (!document.querySelector('.hero-core')) return;
  redraw();
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(redraw);
  window.addEventListener('resize', redraw);
  // A swap by the refresh brings a fresh section without lines; a theme switch brings new colours.
  var live = document.getElementById('pharos-live');
  if (live && window.MutationObserver) new MutationObserver(redraw).observe(live, {childList: true});
  if (window.MutationObserver) new MutationObserver(redraw).observe(document.documentElement, {attributes: true, attributeFilter: ['data-theme']});
  if (window.matchMedia) {
    var scheme = window.matchMedia('(prefers-color-scheme: dark)');
    if (scheme.addEventListener) scheme.addEventListener('change', redraw);
  }
})();
