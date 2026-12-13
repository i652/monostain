/* Моностейн: рейтинговый поиск — встать в очередь, опрашивать, перейти в найденную партию. */
(function () {
  'use strict';

  var form = document.getElementById('ms-match');
  if (!form) return;
  var btn = document.getElementById('ms-match-go');
  var box = document.getElementById('ms-match-status');
  var timer = null;
  var searching = false;

  function api(method, body) {
    var opts = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    return fetch('/api/v1/match', opts).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok) throw new Error(d.error || (T('Ошибка ') + r.status));
        return d;
      });
    });
  }

  function clock(sec) {
    var m = Math.floor(sec / 60);
    var s = sec % 60;
    return m + ':' + (s < 10 ? '0' : '') + s;
  }

  function setSearching(on) {
    searching = on;
    btn.textContent = on ? T('Отменить поиск') : T('Найти соперников');
    btn.className = on ? 'ms-btn ms-btn--big' : 'ms-btn ms-btn--amber ms-btn--big';
    Array.prototype.forEach.call(form.querySelectorAll('input[name="mode"]'), function (i) { i.disabled = on; });
    if (!on) {
      clearTimeout(timer);
      box.hidden = true;
    }
  }

  function show(d) {
    if (d.state === 'matched') {
      box.hidden = false;
      box.textContent = T('Соперники найдены! Открываем партию…');
      window.location.href = d.url;
      return;
    }
    if (d.state !== 'searching') {
      setSearching(false);
      return;
    }
    setSearching(true);
    box.hidden = false;
    box.innerHTML = ('<span><b>' + T('Ищем соперников ·') + ' ') + clock(d.waited) + '</b></span>' +
      '<span class="small">' + (d.mode_title || '') + T(' · в очереди: ') + d.in_queue + T(' · разброс ±') + d.window + '</span>';
    var counter = form.querySelector('[data-count="' + d.mode + '"]');
    if (counter) counter.textContent = d.in_queue;
    clearTimeout(timer);
    timer = setTimeout(poll, 2000);
  }

  function fail(e) {
    box.hidden = false;
    box.textContent = e.message;
  }

  function poll() {
    api('GET').then(show).catch(function (e) {
      fail(e);
      timer = setTimeout(poll, 4000);
    });
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (searching) {
      api('DELETE').then(function () { setSearching(false); }).catch(fail);
      return;
    }
    var mode = (form.querySelector('input[name="mode"]:checked') || {}).value || 'classic';
    btn.disabled = true;
    api('POST', { mode: mode }).then(show).catch(fail).then(function () { btn.disabled = false; });
  });

  // Поиск продолжается после перезагрузки страницы.
  poll();
})();
