/* Scheduler and backups: follow a running backup, read the nights, open the full history.
   All text comes from the server. Without this script Back up now is a plain form post. */
(function () {
  'use strict';
  var ROWS = 7;

  function one(el, name) { return el.querySelector('.bk-' + name); }

  function paint(el, s) {
    var run = one(el, 'run'), track = one(el, 'track'), steps = one(el, 'steps');
    run.hidden = false;
    run.className = 'bk-run';
    // The card may show an older run: with a passphrase set since, there is a step more.
    if (steps.children.length !== s.names.length) {
      track.className = 'bk-track n' + s.names.length;
      steps.className = 'bk-steps n' + s.names.length;
      track.textContent = steps.textContent = '';
      s.names.forEach(function (name) {
        track.appendChild(document.createElement('span')).appendChild(document.createElement('i'));
        steps.appendChild(document.createElement('li')).textContent = name;
      });
    }
    [].forEach.call(track.children, function (span, i) {
      span.className = i === s.step && s.part === null ? 'busy' : '';
      span.firstElementChild.style.setProperty('--p', i < s.step ? 1 : i === s.step ? s.part || 0 : 0);
    });
    [].forEach.call(steps.children, function (li, i) { li.classList.toggle('at', i === s.step); });
    track.setAttribute('aria-valuenow', s.percent);
    one(el, 'title').textContent = s.title;
    one(el, 'note').textContent = one(el, 'note').dataset.note;
  }

  function busy(el) {
    [].forEach.call(el.querySelectorAll('.bk-acts form:not(.bk-rm) button'), function (b) { b.disabled = true; });
    el.querySelector('form[data-backup] button').textContent = el.dataset.busy;
    one(el, 'last').firstElementChild.className = 'run';
    one(el, 'last').lastElementChild.textContent = el.dataset.busy;
  }

  // The server answers with the whole card, so the figures, the nights and the list are all new at once.
  function swap(el, html) {
    var box = document.createElement('template');
    box.innerHTML = html;
    var card = box.content.firstElementChild, open = el.querySelector('.bk-all[open]'), held = el.contains(document.activeElement);
    if (open && card.querySelector('.bk-all')) card.querySelector('.bk-all').open = true;
    el.replaceWith(card);
    ready(card);
    var button = card.querySelector('form[data-backup] button');
    if (held && button) button.focus();
  }

  // `post` is Back up now itself. A proxy may give up on it long before the backup is in;
  // the server works on, so from then on the progress says how it ended.
  function follow(el, first, post) {
    var began = Date.now() - first.seconds * 1000, over = false, waiting = Boolean(post), seen = !post, idle = 0;
    paint(el, first);
    busy(el);
    var clock = setInterval(tick, 500);
    tick();
    function tick() {
      var s = Math.max(0, Math.floor((Date.now() - began) / 1000));
      one(el, 'time').textContent = Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2);
    }
    function stop() { over = true; clearInterval(clock); }
    function say(text) {
      stop();
      one(el, 'title').textContent = text;
      one(el, 'note').textContent = '';
      setTimeout(function () { location.reload(); }, 6000);
    }
    (function poll() {
      fetch(el.dataset.progress, {credentials: 'same-origin', headers: {Accept: 'application/json'}}).then(function (r) {
        if (r.redirected || r.status === 401 || r.status === 403 || r.status === 404) { stop(); location.reload(); return null; }
        return r.json();
      }).then(function (s) {
        if (over || !s) return;
        if (s.running) { seen = true; began = Date.now() - s.seconds * 1000; paint(el, s); return; }
        if (waiting) return;
        if (seen) { stop(); swap(el, s.html); return; }
        // Back up now got no answer and nothing runs: it may still be on its way, but not for long.
        if (++idle > 8) say(el.dataset.lost);
      }).catch(function () { /* offline or restarting: the next poll tries again */ }).then(function () {
        if (!over) setTimeout(poll, 1000);
      });
    })();
    if (!post) return;
    post.then(function (r) {
      if (r.ok && !r.redirected) return r.json().then(function (s) { if (!over) { stop(); swap(el, s.html); } });
      if (r.status === 429) { say(el.dataset.wait); return; }
      if (r.redirected || (r.status >= 400 && r.status < 500)) { stop(); location.reload(); return; }
      waiting = false;
    }).catch(function () { waiting = false; });
  }

  function ready(el) {
    var rows = el.querySelectorAll('.bk-table tbody tr'), more = one(el, 'more');
    if (rows.length > ROWS) {
      [].slice.call(rows, ROWS).forEach(function (row) { row.hidden = true; });
      more.hidden = false;
    }
    if (el.dataset.running) follow(el, JSON.parse(el.dataset.running));
  }

  function read(span, strip) {
    var line = strip.parentNode.querySelector('.bk-read');
    [].forEach.call(strip.children, function (s) { s.classList.toggle('on', s === span); });
    line.textContent = span ? span.dataset.read : line.dataset.rest;
  }

  document.addEventListener('submit', function (event) {
    var form = event.target.closest('form[data-backup]');
    if (!form) return;
    event.preventDefault();
    var el = form.closest('.bk');
    follow(el, JSON.parse(el.dataset.start), fetch(form.action, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body: new FormData(form)}));
  });
  // How long backups stay: the choice opens under the facts and says what it would do.
  function choose(el, open) {
    var form = one(el, 'ask');
    if (!open) form.reset();
    explain(form);
    form.hidden = !open;
    one(el, 'keep').setAttribute('aria-expanded', String(open));
  }
  function explain(form) {
    var on = form.querySelector('[name=keep_days]:checked');
    form.querySelector('.bk-ask-text').textContent = on.dataset.text;
    form.querySelector('.bk-ask-now').textContent = on.dataset.now;
    form.querySelector('.check').hidden = on.value === '0';
  }
  document.addEventListener('change', function (event) {
    if (event.target.name === 'keep_days' && event.target.closest('.bk-ask')) explain(event.target.form);
  });
  document.addEventListener('click', function (event) {
    var keep = event.target.closest('.bk-keep'), cancel = event.target.closest('.bk-cancel');
    if (keep) choose(keep.closest('.bk'), keep.getAttribute('aria-expanded') !== 'true');
    if (cancel) { choose(cancel.closest('.bk'), false); one(cancel.closest('.bk'), 'keep').focus(); }
  });
  document.addEventListener('click', function (event) {
    var more = event.target.closest('.bk-more'), span = event.target.closest('.bk-strip span');
    if (more) {
      [].forEach.call(more.closest('.bk-all').querySelectorAll('tr[hidden]'), function (row) { row.hidden = false; });
      more.hidden = true;
    }
    if (span) read(span, span.parentNode);
  });
  document.addEventListener('pointerover', function (event) {
    var strip = event.pointerType === 'mouse' && event.target.closest('.bk-strip');
    if (strip) read(event.target.closest('.bk-strip span'), strip);
  });
  document.addEventListener('pointerout', function (event) {
    var strip = event.pointerType === 'mouse' && event.target.closest('.bk-strip');
    if (strip && !strip.contains(event.relatedTarget)) read(null, strip);
  });
  [].forEach.call(document.querySelectorAll('.bk'), ready);
})();
