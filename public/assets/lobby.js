/* Моностейн: лобби — быстрая игра, открытые столы, создание партии. */
(function () {
  'use strict';

  var root = document.getElementById('ms-lobby-root');
  if (!root || !window.MSBoard) return;
  var data = JSON.parse(document.getElementById('ms-lobby-data').textContent || '{}');
  var form = document.getElementById('ms-create');
  // В лобби серия видна, только пока награда дня не забрана.
  // Событие недели: баннер и две кнопки — с ботами сразу или открытый стол для людей.
  (function () {
    var box = document.getElementById('ms-event'), ev = data.event;
    if (!box || !ev) return;
    var left = Math.max(0, ev.ends_at - Math.floor(Date.now() / 1000));
    var d = Math.floor(left / 86400), h = Math.floor(left % 86400 / 3600);
    var track = '';
    if (ev.holiday && ev.progress) {
      track = '<ol class="ms-holiday" aria-label="' + T('Награды ярмарки') + '">' + ev.progress.track.map(function (st) {
        var icon = st.kind === 'token' ? (st.glyph || '●') : st.kind === 'dice' ? '<span class="ms-die ms-die--sm ms-die--' + st.style + '">5</span>'
          : st.kind === 'frame' ? '<span class="ms-frame-prev ms-frame--' + st.style + '"></span>' : '<span class="ms-theme-chip ms-theme-' + st.style + '"></span>';
        return '<li class="ms-holiday__step' + (st.done ? ' is-done' : '') + '"><span class="ms-holiday__icon" aria-hidden="true">' + icon + '</span>' +
          '<span class="small"><b class="ms-holiday__title"></b><span class="muted"> · ' + st.need + ' ' + TP(st.need, T('партия'), T('партии'), T('партий')) + (st.done ? ' ✓' : '') + '</span></span></li>';
      }).join('') + '</ol>' +
        '<p class="small muted">' + T('Доиграно партий ярмарки: {n}. Награды бесплатные и остаются навсегда.', { n: ev.progress.games }) + '</p>';
    }
    box.innerHTML = ('<div class="ms-event__head"><span class="ms-pill ms-pill--amber">' + (ev.holiday ? T('праздник') : T('событие недели')) + '</span><span class="small muted">' + T('ещё') + ' ') + (d > 0 ? d + T(' дн ') : '') + h + (' ' + T('ч') + '</span></div>') +
      '<h2 class="ms-event__title"></h2><p class="small"></p>' +
      ('<p class="small muted">' + T('За доигранную партию события (от') + ' ') + ev.min_rounds + T(' кругов) — +') + ev.bonus + (' ' + T('опыта сезона.') + '</p>') +
      track +
      ('<div class="ms-action__row"><button type="button" class="ms-btn ms-btn--amber" data-event-play="bots">' + T('Сыграть с ботами') + '</button>') +
      ('<button type="button" class="ms-btn ms-btn--ghost" data-event-play="open">' + T('Открыть стол') + '</button></div>');
    box.querySelector('.ms-event__title').textContent = ev.title;
    if (ev.holiday && ev.progress) {
      box.querySelectorAll('.ms-holiday__title').forEach(function (el, i) { el.textContent = T(ev.progress.track[i].title); });
    }
    box.querySelector('p').textContent = ev.desc;
    if (data.upcoming && !ev.holiday) {
      var dd = Math.max(1, Math.ceil((data.upcoming.starts_at - Math.floor(Date.now() / 1000)) / 86400));
      box.insertAdjacentHTML('beforeend', '<p class="small ms-event__soon"></p>');
      box.querySelector('.ms-event__soon').textContent = T('Скоро праздник «{title}» — через {n} дн.', { title: data.upcoming.title, n: dd });
    }
    box.hidden = false;
    box.addEventListener('click', function (e) {
      var b = e.target.closest('[data-event-play]');
      if (!b) return;
      b.disabled = true;
      var bots = b.getAttribute('data-event-play') === 'bots';
      fetch('/api/v1/game', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ event: true, max_players: 4, bots: bots ? 3 : 0, is_public: true }) })
        .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || T('Ошибка')); return j; }); })
        .then(function (j) { location.href = j.url; })
        .catch(function (err) { b.disabled = false; b.insertAdjacentHTML('afterend', '<span class="ms-error small"></span>'); b.nextSibling.textContent = ' ' + err.message; });
    });
  })();

  if (window.MSStreak) window.MSStreak.mount(document.getElementById('ms-streak'), data.streak, { hideWhenClaimed: true, compact: true });
  var selectedBoard = null;

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function api(method, url, body) {
    var opts = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok) throw new Error(d.error || (T('Ошибка ') + r.status));
        return d;
      });
    });
  }

  function plural(n, one, few, many) {
    if (window.TP) return TP(n, one, few, many);
    var m10 = n % 10;
    var m100 = n % 100;
    if (m10 === 1 && m100 !== 11) return one;
    if (m10 >= 2 && m10 <= 4 && (m100 < 10 || m100 >= 20)) return few;
    return many;
  }

  // --- поля
  var boardsBox = document.getElementById('ms-boards');
  var boards = (data.boards || []).filter(function (b) { return b.valid; });
  boards.forEach(function (b, i) {
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'ms-board-pick';
    btn.setAttribute('data-id', b.id);
    btn.appendChild(window.MSBoard.mini(b.preview || []));
    if (b.icon && /^\/assets\/boards\/[a-z0-9_-]+\.(svg|webp|png)$/.test(b.icon)) {
      var ic = document.createElement('img');
      ic.className = 'ms-board-pick__icon'; ic.src = b.icon; ic.alt = ''; ic.width = 32; ic.height = 32;
      btn.appendChild(ic);
    }
    var meta = document.createElement('div');
    meta.innerHTML = '<div class="ms-board-pick__name">' + esc(b.name) + '</div><div class="small muted">' + b.cells + ' ' + plural(b.cells, T('клетка'), T('клетки'), T('клеток')) +
      (b.branches ? ' · ' + b.branches + ' ' + plural(b.branches, T('развилка'), T('развилки'), T('развилок')) : T(' · по кругу')) +
      (b.theme ? ' · <span class="ms-pill ms-pill--indigo">' + T('тематическое') + '</span>' : '') +
      (b.author ? T(' · автор ') + esc(b.author) : '') +
      (!b.published ? (' · <span class="ms-pill ms-pill--red">' + T('черновик') + '</span>') : '') + '</div>';
    btn.appendChild(meta);
    btn.addEventListener('click', function () { pick(b.id); });
    boardsBox.appendChild(btn);
    if (i === 0) selectedBoard = b.id;
  });
  if (!boards.length) {
    boardsBox.innerHTML = ('<p class="muted small">' + T('Нет опубликованных полей.')) + (data.isAdmin ? (' <a href="/panel/game-boards">' + T('Создайте поле') + '</a>.') : '') + '</p>';
  }
  function pick(id) {
    selectedBoard = id;
    boardsBox.querySelectorAll('.ms-board-pick').forEach(function (b) {
      b.classList.toggle('is-active', Number(b.getAttribute('data-id')) === id);
    });
  }
  if (selectedBoard !== null) pick(selectedBoard);

  // --- места и боты
  var maxSel = document.getElementById('ms-max');
  var botSel = document.getElementById('ms-bots');
  var hint = document.getElementById('ms-create-hint');
  function fillBots() {
    var max = Number(maxSel.value);
    var cur = botSel.value === '' ? max - 1 : Number(botSel.value);
    botSel.innerHTML = '';
    for (var i = 0; i < max; i++) {
      var o = document.createElement('option');
      o.value = String(i);
      o.textContent = i === 0 ? T('Без ботов') : String(i);
      botSel.appendChild(o);
    }
    botSel.value = String(Math.min(cur, max - 1));
    updateHint();
  }
  function updateHint() {
    var max = Number(maxSel.value);
    var bots = Number(botSel.value);
    var humans = max - bots;
    hint.textContent = humans === 1
      ? T('Партия начнётся сразу: вы и ') + bots + ' ' + plural(bots, T('бот'), T('бота'), T('ботов')) + '.'
      : T('Ждём ещё ') + (humans - 1) + ' ' + plural(humans - 1, T('игрока'), T('игроков'), T('игроков')) + T('. Можно начать раньше — свободные места займут боты.');
  }
  maxSel.addEventListener('change', fillBots);
  botSel.addEventListener('change', updateHint);
  fillBots();

  // --- версия правил: подставляем её значения по умолчанию, создатель может поменять
  var BASE = { start_cash: '1500', turn_seconds: '60', duration_minutes: '0' };
  function applyMode(input) {
    var preset = JSON.parse(input.getAttribute('data-preset') || '{}');
    var fixed = JSON.parse(input.getAttribute('data-fixed') || '{}');
    Object.keys(BASE).forEach(function (k) {
      var sel = form.elements[k];
      if (sel) sel.value = String(preset[k] != null ? preset[k] : BASE[k]);
    });
    var mp = form.elements.max_players;
    if (mp) {
      Array.prototype.forEach.call(mp.options, function (o) { o.disabled = fixed.teams === true && o.value !== '4'; });
      if (fixed.teams === true && mp.value !== '4') { mp.value = '4'; mp.dispatchEvent(new Event('change')); }
    }
    var auc = form.elements.auction;
    if (auc) {
      auc.disabled = fixed.auction === true;
      if (fixed.auction === true) auc.checked = true;
    }
  }
  form.querySelectorAll('input[name="mode"]').forEach(function (r) {
    r.addEventListener('change', function () { if (r.checked) applyMode(r); });
  });

  // --- создание
  var errBox = document.getElementById('ms-create-error');
  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    errBox.classList.add('hidden');
    var fd = new FormData(form);
    var body = {
      board_template_id: selectedBoard,
      max_players: Number(fd.get('max_players')),
      bots: Number(fd.get('bots')),
      turn_seconds: Number(fd.get('turn_seconds')),
      duration_minutes: Number(fd.get('duration_minutes')),
      mode: String(fd.get('mode') || 'classic'),
      bot_level: String(fd.get('bot_level') || 'normal'),
      start_cash: Number(fd.get('start_cash')),
      auction: form.elements.auction.checked,
      incidents: form.elements.incidents ? form.elements.incidents.checked : true,
      is_public: fd.get('is_public') === 'on'
    };
    var btn = document.getElementById('ms-create-btn');
    btn.disabled = true;
    api('POST', '/api/v1/game', body)
      .then(function (r) { location.href = r.url; })
      .catch(function (e) {
        errBox.textContent = e.message;
        errBox.classList.remove('hidden');
        btn.disabled = false;
      });
  });

  // --- быстрая игра
  document.getElementById('ms-quick').addEventListener('click', function (ev) {
    var btn = ev.currentTarget;
    btn.disabled = true;
    btn.textContent = T('Ищем стол…');
    api('POST', '/api/v1/game/quick', {})
      .then(function (r) { location.href = r.url; })
      .catch(function (e) {
        btn.disabled = false;
        btn.textContent = T('Быстрая игра');
        errBox.textContent = e.message;
        errBox.classList.remove('hidden');
      });
  });

  // --- открытые столы
  var openBox = document.getElementById('ms-open');
  var openCount = document.getElementById('ms-open-count');
  function renderOpen(list) {
    openCount.textContent = list.length ? list.length + ' ' + plural(list.length, T('стол'), T('стола'), T('столов')) : '';
    if (!list.length) {
      openBox.innerHTML = '<div class="ms-empty"><img class="ms-mascot ms-mascot--empty" src="/assets/mascot/mishka-empty.svg" alt="" width="96" height="96"><p>' + T('Свободных столов нет. Создайте свой или нажмите «Быстрая игра».') + '</p></div>';
      return;
    }
    openBox.innerHTML = list.map(function (g) {
      var seats = '';
      for (var i = 0; i < g.max; i++) {
        seats += '<span class="ms-seat' + (i < g.players ? ' is-taken' : (i >= g.max - g.bots ? ' is-bot' : '')) + '"></span>';
      }
      var full = g.players >= g.max;
      return '<div class="ms-table-row"><div><b>' + esc(g.board) + '</b><div class="small muted">' + esc(g.mode || T('Классика')) + T(' · создатель ') + esc(g.creator) + T(' · ход ') + g.turn_seconds + T(' с') +
        (g.duration_minutes ? ' · ' + g.duration_minutes + T(' мин') : '') + '</div></div>' +
        '<span class="ms-seats" title="' + g.players + T(' из ') + g.max + '">' + seats + '</span>' +
        (g.mine ? '<a class="ms-btn ms-btn--sm" href="/game/' + esc(g.id) + (T('">Мой стол') + '</a></div>')
          : '<button type="button" class="ms-btn ms-btn--primary ms-btn--sm" data-join="' + esc(g.id) + '"' + (full ? ' disabled' : '') + (T('>Сесть') + '</button></div>'));
    }).join('');
  }
  openBox.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-join]');
    if (!b) return;
    var id = b.getAttribute('data-join');
    b.disabled = true;
    api('POST', '/api/v1/game/' + id + '/join', {})
      .then(function () { location.href = '/game/' + id; })
      .catch(function (e) { b.disabled = false; errBox.textContent = e.message; errBox.classList.remove('hidden'); });
  });
  renderOpen(data.open || []);
  setInterval(function () {
    if (document.hidden) return;
    api('GET', '/api/v1/game/open').then(function (r) { renderOpen(r.games || []); }).catch(function () {});
  }, 5000);
})();
