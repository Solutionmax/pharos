/* The readout of the response time chart. The chart is drawn on the server and is complete
   without this file; here a pointer or the arrow keys pick one bar or one moment and its
   numbers appear beside it. All text is set as text, never as markup.

   The status page swaps in a fresh copy of itself every 30 seconds, and only when its markup
   changed. So listeners sit on the document, and the readout lives in the body, outside the
   chart: pointing at a chart changes nothing the page compares. */
(function () {
  'use strict';

  var GAP = 14; // between the pointer and the readout
  var charts = new WeakMap();
  var tip = null, cross = null, pin = null;
  var shown = null; // {chart, by: 'pointer' | 'keys'} while a readout is up

  function node(tag, cls, text, parent) {
    var el = document.createElement(tag);
    if (cls) el.className = cls;
    if (text != null) el.textContent = text;
    if (parent) parent.appendChild(el);
    return el;
  }

  function ms(value) {
    return Math.round(value).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',') + ' ms';
  }

  // Times in the zone the server drew the axis in, not the visitor's own: "09:15", or "Mon 30 Nov, 09:15".
  function formatter(zone, dated) {
    var options = {hour: '2-digit', minute: '2-digit', hourCycle: 'h23'};
    if (dated) { options.weekday = 'short'; options.day = 'numeric'; options.month = 'short'; }
    var lang = document.documentElement.lang || undefined, format;
    try {
      options.timeZone = zone;
      format = new Intl.DateTimeFormat(lang, options);
    } catch (e) {
      delete options.timeZone;
      format = new Intl.DateTimeFormat(lang, options);
    }
    return function (date) {
      var part = {};
      format.formatToParts(date).forEach(function (p) { part[p.type] = p.value; });
      var time = part.hour + ':' + part.minute;
      return dated ? part.weekday + ' ' + part.day + ' ' + part.month + ', ' + time : time;
    };
  }

  // Everything known about one plot, read from its markup the first time it is touched.
  function chartOf(plot) {
    var chart = charts.get(plot);
    if (chart) return chart;
    var svg = plot.querySelector('svg.rt-svg'), data = null;
    try { data = JSON.parse(plot.getAttribute('data-chart') || 'null'); } catch (e) { data = null; }
    if (!svg || !data || !data.points || !data.points.length) return null;

    chart = {plot: plot, svg: svg, data: data, points: data.points, count: data.points.length, active: -1, bars: {},
      clock: formatter(data.zone, false)};
    chart.day = data.dated ? formatter(data.zone, true) : chart.clock;
    Array.prototype.forEach.call(plot.querySelectorAll('.rt-bar'), function (bar) { chart.bars[bar.getAttribute('data-i')] = bar; });
    charts.set(plot, chart);
    return chart;
  }

  function plotOf(target) {
    var plot = target && target.closest ? target.closest('.rt-plot') : null;
    return plot ? chartOf(plot) : null;
  }

  function when(chart, i) {
    var data = chart.data, from = new Date((data.start + i * data.step) * 1000);
    if (!data.span) return chart.day(from);
    return data.text.to.replace(':from', chart.day(from)).replace(':to', chart.clock(new Date(from.getTime() + data.step * 1000)));
  }

  // 0 is a slot in which no check was due: read the nearest one that has something to say.
  function nearest(chart, i, direction) {
    for (var d = 0; d < chart.count; d++) {
      var before = i - d, after = i + d;
      if (direction >= 0 && after < chart.count && chart.points[after] !== 0) return after;
      if (direction <= 0 && before >= 0 && chart.points[before] !== 0) return before;
    }
    return -1;
  }

  function light(chart, on) {
    var bar = chart.bars[chart.active];
    if (bar) bar.classList.toggle('on', on);
  }

  function hide() {
    if (!shown) return;
    light(shown.chart, false);
    shown.chart.active = -1;
    shown = null;
    tip.hidden = cross.hidden = pin.hidden = true;
  }

  function show(chart, i, direction, by) {
    i = nearest(chart, Math.max(0, Math.min(chart.count - 1, i)), direction || 0);
    if (i < 0) return hide();
    if (!tip) {
      tip = node('div', 'rt-tip', null, document.body);
      tip.setAttribute('role', 'status');
      cross = node('div', 'rt-cross', null, document.body);
      pin = node('div', 'rt-pin', null, document.body);
    }
    if (shown) light(shown.chart, false);
    if (shown && shown.chart !== chart) shown.chart.active = -1;
    shown = {chart: chart, by: by};
    chart.active = i;
    light(chart, true);

    var point = chart.points[i], text = chart.data.text;
    tip.textContent = '';
    node('span', 'when', when(chart, i), tip);
    if (point === null) node('b', null, text.none, tip);
    else {
      node('b', null, ms(point[0]), tip);
      node('span', 'range', text.range.replace(':min', ms(point[1])).replace(':max', ms(point[2])), tip);
      if (point[3] && text.slow) {
        var state = node('span', 'state', null, tip);
        node('i', null, null, state);
        state.appendChild(document.createTextNode(text.slow));
      }
    }
    tip.hidden = false;

    // Page coordinates: the readout belongs to the body and scrolls with the page.
    var frame = chart.plot.getBoundingClientRect(), area = chart.svg.getBoundingClientRect();
    var pageX = window.pageXOffset, pageY = window.pageYOffset;
    var x = area.left + (i + 0.5) / chart.count * area.width, width = tip.offsetWidth;
    // Beside the pointer, never on top of the value it describes; inside the plot where it fits.
    var left = x > frame.left + frame.width / 2 ? x - width - GAP : x + GAP;
    tip.style.left = (Math.max(frame.left, Math.min(frame.right - width, left)) + pageX) + 'px';
    tip.style.top = (frame.top + pageY) + 'px';

    // The band gets a crosshair and a dot on the line; a bar lights up by itself.
    cross.hidden = chart.data.span;
    pin.hidden = chart.data.span || point === null;
    cross.style.left = pin.style.left = (x + pageX) + 'px';
    cross.style.top = (area.top + pageY) + 'px';
    cross.style.height = area.height + 'px';
    if (point !== null) pin.style.top = (area.top + pageY + (1 - Math.min(1, point[0] / chart.data.top)) * area.height) + 'px';
  }

  function point(chart, event) {
    var area = chart.svg.getBoundingClientRect();
    if (event.clientX < area.left || event.clientX > area.right) return hide();
    show(chart, Math.floor((event.clientX - area.left) / area.width * chart.count), 0, 'pointer');
  }

  document.addEventListener('pointermove', function (event) {
    var chart = plotOf(event.target);
    if (chart) point(chart, event);
    // A finger leaves the moment it lifts: only a mouse that moved off the plot puts the readout away.
    else if (shown && shown.by === 'pointer' && event.pointerType === 'mouse') hide();
  });
  document.addEventListener('pointerdown', function (event) {
    var chart = plotOf(event.target);
    if (chart) point(chart, event); else hide();
  });
  document.addEventListener('pointerout', function (event) {
    if (!event.relatedTarget && event.pointerType === 'mouse') hide(); // the mouse left the window
  });
  // The readout is placed once; when what is under it moves, it goes.
  window.addEventListener('scroll', hide, true);
  window.addEventListener('resize', hide);

  function focused(event) {
    return event.target.classList && event.target.classList.contains('rt-svg') ? plotOf(event.target) : null;
  }
  document.addEventListener('focusin', function (event) {
    var chart = focused(event);
    // Only for the keyboard: a click focuses too, and the pointer already chose its own spot.
    if (chart && event.target.matches(':focus-visible')) show(chart, chart.count - 1, -1, 'keys');
  });
  document.addEventListener('focusout', function (event) {
    if (focused(event)) hide();
  });
  document.addEventListener('keydown', function (event) {
    var chart = focused(event);
    if (!chart) return;
    if (event.key === 'Escape') return hide();
    var at = shown && shown.chart === chart ? chart.active : -1;
    var target = {ArrowLeft: [at < 0 ? chart.count - 1 : at - 1, -1], ArrowRight: [at < 0 ? 0 : at + 1, 1], Home: [0, 1], End: [chart.count - 1, -1]}[event.key];
    if (!target) return;
    event.preventDefault();
    if (target[0] < 0 || target[0] >= chart.count || nearest(chart, target[0], target[1]) < 0) return;
    show(chart, target[0], target[1], 'keys');
  });
})();
