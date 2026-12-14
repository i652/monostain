/* Моностейн: игровая комната. Сервер — источник истины; клиент шлёт намерения и рисует состояние. */
(function () {
  'use strict';

  var root = document.getElementById('ms-room');
  if (!root || !window.MSBoard) return;
  var gameId = root.getAttribute('data-game');
  var initial = JSON.parse(document.getElementById('ms-initial').textContent || '{}');
  var B = window.MSBoard;
  var money = B.money;

  var S = {
    snap: null,
    version: -1,
    chatId: 0,
    chat: [],
    tab: null,
    modal: null,
    selected: null,
    offset: 0,
    busy: false,
    unreadChat: false,
    boardKey: null,
    lastRoll: null,
    hoverRoute: null,
    trade: { to: null, give: {}, get: {}, give_cash: 0, get_cash: 0 },
    pollTimer: null,
    seenTrades: {},
    needed: null,
    cashFx: {},
    lastCardN: null,
    baseTitle: document.title
  };

  var $ = function (sel) { return root.querySelector(sel); };
  var els = {
    title: $('#ms-title'), dice: $('#ms-dice'), phase: $('#ms-phase'), timer: $('#ms-timer'),
    players: $('#ms-players'), log: $('#ms-log'), svg: $('#ms-svg'), overlay: $('#ms-overlay'),
    action: $('#ms-action'), cellinfo: $('#ms-cellinfo'), tabs: $('#ms-tabs'), panel: null,
    topbar: $('#ms-topbar'), tip: $('#ms-tip'), wrap: $('#ms-boardwrap')
  };

  var board = B.create(els.svg, { onCellClick: onCellClick, onCellHover: onCellHover, defaultArt: '/assets/boards/city.svg' });
  // События партии отыгрываются на поле (board-fx.js): монеты, домики, штампы, происшествия.
  var fx = window.MSFx ? window.MSFx.create(board, { stage: els.wrap, text: function (l) { return logText(l); } }) : null;

  // ------------------------------------------------------------------ утилиты

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function h(html) {
    var t = document.createElement('template');
    t.innerHTML = html.trim();
    return t.content;
  }

  function toast(msg, isError) {
    var n = document.createElement('div');
    n.className = 'ms-toast' + (isError ? ' ms-toast--error' : '');
    n.textContent = msg;
    n.setAttribute('role', 'status');
    document.body.appendChild(n);
    setTimeout(function () { n.remove(); }, isError ? 4200 : 2400);
  }

  function api(method, url, body) {
    var opts = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (data) {
        if (!r.ok) throw new Error(data.error || (T('Ошибка ') + r.status));
        return data;
      });
    });
  }

  function uid() {
    return Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
  }

  function st() { return S.snap && S.snap.state; }
  function nowSec() { return Date.now() / 1000 + S.offset; }
  function cellOf(pos) { return st().board.cells[pos]; }
  // Подписи тематического поля (тип клетки, таблица ренты, тюрьма); у обычных полей — пусто.
  function themeLabels() { var s = st(); return (s && s.board && s.board.labels) || {}; }
  function typeLabel(t) { var l = themeLabels().types; return l && l[t] ? T(l[t]) : (B.TYPE_LABEL[t] || t || ''); }
  function playerColor(p) { return B.TOKEN_COLORS[p.color % 8]; }
  function propsOf(state, pi) {
    return B.entries(state.props).filter(function (e) { return e[1].owner === pi; }).map(function (e) { return e[0]; });
  }
  function groupCells(state, g) {
    return B.entries(state.board.cells).filter(function (e) { return e[1].type === 'property' && e[1].group === g; }).map(function (e) { return e[0]; });
  }
  function ownsGroup(state, pi, g) {
    var cells = groupCells(state, g);
    var team = state.players[pi] && state.players[pi].team;
    return cells.length > 0 && cells.every(function (pos) {
      var o = state.props[pos] && state.props[pos].owner;
      return o === pi || (o != null && team != null && state.players[o].team === team);
    });
  }
  function can(action) { return st() && (st().actions || []).indexOf(action) >= 0; }
  function isMyTurn() { var s = st(); return s && s.me >= 0 && s.turn === s.me && s.phase !== 'finished'; }
  function unmortgageCost(price) { return Math.ceil(Math.floor(price / 2) * 1.1); }

  var PHASE = {
    roll: T('бросок'), branch: T('развилка'), moving: T('движение'), buy: T('покупка'), auction: T('аукцион'),
    debt: T('долг'), paying: T('оплата'), act: T('действия'), finished: T('партия окончена')
  };
  var DIR = { left: '↰', straight: '↑', right: '↱' };
  var DIR_TEXT = { left: T('налево'), straight: T('прямо'), right: T('направо') };
  var DIE = ['', '⚀', '⚁', '⚂', '⚃', '⚄', '⚅'];

  // ------------------------------------------------------------------ сеть

  function signal(kind) {
    if (window.MSTurnSignal) window.MSTurnSignal.notify(kind);
  }

  // Как на сервере: есть действия, кроме «предложить сделку» и «сдаться».
  function needsMe(s) {
    if (!s || s.me < 0 || s.phase === 'finished') return false;
    return (s.actions || []).some(function (a) { return a !== 'trade_offer' && a !== 'resign'; });
  }

  // Всплывающие «+40 / −120» у игроков, когда меняются деньги.
  function trackCash(prev, next) {
    if (!prev || !next || !prev.players || !next.players) return;
    var now = Date.now();
    next.players.forEach(function (p, i) {
      var was = prev.players[i];
      if (!was || was.cash === p.cash) return;
      S.cashFx[i] = { d: p.cash - was.cash, at: now };
    });
  }

  function applySnapshot(snap) {
    var prevStatus = S.snap ? S.snap.status : null;
    trackCash(S.snap && S.snap.state, snap.state);
    S.snap = snap;
    S.version = snap.version;
    if (snap.state && typeof snap.state.now === 'number') {
      S.offset = snap.state.now - Date.now() / 1000;
    }
    if (prevStatus === 'waiting' && snap.status === 'active') {
      toast(T('Партия началась!'));
      signal('start');
    }
    // Сигнал, когда от меня снова ждут действия (ход, ставка, долг).
    var need = needsMe(snap.state);
    if (need && S.needed === false) signal('turn');
    S.needed = need;
    if (snap.state) {
      var me = snap.state.me;
      B.entries(snap.state.trades).forEach(function (e) {
        var t = e[1];
        if (t.status === 'open' && t.to === me && !S.seenTrades[e[0]]) {
          S.seenTrades[e[0]] = true;
          if (prevStatus !== null) {
            toast(snap.state.players[t.from].name + T(' предлагает обмен'));
            signal('trade');
          }
        }
      });
    }
    render();
  }

  function poll() {
    clearTimeout(S.pollTimer);
    api('GET', '/api/v1/game/' + gameId + '/state?v=' + S.version + '&chat=' + S.chatId)
      .then(function (data) {
        if (data.chat && data.chat.length) addChat(data.chat);
        S.chatPrimed = true;
        if (data.changed) {
          var snap = Object.assign({}, data);
          delete snap.changed; delete snap.chat;
          applySnapshot(snap);
        }
        schedule();
      })
      .catch(function () { schedule(4000); });
  }

  // WebSocket: сервер шлёт «партия изменилась» — забираем снимок сразу, а опрос становится редкой подстраховкой.
  var WS = { sock: null, live: false, retry: 1000 };
  function wsConnect() {
    var meta = document.querySelector('meta[name="ms-ws"]');
    if (!meta || !window.WebSocket) return;
    var url = meta.getAttribute('content') || '/ws';
    if (url.charAt(0) === '/') url = (location.protocol === 'https:' ? 'wss://' : 'ws://') + location.host + url;
    var sock;
    try { sock = new WebSocket(url); } catch (e) { return; }
    WS.sock = sock;
    sock.onopen = function () {
      WS.live = true;
      WS.retry = 1000;
      sock.send(JSON.stringify({ sub: gameId }));
      poll();
    };
    sock.onmessage = function (ev) {
      var m = null;
      try { m = JSON.parse(ev.data); } catch (e) { return; }
      if (m && m.t === 'game' && m.id === gameId) poll();
    };
    sock.onclose = function () {
      WS.live = false;
      WS.sock = null;
      if (S.snap && S.snap.status === 'finished') return;
      setTimeout(wsConnect, WS.retry);
      WS.retry = Math.min(WS.retry * 2, 30000);
    };
  }

  function schedule(ms) {
    var status = S.snap ? S.snap.status : 'waiting';
    var delay = ms || (status === 'active' ? 1000 : status === 'waiting' ? 2000 : 6000);
    if (WS.live && !ms) delay = Math.max(delay, status === 'finished' ? 6000 : 8000);
    if (document.hidden) delay = Math.max(delay, 5000);
    S.pollTimer = setTimeout(poll, delay);
  }

  document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });

  function send(action, extra) {
    if (S.busy) return Promise.resolve();
    S.busy = true;
    setBusy(true);
    var body = Object.assign({ action: action, client_msg_id: uid() }, extra || {});
    return api('POST', '/api/v1/game/' + gameId + '/commands', body)
      .then(function (snap) { applySnapshot(snap); return true; })
      .catch(function (e) { toast(e.message, true); return false; })
      .then(function (ok) { S.busy = false; setBusy(false); return ok; });
  }

  function setBusy(on) {
    root.querySelectorAll('[data-cmd]').forEach(function (b) { b.disabled = on; });
  }

  // ------------------------------------------------------------------ центр поля и подсказки

  /** Клетки под форму места: на широком экране поле растягивается в ширину, клетки становятся шире. */
  var fitTimer = null;
  function fitCells() {
    var b = board.board;
    if (!b) return;
    var list = B.entries(b.cells).map(function (e) { return e[1]; });
    if (!list.length) return;
    var x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
    list.forEach(function (c) { x0 = Math.min(x0, c.x); y0 = Math.min(y0, c.y); x1 = Math.max(x1, c.x); y1 = Math.max(y1, c.y); });
    var cols = x1 - x0 + 1, rows = y1 - y0 + 1;
    var cs = getComputedStyle(els.wrap);
    var w = els.wrap.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
    var hgt = els.wrap.clientHeight - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom);
    if (w <= 0 || hgt <= 0) return;
    var unitH = (rows * (B.CELL + B.GAP) - B.GAP + 12) / hgt; // единиц viewBox на пиксель по высоте
    var sx = ((w * unitH - 12 + B.GAP) / cols) - B.GAP;
    if (window.matchMedia('(max-width: 900px)').matches) sx = B.CELL; // на телефоне поле квадратное
    if (board.setCellWidth(sx)) { renderHighlights(); if (S.selected !== null) renderCellInfo(); }
  }
  function scheduleFit() { clearTimeout(fitTimer); fitTimer = setTimeout(fitCells, 120); }
  if (window.ResizeObserver) new ResizeObserver(scheduleFit).observe(els.wrap);
  else window.addEventListener('resize', scheduleFit);

  /** Подсказка при наведении на клетку: название, цена, владелец, постройки. */
  var canHover = window.matchMedia && window.matchMedia('(hover: hover)').matches;
  function onCellHover(pos, ev) {
    var s = st();
    if (!canHover || pos === null || !s || !ev) { els.tip.hidden = true; return; }
    var c = cellOf(pos);
    var pr = s.props[pos];
    var rows = [];
    rows.push('<span class="ms-tip__type">' + esc(typeLabel(c.type)) + (c.price ? ' · ' + money(c.price) : (c.type === 'tax' ? ' · −' + money(c.tax) : '')) + '</span>');
    if (pr) {
      var o = s.players[pr.owner];
      rows.push('<span class="ms-tip__owner"><i style="background:' + playerColor(o) + '"></i>' + esc(pr.owner === s.me ? T('Ваша') : o.name) +
        (pr.houses === 5 ? ' · ' + T('отель') : pr.houses ? ' · ' + T('домов:') + ' ' + pr.houses : '') + (pr.mortgaged ? ' · ' + T('заложена') : '') + '</span>');
    } else if (c.price) {
      rows.push('<span class="ms-tip__owner muted">' + T('Свободна') + '</span>');
    }
    if (c.type === 'property' && c.rent && s.rules.build !== false && s.rules.rent_scale !== 'group') rows.push('<span class="muted">' + T('Аренда без домов') + ' ' + money(c.rent[0]) + ' · ' + T('с отелем') + ' ' + money(c.rent[5]) + '</span>');
    els.tip.innerHTML = '<b>' + esc(c.name) + '</b>' + rows.join('');
    els.tip.hidden = false;
    var wr = els.wrap.getBoundingClientRect();
    var cr = ev.currentTarget.getBoundingClientRect();
    var tw = els.tip.offsetWidth, th = els.tip.offsetHeight;
    var x = Math.max(4, Math.min(wr.width - tw - 4, cr.left - wr.left + cr.width / 2 - tw / 2));
    var y = cr.top - wr.top - th - 8;
    if (y < 4) y = cr.bottom - wr.top + 8;
    els.tip.style.left = x + 'px';
    els.tip.style.top = y + 'px';
  }

  // ------------------------------------------------------------------ журнал: всплывающие события + попап с историей

  var LOG_KIND = {
    buy: T('Покупки'), auction: T('Торги'), trade: T('Обмены'), deal: T('Обмены'), pay: T('Аренда'),
    build: T('Постройки'), mortgage: T('Залог'), card: T('Карточки'), jail: T('Тюрьма')
  };
  var LOG_FILTERS = [['', T('Все')], ['buy', T('Покупки')], ['auction', T('Торги')], ['trade', T('Обмены')], ['pay', T('Аренда')], ['build', T('Постройки и залог')], ['card', T('Карточки')], ['jail', T('Тюрьма')]];
  S.logAll = [];
  S.logFilter = { p: '', k: '' };

  function logText(l) { return l.f ? T(l.f, l.a) : T(l.m); }
  function logKey(l) { return l.t + '|' + l.k + '|' + l.m; }
  function logGroup(k) { return k === 'deal' ? 'trade' : k === 'mortgage' ? 'build' : k; }
  /** Имена игроков, к которым относится запись (кто действует и кому платят/предлагают). */
  function logPeople(l) {
    var a = l.a || {};
    return [a.p, a.to, a.from].filter(function (x) { return typeof x === 'string' && x !== ''; });
  }

  // Сервер хранит последние записи; клиент копит всё, что видел за сессию, чтобы история не обрезалась.
  function mergeLog(list) {
    var all = S.logAll;
    if (!all.length) { S.logAll = list.slice(); return []; }
    var lastKey = logKey(all[all.length - 1]);
    var from = -1;
    for (var i = list.length - 1; i >= 0; i--) { if (logKey(list[i]) === lastKey) { from = i; break; } }
    var fresh = from >= 0 ? list.slice(from + 1) : list.filter(function (l) { return !all.some(function (x) { return logKey(x) === logKey(l); }); });
    S.logAll = all.concat(fresh).slice(-1000);
    return fresh;
  }

  // Раскладка экрана: «focus» — поле и колонка справа без шапки сайта (по умолчанию, выбор владельца), «solo» — то же с шапкой, «duo» — игроки слева, ход справа.
  function layout() {
    var q = /[?&]layout=(solo|duo|focus)/.exec(location.search);
    if (q) { try { localStorage.setItem('ms_layout', q[1]); } catch (e) { /* приватный режим */ } return q[1]; }
    try { var v = localStorage.getItem('ms_layout'); return v === 'duo' || v === 'solo' ? v : 'focus'; } catch (e) { return 'focus'; }
  }
  function applyLayout(v) {
    try { localStorage.setItem('ms_layout', v); } catch (e) { /* приватный режим */ }
    root.classList.toggle('ms-room--solo', v !== 'duo');
    document.body.classList.toggle('ms-focus', v === 'focus');
    placeFeed();
    scheduleFit();
  }
  root.classList.toggle('ms-room--solo', layout() !== 'duo');
  document.body.classList.toggle('ms-focus', layout() === 'focus');

  var FEED_MAX = 3;
  var feed = null;
  function feedBox() {
    if (feed) return feed;
    feed = document.createElement('div');
    feed.className = 'ms-feed';
    feed.setAttribute('aria-live', 'polite');
    placeFeed();
    return feed;
  }
  // На компьютере события живут в свободной части колонки (не перекрывают поле и кнопки), на телефоне — поверх, сверху.
  var narrow = window.matchMedia('(max-width: 900px)');
  function placeFeed() {
    if (!feed) return;
    if (narrow.matches) { feed.classList.remove('ms-feed--inline'); if (feed.parentNode !== document.body) document.body.appendChild(feed); return; }
    feed.classList.add('ms-feed--inline');
    var col = layout() === 'duo' ? root.querySelector('.ms-col--left') : root.querySelector('.ms-col--right');
    var before = layout() === 'duo' ? null : els.tabs;
    if (feed.parentNode !== col || feed.nextSibling !== before) col.insertBefore(feed, before);
  }
  if (narrow.addEventListener) narrow.addEventListener('change', placeFeed);
  /** Всплывающее событие в нижнем углу: не больше трёх сразу, старые уходят первыми. */
  function pushFeed(l) {
    if (l.k === 'land' && !/союзник/.test(l.m)) return; // «на клетке …» — видно по фишке на поле
    var box = feedBox();
    var n = document.createElement('button');
    n.type = 'button';
    n.className = 'ms-feed__item ms-feed__item--' + logGroup(l.k);
    n.setAttribute('data-open-log', '');
    n.textContent = logText(l);
    box.appendChild(n);
    while (box.children.length > FEED_MAX) box.firstChild.remove();
    setTimeout(function () { n.classList.add('is-gone'); setTimeout(function () { n.remove(); }, 300); }, l.k === 'auction' ? 6000 : 4500);
  }

  function renderLog(s) {
    els.log.hidden = true;
    var fresh = mergeLog(s.log || []);
    fresh.slice(-FEED_MAX).forEach(pushFeed);
    if (fx) fx.play(fresh, s);
    if (S.modal && S.modal.kind === 'log') renderJournal(s);
  }

  function renderJournal(s) {
    setModalHead(esc(T('Журнал партии')));
    var f = S.logFilter;
    var chip = function (attr, val, label, on, dot) {
      return '<button type="button" class="ms-chip' + (on ? ' is-on' : '') + '" ' + attr + '="' + esc(val) + '">' + (dot ? '<i style="background:' + dot + '"></i>' : '') + esc(label) + '</button>';
    };
    var who = chip('data-log-p', '', T('Все игроки'), f.p === '') + s.players.map(function (p) { return chip('data-log-p', p.name, p.name, f.p === p.name, playerColor(p)); }).join('');
    var kinds = LOG_FILTERS.map(function (x) { return chip('data-log-k', x[0], x[1], f.k === x[0]); }).join('');
    var rows = S.logAll.filter(function (l) {
      if (f.k && logGroup(l.k) !== f.k) return false;
      if (f.p && logPeople(l).indexOf(f.p) < 0) return false;
      return true;
    }).slice().reverse();
    var colorOf = {};
    s.players.forEach(function (p) { colorOf[p.name] = playerColor(p); });
    var list = rows.map(function (l) {
      var p = l.a && l.a.p;
      var d = new Date(l.t * 1000);
      var tm = ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
      return '<li class="ms-jrow ms-jrow--' + esc(logGroup(l.k)) + '"><span class="ms-jrow__dot" style="background:' + (colorOf[p] || 'var(--ms-line-strong)') + '"></span>' +
        '<span class="ms-jrow__text">' + esc(logText(l)) + '</span>' +
        (LOG_KIND[l.k] ? '<span class="ms-jrow__kind">' + esc(LOG_KIND[l.k]) + '</span>' : '') + '<time>' + tm + '</time></li>';
    }).join('');
    els.panel.innerHTML = '<div class="ms-jfilter"><div class="ms-chips">' + who + '</div><div class="ms-chips">' + kinds + '</div></div>' +
      (list ? '<ol class="ms-journal">' + list + '</ol>' : '<p class="muted">' + T('Таких событий пока не было.') + '</p>');
  }

  // ------------------------------------------------------------------ рендер

  function render() {
    var snap = S.snap;
    if (!snap) return;
    if (snap.status === 'waiting' || !snap.state) {
      renderWaiting();
      return;
    }
    var s = snap.state;
    maybeAutoSummary(s);
    var key = gameId + ':' + Object.keys(s.board.cells).length;
    if (S.boardKey !== key) {
      board.setBoard(s.board);
      S.boardKey = key;
      fitCells();
    }
    // Тема поля из магазина видна только владельцу.
    var myTheme = s.me >= 0 && s.players[s.me].skin ? s.players[s.me].skin.theme : 'classic';
    // Снимаем прежнюю тему (любую .ms-theme-*) и ставим свою: список тем растёт вместе с каталогом.
    Array.prototype.slice.call(els.svg.classList).forEach(function (c) { if (c.indexOf('ms-theme-') === 0 && c !== 'ms-theme-' + myTheme) els.svg.classList.remove(c); });
    if (myTheme && myTheme !== 'classic') els.svg.classList.add('ms-theme-' + myTheme);
    board.update(s);
    renderTop(s);
    renderPlayers(s);
    renderLog(s);
    renderAction(s);
    renderAuction(s);
    renderCellInfo();
    renderModal();
    renderHighlights();
    els.overlay.classList.add('hidden');
    var myTurn = isMyTurn() || (s.phase === 'auction' && can('bid')) || (s.phase === 'debt' && can('pay_debt')) || (s.phase === 'debt' && can('bankrupt'));
    document.title = (myTurn ? T('● Ваш ход — ') : '') + S.baseTitle;
  }

  function renderTop(s) {
    var MODE = { classic: T('Классика'), blitz: T('Блиц'), landlord: T('Рантье'), auction: T('Торги'), teams: T('Команды 2×2'), credit: T('Кредит'), nojail: T('Без тюрьмы'), speed: T('Скорость') };
    els.title.textContent = (MODE[s.rules.mode] || T('Классика')) + T(' · раунд ') + s.round + (s.rules.max_rounds ? T(' из ') + s.rules.max_rounds : '');
    var d = s.dice || [0, 0];
    var rollKey = s.roll_no + ':' + d.join(',');
    var animate = S.lastRoll !== null && S.lastRoll !== rollKey;
    S.lastRoll = rollKey;
    var roller = s.players[s.turn] || {};
    var dieStyle = roller.skin && roller.skin.dice && roller.skin.dice !== 'classic' ? ' ms-die--' + roller.skin.dice : '';
    // Без броска — пустые места под кубики, чтобы строка над полем не меняла размер.
    els.dice.innerHTML = !s.dice ? '<span class="ms-die is-empty"></span><span class="ms-die is-empty"></span>' : d.map(function (v) { return '<span class="ms-die' + dieStyle + (animate ? ' is-roll' : '') + '" title="' + v + '">' + v + '</span>'; }).join('');
    var turnP = s.players[s.turn];
    els.phase.innerHTML = s.phase === 'finished'
      ? ('<span class="ms-pill ms-pill--amber">' + T('Партия окончена') + '</span>')
      : '<span class="ms-pill ms-pill--indigo">' + esc(turnP.name) + ' · ' + esc(PHASE[s.phase] || s.phase) + '</span>' +
        (s.ends_at ? (' <span class="ms-pill">' + T('до конца') + ' ') + Math.max(0, Math.ceil((s.ends_at - nowSec()) / 60)) + (' ' + T('мин') + '</span>') : '');
  }

  function tickTimer() {
    var s = st();
    if (!s || s.phase === 'finished' || !s.deadline) {
      els.timer.textContent = '';
      return;
    }
    var left = Math.max(0, Math.round(s.deadline - nowSec()));
    els.timer.textContent = '⏱ ' + left + T(' с');
    els.timer.classList.toggle('is-low', left <= 10);
    var ae = els.action.querySelector('[data-autoend-left]');
    if (ae) ae.textContent = String(left);
    var al = document.querySelector('[data-auc-left]');
    if (al) { al.textContent = String(left); al.parentNode.classList.toggle('is-low', left <= 5); }
  }
  setInterval(tickTimer, 500);

  // Карточка игрока — кнопка: по нажатию открывается его имущество (у себя — с управлением), оттуда — обмен.
  function renderPlayers(s) {
    var html = s.players.map(function (p, i) {
      var meta = [];
      if (p.team != null) meta.push('<span class="ms-pill ' + (p.team ? 'ms-pill--amber' : 'ms-pill--indigo') + T('">команда ') + (p.team ? T('Б') : T('А')) + (s.me >= 0 && i !== s.me && s.players[s.me].team === p.team ? T(' · союзник') : '') + '</span>');
      if (p.bot) meta.push(('<span class="ms-pill">' + T('бот') + '</span>'));
      if (p.loan > 0) meta.push(('<span class="ms-pill ms-pill--red">' + T('займ') + ' ') + money(p.loan) + '</span>');
      if (p.jail > 0) meta.push(('<span class="ms-pill ms-pill--red">' + esc(T(themeLabels().in_jail || 'в тюрьме')) + '</span>'));
      if (p.jail_cards > 0) meta.push(('<span class="ms-pill">' + T('освобождение ×')) + p.jail_cards + '</span>');
      if (p.afk > 0 && !p.out) meta.push(('<span class="ms-pill ms-pill--red">' + T('пропуск') + ' ') + p.afk + '/3</span>');
      if (s.winner === i || (s.winner_team != null && p.team === s.winner_team)) meta.push(('<span class="ms-pill ms-pill--amber">' + T('победитель') + '</span>'));
      meta.push('<span class="ms-player__props">' + propsOf(s, i).length + ' ' + T('влад.') + '</span>');
      var pop = S.pops && S.pops[p.id] && S.pops[p.id].until > Date.now() ? '<span class="ms-react-pop" aria-hidden="true">' + S.pops[p.id].e + '</span>' : '';
      var hint = s.me === i ? T('Моё имущество') : T('Имущество и обмен');
      return '<button type="button" data-player="' + i + '" title="' + esc(hint + ' · ' + T('капитал') + ' ' + money(p.worth)) + '" class="ms-player' + (s.turn === i && s.phase !== 'finished' ? ' is-turn' : '') + (p.out ? ' is-out' : '') + (s.me === i ? ' is-me' : '') + '">' + pop +
        '<span class="ms-player__dot" style="background:' + playerColor(p) + '"></span>' +
        '<span class="ms-player__name">' + (p.skin && p.skin.club ? ('<span class="ms-club-tag" title="' + T('Клуб') + '">') + esc(p.skin.club) + '</span> ' : '') + esc(p.name) + '</span>' +
        '<span class="ms-player__cash' + cashFxClass(i) + '">' + money(p.cash) + cashFxHtml(i) + '</span>' +
        '<span class="ms-player__meta">' + meta.join(' ') + '</span></button>';
    }).join('');
    els.players.innerHTML = html;
    renderReactBar(s);
  }

  var CASH_FX_MS = 2200;
  function cashFxLive(i) { var f = S.cashFx[i]; return f && Date.now() - f.at < CASH_FX_MS ? f : null; }
  function cashFxClass(i) { var f = cashFxLive(i); return f ? (f.d > 0 ? ' is-up' : ' is-down') : ''; }
  function cashFxHtml(i) {
    var f = cashFxLive(i);
    if (!f) return '';
    // Отрицательная задержка — при перерисовке анимация продолжается, а не начинается заново.
    return '<span class="ms-cash-fx ' + (f.d > 0 ? 'ms-cash-fx--up' : 'ms-cash-fx--down') + '" style="animation-delay:-' + (Date.now() - f.at) + 'ms" aria-hidden="true">' +
      (f.d > 0 ? '+' : '−') + money(Math.abs(f.d)) + '</span>';
  }

  /** Вытянутая карточка «Сюрприза»/«Фонда»: текст и кому сколько — видна до конца хода. */
  function drawnCardHtml(s) {
    var c = s.last_card;
    if (!c || c.player !== s.turn || c.round !== s.round || s.phase === 'finished') return '';
    var isNew = S.lastCardN !== null && S.lastCardN !== c.n;
    S.lastCardN = c.n;
    var who = s.players[c.player];
    var fx = [];
    B.entries(c.delta || {}).forEach(function (e) {
      var i = Number(e[0]), d = e[1];
      var name = i === s.me ? T('Вы') : s.players[i].name;
      fx.push('<li class="' + (d > 0 ? 'is-up' : 'is-down') + '"><span>' + esc(name) + '</span><b>' + (d > 0 ? '+' : '−') + money(Math.abs(d)) + '</b></li>');
    });
    var debt = c.debt ? ('<p class="ms-drawn__note">' + T('Не хватает наличных: нужно') + ' ' + money(c.debt) + T(' — заложите имущество или продайте дома.') + '</p>') : '';
    var none = !fx.length && !debt ? ('<p class="ms-drawn__note muted">' + T('Деньги не изменились.') + '</p>') : '';
    return '<div class="ms-drawn ms-drawn--' + esc(c.deck) + (isNew ? ' is-new' : '') + '" role="status">' +
      '<div class="ms-drawn__head"><span>' + esc(T(c.deck_name)) + '</span><span class="ms-drawn__who">' + (c.player === s.me ? T('ваша карточка') : esc(who.name)) + '</span></div>' +
      '<p class="ms-drawn__text">' + esc(T(c.text)) + '</p>' +
      (fx.length ? '<ul class="ms-drawn__fx">' + fx.join('') + '</ul>' : '') + debt + none + '</div>';
  }

  function autoEndLeft(s) { return Math.max(0, Math.ceil(s.deadline - nowSec())); }



  /** Что происходит на спецклетке — простыми словами. */
  function cellHelpHtml(s, pos) {
    var c = cellOf(pos);
    var r = s.rules || {};
    var jailName = typeLabel('jail');
    var text = {
      go: T('Каждый раз, проходя или вставая сюда, получаете') + ' ' + money(r.salary || 200) + '.',
      chance: T('Вытягиваете карточку: деньги от банка или штраф, переход на другую клетку, тюрьма или карточка освобождения. Текст карточки и итог по деньгам появятся в блоке хода у всех игроков.'),
      chest: T('Вытягиваете карточку: чаще всего деньги от банка или от других игроков, иногда расходы. Текст карточки и итог по деньгам появятся в блоке хода у всех игроков.'),
      tax: T('Сбор списывается сразу, решать ничего не нужно. Если наличных не хватает — заложите имущество или продайте дома.'),
      jail: T('Если просто остановились здесь — вы в гостях, ничего не происходит. Если вас отправили сюда — чтобы выйти, выбросьте дубль, заплатите залог') + ' ' + money(50) + T(' или используйте карточку освобождения.'),
      go_to_jail: r.jail === false ? T('В этой версии без тюрьмы: штраф до') + ' ' + money(100) + T(', фишка остаётся на месте.') : T('Фишка сразу отправляется на клетку «') + esc(jailName) + T('», ход заканчивается.'),
      free: T('Передышка: ничего не происходит. Если строить и торговаться не нужно, ход завершится сам.')
    }[c.type];
    if (!text) return '';
    var last = '';
    if ((c.type === 'chance' || c.type === 'chest') && s.last_card && s.last_card.deck === c.type) {
      last = '<p class="small muted">' + T('Последняя карточка:') + ' «' + esc(T(s.last_card.text)) + '»</p>';
    }
    return '<p class="ms-cellhelp small">' + text + '</p>' + last;
  }

  function deedHtml(pos, closable) {
    var s = st();
    var c = cellOf(pos);
    var pr = s.props[pos];
    var color = c.type === 'property' ? B.GROUP_COLORS[(c.group || 0) % B.GROUP_COLORS.length] : '#159A9C';
    var rows = '';
    if (c.type === 'property' && s.rules.rent_scale === 'group') {
      var gsize = Object.keys(s.board.cells).filter(function (k) { var x = s.board.cells[k]; return x.type === 'property' && x.group === c.group; }).length;
      rows = ('<tr><td>' + T('Одна улица группы') + '</td><td>') + money(c.rent[0] * 2) + '</td></tr>' +
        (gsize > 2 ? ('<tr><td>' + T('Две улицы группы') + '</td><td>') + money(c.rent[1]) + '</td></tr>' : '') +
        ('<tr><td>' + T('Вся группа') + '</td><td>') + money(c.rent[3]) + '</td></tr>' +
        ('<tr><td colspan="2" class="muted small">' + T('«Рантье»: строить нельзя') + '</td></tr>');
    } else if (c.type === 'property') {
      var labels = [T('Без домов'), T('1 дом'), T('2 дома'), T('3 дома'), T('4 дома'), T('Отель')];
      rows = c.rent.map(function (r, i) {
        return '<tr' + (pr && pr.houses === i ? ' class="is-now"' : '') + '><td>' + labels[i] + '</td><td>' + money(r) + '</td></tr>';
      }).join('');
      rows += ('<tr><td>' + T('Дом / отель') + '</td><td>') + money(c.house) + '</td></tr>';
      if (s.rules.double_rent) rows += ('<tr><td colspan="2" class="muted small">' + T('Вся группа без домов — рента ×2') + '</td></tr>');
    } else if (c.type === 'railroad') {
      rows = c.rent.map(function (r, i) { return '<tr><td>' + (themeLabels().rail ? esc(T(themeLabels().rail[i] || '')) : (i + 1) + T(' вокзал') + (i ? T('а') : '')) + '</td><td>' + money(r) + '</td></tr>'; }).join('');
    } else if (c.type === 'utility') {
      rows = ('<tr><td>' + esc(T(themeLabels().util_one || 'Одна компания')) + '</td><td>' + T('кубики ×') + ' ') + c.rent[0] + ('</td></tr><tr><td>' + T('Обе') + '</td><td>' + T('кубики ×') + ' ') + c.rent[1] + '</td></tr>';
    } else if (c.type === 'tax') {
      rows = ('<tr><td>' + T('Налог') + '</td><td>') + money(c.tax) + '</td></tr>';
    }
    if (c.price > 0) {
      rows += ('<tr><td>' + T('Залог') + '</td><td>') + money(Math.floor(c.price / 2)) + '</td></tr>';
    }
    var owner = pr ? s.players[pr.owner] : null;
    return '<div class="ms-deed"><div class="ms-deed__head" style="background:' + color + '"><span>' + esc(c.name) +
      (c.price ? ' · ' + money(c.price) : '') + '</span>' +
      (closable ? '<button type="button" class="ms-close ms-close--on-color" data-close-cell aria-label="' + T('Закрыть') + '" title="' + T('Закрыть') + '">×</button>' : '') + '</div><div class="ms-deed__body">' +
      '<div class="small muted">' + esc(typeLabel(c.type)) + (owner ? (' ' + T('· владелец:') + ' <b>') + esc(owner.name) + '</b>' : (c.price ? T(' · свободна') : '')) +
      (pr && pr.mortgaged ? (' · <span class="ms-pill ms-pill--red">' + T('заложена') + '</span>') : '') + '</div>' +
      (rows ? '<table>' + rows + '</table>' : '') + '</div></div>';
  }

  function propsLink(label) { return '<button type="button" class="ms-linkbtn" data-tab="props">' + label + '</button>'; }

  function btn(label, action, extra, cls) {
    return '<button type="button" class="ms-btn ' + (cls || '') + '" data-cmd="' + action + '"' +
      (extra ? " data-extra='" + esc(JSON.stringify(extra)) + "'" : '') + '>' + label + '</button>';
  }

  // Новые достижения за эту партию.
  function spriteIcon(name) {
    var m = document.querySelector('meta[name="ms-sprite"]');
    var url = (m && m.content) || '/assets/icons/sprite.svg';
    return '<svg class="ms-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="' + esc(url) + '#' + esc(String(name).replace(/[^a-z0-9_-]/g, '')) + '"></use></svg>';
  }

  // После партии: сколько осталось до своего клуба (или что клуб уже можно создать).
  function clubLine() {
    var c = S.snap && S.snap.club;
    if (!c) return '';
    if (c.left > 0 && !c.plus) {
      return '<p class="ms-club-line">' + T('Ещё {n} {w} — и клуб ваш', { n: c.left, w: TP(c.left, T('партия'), T('партии'), T('партий')) }) +
        ' <span class="muted small">' + T('Сыграно {a} из {b}', { a: c.played, b: c.need }) + '</span> <a class="small" href="/clubs">' + T('Клубы') + '</a></p>';
    }
    return '<p class="ms-club-line"><b>' + T('Можно создать свой клуб') + '</b> <a class="small" href="/clubs">' + T('Создать клуб') + '</a></p>';
  }
  function achievementsLine() {
    var list = (S.snap && S.snap.achievements) || [];
    if (!list.length) return '';
    return ('<div class="ms-ach-new"><span class="small muted">' + T('Новые достижения:') + '</span> ') + list.map(function (a) {
      return '<span class="ms-pill ms-pill--amber" title="' + esc(a.desc) + '">' + spriteIcon('ach-' + a.code) + ' ' + esc(a.title) + ' +' + a.xp + '</span>';
    }).join(' ') + (' <a class="small" href="/profile">' + T('все') + '</a></div>');
  }

  // Итог рейтинговой партии: «+24 → 1024» у себя, ссылка на таблицу.
  function ratingLine(s) {
    if (S.snap && S.snap.event) {
      return ('<p class="small"><span class="ms-pill ms-pill--amber">' + T('событие недели') + '</span> ') + esc(S.snap.event.title) + '</p>';
    }
    if (S.snap && S.snap.tournament) {
      return ('<p class="small"><span class="ms-pill ms-pill--amber">' + T('турнир') + '</span> ') + esc(S.snap.tournament.title) + (' · <a href="/tournaments">' + T('сетка турнира') + '</a></p>');
    }
    if (!S.snap || !S.snap.ranked) return '';
    var r = S.snap.rating || {};
    var mine = s.me >= 0 ? r[s.players[s.me].id] : null;
    if (!mine) return ('<p class="small"><span class="ms-pill ms-pill--indigo">' + T('рейтинговая') + '</span> <a href="/rating">' + T('Таблица лидеров') + '</a></p>');
    var d = mine.delta;
    return ('<p class="small">' + T('Рейтинг: <span class="ms-rating-delta') + ' ') + (d >= 0 ? 'is-up' : 'is-down') + '">' + (d >= 0 ? '+' : '−') + Math.abs(d) + '</span> → <b>' + mine.rating + ('</b> · <a href="/rating">' + T('лиги и лидеры') + '</a></p>');
  }

  // ------------------------------------------------------------------ подсказки новичку
  var NEWBIE = root.getAttribute('data-newbie') === '1';
  var TIPS = {
    roll: T('Бросьте кубики: фишка пройдёт столько клеток, сколько выпало. Дубль — ходите ещё раз.'),
    branch: T('Развилка! Выберите путь — у каждого своя клетка остановки. Наведите на кнопку, чтобы увидеть маршрут на поле.'),
    buy: T('Свободная улица: купите её или откажитесь — тогда она уйдёт на аукцион.'),
    auction: T('Аукцион: повышайте ставку или пасуйте. Улица достаётся последней ставке.'),
    act: T('Можно строить дома (нужна вся группа одного цвета) и закладывать улицы — кнопка «Имущество». Чтобы предложить обмен, нажмите на карточку игрока. Потом завершите ход.'),
    debt: T('Нужно заплатить, а денег не хватает: продайте дома или заложите улицы. Если нечем — банкротство.')
  };
  function coachOff() { try { return localStorage.getItem('ms_coach_off') === '1'; } catch (e) { return false; } }

  function coachHtml(s) {
    var advice = S.snap && S.snap.advice;
    if (!needsMe(s) || (!advice && !NEWBIE)) return '';
    if (s.phase === 'act' && s.auto_end) return ''; // ход завершится сам — подсказки не нужны
    if (coachOff()) return ('<p class="small"><button type="button" class="ms-linkbtn" data-coach="on">' + T('Показать подсказки') + '</button></p>');
    var tip = NEWBIE ? TIPS[s.phase] : null;
    if (!tip && !advice) return '';
    return '<div class="ms-coach" role="note">' +
      ('<button type="button" class="ms-close ms-coach__close" data-coach="off" aria-label="' + T('Скрыть подсказки') + '" title="' + T('Скрыть подсказки') + '">×</button>') +
      (tip ? ('<p class="small"><b>' + T('Как играть.') + '</b> ') + esc(tip) + '</p>' : '') +
      (advice ? ('<p class="small"><b>' + T('Совет.') + '</b> ') + esc(advice.text) + '</p>' : '') + '</div>';
  }

  // Подсветить кнопку, которую советует подсказка.
  function markAdvised() {
    var a = S.snap && S.snap.advice;
    if (!a || !a.action || coachOff()) return;
    els.action.querySelectorAll('[data-cmd="' + a.action + '"]').forEach(function (b) {
      if (a.to !== undefined) {
        var x = {};
        try { x = JSON.parse(b.getAttribute('data-extra') || '{}'); } catch (e) { /* без параметров */ }
        if (x.to !== a.to) return;
      }
      b.classList.add('is-advised');
    });
  }

  // Крупное повышение (больше чем на 50 сверх текущей ставки) просим подтвердить вторым нажатием.
  function bidBig(v, cur) { return v - cur > 50; }
  function bidLabel(v, cur) { return S.bidConfirm && bidBig(v, cur) ? T('Да, ставлю ') + money(v) : T('Ставка ') + money(v); }
  function bidHint(v, cur) {
    if (S.bidConfirm && bidBig(v, cur)) return T('Это на ') + money(v - cur) + T(' больше текущей. Нажмите ещё раз, чтобы подтвердить.');
    return T('Шаг — 10. Пас — выйти из торгов.');
  }
  function syncBid() {
    var inp = document.getElementById('ms-bid'), s = st();
    if (!inp || !s || !s.pending) return;
    var v = Number(inp.value) || 0, cur = s.pending.bid;
    S.bidDraft = v; S.bidConfirm = false;
    var go = document.querySelector('.ms-bid__go'), hint = document.getElementById('ms-bid-hint');
    if (go) { go.textContent = bidLabel(v, cur); go.classList.add('ms-btn--primary'); go.classList.remove('ms-btn--amber'); }
    if (hint) hint.textContent = bidHint(v, cur);
  }

  // ------------------------------------------------------------------ аукцион: попап для всех
  // Торги открываются у каждого игрока и зрителя сами, чтобы все видели ставки вживую.
  // Попап можно свернуть — вернуть его можно кнопкой в боковой панели; новый аукцион откроется снова.
  var AUC = { dlg: null, key: null, hidden: false, sig: null, quiet: false };

  function ensureAuctionDialog() {
    if (AUC.dlg) return AUC.dlg;
    var d = document.createElement('dialog');
    d.className = 'ms-dialog ms-pop ms-pop--auction';
    d.setAttribute('aria-labelledby', 'ms-auc-title');
    d.innerHTML = '<div class="ms-pop__head">' +
      '<h3 class="ms-pop__title" id="ms-auc-title" tabindex="-1"><span class="ms-auc__gavel" aria-hidden="true">⚖</span>' + T('Аукцион') + '</h3>' +
      '<span class="ms-auc__timer" role="timer">⏱ <b data-auc-left></b>' + T(' с') + '</span>' +
      '<button type="button" class="ms-close" data-auc-hide aria-label="' + T('Свернуть') + '" title="' + T('Свернуть') + '">×</button></div>' +
      '<div class="ms-pop__body ms-auc"></div>';
    root.appendChild(d);
    d.addEventListener('close', function () { if (!AUC.quiet) AUC.hidden = true; AUC.quiet = false; });
    AUC.dlg = d;
    return d;
  }

  function closeAuction() {
    if (AUC.dlg && AUC.dlg.open) { AUC.quiet = true; AUC.dlg.close(); }
  }

  function openAuction() {
    var d = ensureAuctionDialog();
    AUC.hidden = false;
    AUC.sig = null;
    var s = st();
    if (s && s.phase === 'auction') renderAuction(s);
    if (!d.open) { d.showModal(); d.querySelector('.ms-pop__title').focus(); }
  }

  /** Строка участника торгов: цвет фишки, имя, статус. */
  function auctionPeople(s, a) {
    return '<ul class="ms-auc__people">' + s.players.map(function (p, i) {
      if (p.out) return '';
      var lead = a.bidder === i, on = (a.active || []).indexOf(i) >= 0;
      var st0 = lead ? T('лидирует') : on ? T('в торгах') : T('пас');
      var cls = lead ? ' is-lead' : on ? '' : ' is-out';
      return '<li class="ms-auc__who' + cls + '"><i class="ms-auc__dot" style="background:' + playerColor(p) + '"></i>' +
        '<span class="ms-auc__name">' + esc(p.name) + (i === s.me ? ' <span class="muted">' + T('(вы)') + '</span>' : '') + '</span>' +
        '<span class="ms-auc__state">' + st0 + '</span></li>';
    }).join('') + '</ul>';
  }

  /** Все ставки текущего аукциона, свежие сверху. */
  function auctionBids() {
    var out = [];
    for (var i = S.logAll.length - 1; i >= 0 && out.length < 12; i--) {
      var l = S.logAll[i];
      if (l.k !== 'auction') { if (l.k === 'turn') break; continue; }
      if (/выставляется|уходит на аукцион/.test(l.f || l.m)) break;
      out.push('<li>' + esc(logText(l)) + '</li>');
    }
    return out.length ? '<ol class="ms-bids ms-auc__feed">' + out.join('') + '</ol>' : '<p class="muted small">' + T('Ставок пока нет. Стартовая цена — ') + money(10) + '.</p>';
  }

  function auctionControls(s, a) {
    var me = s.me, p = me >= 0 ? s.players[me] : null;
    if (!p) return '<p class="muted small ms-auc__note">' + T('Вы зритель — следите за ставками.') + '</p>';
    if (p.out) return '<p class="muted small ms-auc__note">' + T('Вы выбыли — можно следить за торгами.') + '</p>';
    if (!can('bid')) return '<p class="muted small ms-auc__note">' + T('Вы вышли из торгов. Улица достанется последней ставке.') + '</p>';
    var min = Math.max(10, a.bid + 10);
    // Ставка — осознанно: по умолчанию минимальный шаг, «−/+» по 10, крупное повышение — со вторым нажатием.
    if (S.bidFor !== a.bid) { S.bidFor = a.bid; S.bidDraft = null; S.bidConfirm = false; }
    var val = Math.min(Math.max(min, S.bidDraft || min), p.cash);
    var lead = a.bidder === me;
    var out = lead ? '<p class="small ms-auc__note ms-auc__note--lead">' + T('Ваша ставка лидирует. Ждём остальных.') + '</p>' : '';
    if (min > p.cash) {
      out += '<p class="muted small ms-auc__note">' + T('Денег на следующую ставку не хватает.') + ' ' + T('На руках') + ' ' + money(p.cash) + '.</p>';
    } else {
      out += '<div class="ms-auc__ctrl"><div class="ms-bid">' +
        ('<button type="button" class="ms-btn ms-bid__step" data-bid-step="-10" aria-label="' + T('Меньше на 10') + '">−</button>') +
        '<input type="number" id="ms-bid" inputmode="numeric" step="10" min="' + min + '" max="' + p.cash + '" value="' + val + '" aria-label="' + T('Ваша ставка') + '">' +
        ('<button type="button" class="ms-btn ms-bid__step" data-bid-step="10" aria-label="' + T('Больше на 10') + '">+</button>') + '</div>' +
        '<button type="button" class="ms-btn ' + (S.bidConfirm ? 'ms-btn--amber' : 'ms-btn--primary') + ' ms-bid__go" data-cmd="bid-custom">' + bidLabel(val, a.bid) + '</button>' +
        '<p class="muted small ms-bid__hint" id="ms-bid-hint">' + bidHint(val, a.bid) + ' ' + T('На руках') + ' ' + money(p.cash) + '.</p></div>';
    }
    if (can('pass')) out += btn(T('Пас'), 'pass', null, 'ms-btn--big ms-auc__pass');
    return out;
  }

  function renderAuction(s) {
    if (s.phase !== 'auction' || !s.pending) { AUC.key = null; AUC.sig = null; closeAuction(); return; }
    var a = s.pending;
    var key = s.roll_no + ':' + s.turn + ':' + a.pos;
    if (AUC.key !== key) { AUC.key = key; AUC.hidden = false; AUC.sig = null; }
    var d = ensureAuctionDialog();
    var feed = auctionBids();
    var me = s.me >= 0 ? s.players[s.me] : null;
    // Перерисовываем только когда торги изменились, чтобы не сбивать ввод ставки.
    var sig = [a.bid, a.bidder, (a.active || []).join(','), me ? me.cash : '', (s.actions || []).join(','), feed].join('|');
    if (sig !== AUC.sig) {
      AUC.sig = sig;
      var lead = a.bidder !== null && a.bidder !== undefined ? s.players[a.bidder] : null;
      d.querySelector('.ms-auc').innerHTML =
        '<div class="ms-auc__deed">' + deedHtml(a.pos) + '</div>' +
        '<div class="ms-auc__now" aria-live="polite">' +
          '<span class="ms-auc__lot">«' + esc(cellOf(a.pos).name) + '» · ' + T('цена') + ' ' + money(cellOf(a.pos).price || 0) + '</span>' +
          '<span class="ms-auc__label">' + T('Текущая ставка') + '</span>' +
          '<b class="ms-auc__bid">' + (lead ? money(a.bid) : '—') + '</b>' +
          '<span class="ms-auc__leader">' + (lead ? '<i class="ms-auc__dot" style="background:' + playerColor(lead) + '"></i>' + esc(lead.name) + (a.bidder === s.me ? ' ' + T('(вы)') : '') : T('ставок пока нет')) + '</span>' +
          auctionPeople(s, a) +
        '</div>' +
        '<section class="ms-auc__log"><h4>' + T('Ход торгов') + '</h4>' + feed + '</section>' +
        '<section class="ms-auc__act">' + auctionControls(s, a) + '</section>';
    }
    // Фокус — на заголовок, а не на кнопку: случайный Enter не должен ставить или сворачивать.
    if (!AUC.hidden && !d.open) { d.showModal(); d.querySelector('.ms-pop__title').focus(); }
  }

  function renderAction(s) {
    var me = s.me;
    var p = me >= 0 ? s.players[me] : null;
    var turnP = s.players[s.turn];
    var out = '';
    if (s.phase === 'finished') {
      var w = s.winner !== null && s.winner !== undefined ? s.players[s.winner] : null;
      var mine = me >= 0 && w && (s.winner === me || (w.team != null && p && w.team === p.team));
      var pose = mine ? 'win' : (me >= 0 ? 'bankrupt' : '');
      out = (pose ? '<img class="ms-mascot ms-mascot--end" src="/assets/mascot/mishka-' + pose + '.svg" alt="" width="120" height="131">' : '') +
        '<div class="ms-action__title">' + (w ? T('Победил ') + esc(w.name) : T('Партия окончена')) + '</div>' +
        ratingLine(s) + achievementsLine() + clubLine() +
        ('<p class="muted small">' + T('Перед партией сервер показал отпечаток секрета, из которого считались все броски. Теперь секрет раскрыт — проверьте, что кубики никто не подкручивал.') + '</p>') +
        ('<div class="ms-action__stack"><a class="ms-btn ms-btn--primary" href="/game/new">' + T('Новая партия') + '</a>') +
        (s.history ? ('<button type="button" class="ms-btn" data-summary>' + T('Итоги партии') + '</button>') : '') +
        ('<button type="button" class="ms-btn" data-dice-check>' + T('Проверить кубики') + '</button>') +
        (s.me >= 0 && s.players.some(function (q, i) { return i !== s.me && !q.bot; }) ? ('<button type="button" class="ms-btn ms-btn--ghost" data-befriend>' + T('Соперников в друзья') + '</button>') : '') + '</div>' +
        '<p class="small" id="ms-dice-out" role="status">' + (S.diceOut || '') + '</p>';
    } else if (!p) {
      out = ('<div class="ms-action__title">' + T('Вы зритель') + '</div><p class="muted">' + T('Ходит') + ' ') + esc(turnP.name) + ('.</p><a class="ms-btn ms-btn--sm" href="/watch">' + T('Другие партии') + '</a>');
    } else if (p.out) {
      out = ('<div class="ms-action__title">' + T('Вы выбыли') + '</div><p class="muted">' + T('Можно досмотреть партию.') + '</p>');
    } else if (s.phase === 'auction') {
      // Сами торги — в попапе для всех (renderAuction), здесь — сводка и кнопка вернуть попап.
      var a = s.pending;
      var bidder = a.bidder !== null && a.bidder !== undefined ? s.players[a.bidder].name : T('нет');
      out = ('<div class="ms-action__title">' + T('Аукцион') + '</div>') +
        '<p class="small">«' + esc(cellOf(a.pos).name) + '» · ' + T('Ставка:') + ' <b>' + money(a.bid) + ('</b> ' + T('· лидирует:') + ' <b>') + esc(bidder) + '</b></p>' +
        '<button type="button" class="ms-btn ' + (can('bid') ? 'ms-btn--primary' : '') + ' ms-btn--big" data-auc-open>' + (can('bid') ? T('Открыть торги') : T('Следить за торгами')) + '</button>';
    } else if (s.phase === 'debt') {
      var d = s.pending;
      var debtor = s.players[d.debtor];
      if (d.debtor === me) {
        out = ('<div class="ms-action__title">' + T('Нужно заплатить') + ' ') + money(d.amount) + '</div>' +
          '<p class="small">' + esc(d.reason) + T('. На руках ') + money(p.cash) + (T('. Продайте дома или заложите имущество:') + ' ' + propsLink(T('открыть «Имущество»')) + '</p>') +
          (can('pay_debt') ? btn(T('Заплатить ') + money(d.amount), 'pay_debt', null, 'ms-btn--amber ms-btn--big') : '') +
          btn(T('Объявить банкротство'), 'bankrupt', null, 'ms-btn--danger');
      } else {
        out = '<div class="ms-action__title">' + esc(debtor.name) + (' ' + T('ищет деньги') + '</div><p class="muted small">' + T('Долг') + ' ') + money(d.amount) + ' (' + esc(d.reason) + ').</p>';
      }
    } else if (s.turn === me) {
      if (s.phase === 'roll') {
        out = '<div class="ms-action__title">' + (p.jail > 0 ? esc(T(themeLabels().you_jail || 'Вы в тюрьме')) : T('Ваш ход')) + '</div>' +
          (p.jail > 0 ? ('<p class="small">' + T('Выбросьте дубль, заплатите залог или используйте карту. Попытка') + ' ') + p.jail + (' ' + T('из 3.') + '</p>') : '') +
          btn(p.jail > 0 ? T('Бросить на дубль') : T('Бросить кубики'), 'roll', null, 'ms-btn--amber ms-btn--big') +
          '<div class="ms-action__row">' +
          (can('pay_bail') ? btn(T('Залог 50'), 'pay_bail') : '') +
          (can('use_jail_card') ? btn(T('Освобождение'), 'use_jail_card') : '') + '</div>' +
          (buildable(s, me).length ? ('<p class="muted small">' + T('До броска можно строить:') + ' ' + propsLink(T('открыть «Имущество»')) + '</p>') : '');
      } else if (s.phase === 'branch') {
        var steps = s.pending.steps;
        out = ('<div class="ms-action__title">' + T('Развилка: куда идём?') + '</div>') +
          ('<p class="small muted">' + T('Осталось шагов:') + ' ') + steps + (T('. Без выбора — по первому маршруту.') + '</p><div class="ms-routes">') +
          (s.pending.options || []).map(function (o, i) {
            var land = cellOf(o.land);
            var pr = s.props[o.land];
            var info = land.price ? (pr ? (pr.owner === me ? T('ваша') : T('владелец ') + esc(s.players[pr.owner].name)) : T('свободна, ') + money(land.price))
              : (land.type === 'tax' ? T('налог ') + money(land.tax) : esc(typeLabel(land.type)));
            return '<button type="button" class="ms-route' + (i === 0 ? ' is-default' : '') + '" data-cmd="choose_path" data-extra=\'{"to":' + o.to + '}\' data-route="' + i + '">' +
              '<span class="ms-route__dir">' + (DIR[o.dir] || '↑') + '</span><span><span class="small muted">' + (DIR_TEXT[o.dir] || '') + T(' · через «') + esc(cellOf(o.to).name) + '»</span><br>' +
              '<span class="ms-route__land">→ ' + esc(land.name) + '</span> <span class="small muted">' + info + '</span></span></button>';
          }).join('') + '</div>';
      } else if (s.phase === 'buy') {
        var c = cellOf(s.pending.pos);
        out = ('<div class="ms-action__title">' + T('Купить?') + '</div>') + deedHtml(s.pending.pos) +
          '<div class="ms-action__row">' +
          (can('buy') ? btn(T('Купить за ') + money(c.price), 'buy', null, 'ms-btn--primary') : ('<span class="ms-error">' + T('Не хватает денег') + '</span>')) +
          btn(s.rules.auction ? T('На аукцион') : T('Отказаться'), 'decline') + '</div>';
      } else if (s.phase === 'act') {
        var again = s.pending && s.pending.double && p.jail === 0;
        if (s.auto_end) {
          // Решать нечего — ход завершится сам после короткой паузы.
          out = '<div class="ms-action__title">' + (again ? T('Дубль! Ещё бросок') : T('Ход сделан')) + '</div>' +
            ('<p class="muted small">' + (again ? T('Бросок станет доступен через') : T('Ход перейдёт дальше через')) + ' <b><span data-autoend-left>') + autoEndLeft(s) + ('</span>' + T(' с') + '</b>.</p>') +
            btn(again ? T('Бросить ещё раз') : T('Завершить сейчас'), 'end_turn', null, (again ? 'ms-btn--amber' : 'ms-btn--primary') + ' ms-btn--big') +
            (can('hold') ? '<div class="ms-action__row">' + btn(T('Не спешить — хочу поторговаться'), 'hold', null, 'ms-btn--sm ms-btn--ghost') + '</div>' : '');
        } else {
          out = '<div class="ms-action__title">' + (again ? T('Дубль! Ещё бросок') : T('Действия')) + '</div>' +
            ('<p class="muted small">' + (buildable(s, me).length ? T('Можно строить:') + ' ' + propsLink(T('открыть «Имущество»')) + T('. Потом завершите ход.') : T('Стройте, закладывайте, предлагайте обмен. Потом завершите ход.')) + '</p>') +
            btn(again ? T('Бросить ещё раз') : T('Завершить ход'), 'end_turn', null, (again ? 'ms-btn--amber' : 'ms-btn--primary') + ' ms-btn--big');
        }
      } else {
        out = ('<div class="ms-action__title">' + T('Ход…') + '</div>');
      }
    } else {
      out = ('<div class="ms-action__title">' + T('Ходит') + ' ') + esc(turnP.name) + '</div><p class="muted small">' +
        (s.phase === 'branch' ? T('Выбирает путь на развилке.') : s.phase === 'buy' ? T('Решает, покупать ли «') + esc(cellOf(s.pending.pos).name) + '».' : T('Ждём хода.')) + '</p>';
    }
    // «Кредит»: займ и погашение доступны в свой ход и в долгах.
    if (s.me >= 0 && (can('loan') || can('repay'))) {
      out += '<div class="ms-action__row">' +
        (can('loan') ? btn(T('Займ +') + money(500), 'loan', null, 'ms-btn--sm') : '') +
        (can('repay') ? btn(T('Погасить ') + money(Math.min(p.loan || 0, p.cash)), 'repay', { amount: Math.min(p.loan || 0, p.cash) }, 'ms-btn--sm') : '') +
        (p.loan ? ('<span class="small muted">' + T('долг банку') + ' ') + money(p.loan) + '</span>' : '') + '</div>';
    }
    if (s.phase === 'auction' && (!p || p.out)) out += '<button type="button" class="ms-btn" data-auc-open>' + T('Следить за торгами') + '</button>';
    out = drawnCardHtml(s) + out + incomingHtml(s) + coachHtml(s);
    els.action.innerHTML = out;
    markAdvised();
    var routes = els.action.querySelectorAll('[data-route]');
    routes.forEach(function (r) {
      r.addEventListener('mouseenter', function () { S.hoverRoute = Number(r.getAttribute('data-route')); renderHighlights(); });
      r.addEventListener('mouseleave', function () { S.hoverRoute = null; renderHighlights(); });
    });
  }

  function buildable(s, me) {
    if (s.rules.build === false) return [];
    return propsOf(s, me).filter(function (pos) {
      var c = cellOf(pos);
      var pr = s.props[pos];
      return c.type === 'property' && !pr.mortgaged && pr.houses < 5 && ownsGroup(s, me, c.group);
    });
  }

  /** Подсветка маршрутов развилки с номерами шагов. */
  function routePath(s, opt) {
    var path = [opt.to];
    var pos = opt.to;
    for (var i = 1; i < s.pending.steps; i++) {
      var outs = s.board.links[pos] || [];
      pos = outs[0];
      if (pos === undefined) break;
      path.push(pos);
    }
    return path;
  }

  function renderHighlights() {
    var s = st();
    if (!s) return;
    var list = [];
    if (s.phase === 'branch' && s.pending && s.pending.options) {
      s.pending.options.forEach(function (o, i) {
        if (S.hoverRoute !== null && S.hoverRoute !== i) return;
        var path = routePath(s, o);
        path.forEach(function (pos, k) {
          list.push({ pos: pos, label: k + 1, cls: k === path.length - 1 ? 'is-target' : (i === 0 ? 'is-hl' : 'is-hl-alt') });
        });
      });
    } else if ((s.phase === 'buy' || s.phase === 'auction') && s.pending) {
      list.push({ pos: s.pending.pos, cls: 'is-target' });
    }
    if (S.selected !== null) list.push({ pos: S.selected, cls: 'is-selected' });
    board.highlight(list);
  }

  function onCellClick(pos) {
    var s = st();
    if (!s) return;
    if (s.phase === 'branch' && s.turn === s.me && s.pending && s.pending.options) {
      var opt = s.pending.options.filter(function (o) { return o.to === pos || routePath(s, o).indexOf(pos) >= 0; });
      if (opt.length === 1) {
        send('choose_path', { to: opt[0].to });
        return;
      }
    }
    S.selected = S.selected === pos ? null : pos;
    renderCellInfo();
    renderHighlights();
  }

  function propButtons(s, pos) {
    var me = s.me;
    var pr = s.props[pos];
    if (!pr || pr.owner !== me || s.players[me].out || s.phase === 'finished') return '';
    var c = cellOf(pos);
    var b = [];
    if (s.rules.build !== false && c.type === 'property' && !pr.mortgaged && pr.houses < 5 && ownsGroup(s, me, c.group) && s.turn === me && (s.phase === 'roll' || s.phase === 'act')) {
      b.push(btn((pr.houses === 4 ? T('Отель') : T('Дом')) + ' −' + money(c.house), 'build', { pos: pos }, 'ms-btn--sm'));
    }
    if (pr.houses > 0) b.push(btn(T('Продать дом +') + money(Math.floor(c.house / 2)), 'sell_house', { pos: pos }, 'ms-btn--sm'));
    if (!pr.mortgaged && pr.houses === 0) b.push(btn(T('Заложить +') + money(Math.floor(c.price / 2)), 'mortgage', { pos: pos }, 'ms-btn--sm'));
    if (pr.mortgaged) b.push(btn(T('Выкупить −') + money(unmortgageCost(c.price)), 'unmortgage', { pos: pos }, 'ms-btn--sm'));
    return b.join('');
  }

  function renderCellInfo() {
    var s = st();
    if (!s || S.selected === null || !s.board.cells[S.selected]) {
      els.cellinfo.innerHTML = '';
      els.cellinfo.classList.add('hidden');
      return;
    }
    var pos = S.selected;
    var pr = s.props[pos];
    var html = deedHtml(pos, true) + cellHelpHtml(s, pos) + '<div class="ms-action__row" style="margin-top:8px">' + propButtons(s, pos);
    if (pr && s.me >= 0 && pr.owner !== s.me && !s.players[s.me].out && s.phase !== 'finished') {
      html += '<button type="button" class="ms-btn ms-btn--sm" data-trade-for="' + pos + (T('">Предложить обмен') + '</button>');
    }
    html += '</div>';
    els.cellinfo.innerHTML = html;
    els.cellinfo.classList.remove('hidden');
  }

  // ------------------------------------------------------------------ попапы: имущество, сделки, чат, правила

  var MODAL_TITLE = { props: T('Моё имущество'), trades: T('Сделки'), chat: T('Чат'), rules: T('Правила партии'), log: T('Журнал партии') };
  var dlg = null;

  function ensureDialog() {
    if (dlg) return dlg;
    dlg = document.createElement('dialog');
    dlg.className = 'ms-dialog ms-pop';
    dlg.innerHTML = '<div class="ms-pop__head">' +
      '<button type="button" class="ms-pop__back" data-pop-back hidden aria-label="' + T('Назад') + '" title="' + T('Назад') + '">‹</button>' +
      '<h3 class="ms-pop__title"></h3>' +
      '<button type="button" class="ms-close" data-pop-close aria-label="' + T('Закрыть') + '" title="' + T('Закрыть') + '">×</button></div>' +
      '<div class="ms-pop__body"></div>';
    root.appendChild(dlg);
    dlg.addEventListener('close', function () { S.modal = null; S.tab = null; els.panel = null; renderTabs(); });
    dlg.addEventListener('click', function (ev) { if (ev.target === dlg) dlg.close(); }); // клик по затемнению
    return dlg;
  }

  function openModal(kind, opts) {
    var d = ensureDialog();
    S.modal = Object.assign({ kind: kind }, opts || {});
    S.tab = kind;
    els.panel = d.querySelector('.ms-pop__body');
    els.panel.innerHTML = '';
    d.className = 'ms-dialog ms-pop ms-pop--' + kind;
    renderModal(true);
    if (!d.open) d.showModal();
    renderTabs();
  }

  function closeModal() { if (dlg && dlg.open) dlg.close(); }

  function setModalHead(title, back) {
    dlg.querySelector('.ms-pop__title').innerHTML = title;
    dlg.querySelector('[data-pop-back]').hidden = !back;
  }

  function renderModal(force) {
    if (!S.modal || !dlg) { renderTabs(); return; }
    var s = st();
    var m = S.modal;
    if (m.kind === 'chat') { setModalHead(esc(MODAL_TITLE.chat)); renderChat(); return; }
    if (!s) {
      setModalHead(esc(MODAL_TITLE[m.kind] || ''));
      els.panel.innerHTML = '<p class="muted">' + T('Станет доступно после старта партии.') + '</p>';
      return;
    }
    // Форму обмена не перерисовываем на каждом опросе, чтобы не сбивать ввод.
    if (m.kind === 'trade') { if (force) renderDeal(s); return; }
    if (m.kind === 'player') renderPlayerSheet(s, m.pi);
    else if (m.kind === 'props') renderPlayerSheet(s, s.me);
    else if (m.kind === 'trades') renderTrades(s);
    else if (m.kind === 'rules') renderRules(s);
    else if (m.kind === 'log') renderJournal(s);
    renderTabs();
  }

  function renderTabs() {
    els.tabs.querySelectorAll('[data-tab]').forEach(function (b) {
      var t = b.getAttribute('data-tab');
      b.classList.toggle('is-active', t === S.tab);
      var dot = b.querySelector('.ms-dot');
      var need = (t === 'chat' && S.unreadChat && S.tab !== 'chat') || (t === 'trades' && hasIncomingTrade());
      if (need && !dot) b.appendChild(h('<span class="ms-dot"></span>'));
      if (!need && dot) dot.remove();
    });
  }

  function hasIncomingTrade() {
    var s = st();
    if (!s) return false;
    return B.entries(s.trades).some(function (e) { return e[1].status === 'open' && e[1].to === s.me; });
  }

  function cellColor(c) { return c.type === 'property' ? B.GROUP_COLORS[(c.group || 0) % B.GROUP_COLORS.length] : 'var(--ms-teal)'; }
  function byGroup(a, b) {
    var ca = cellOf(a); var cb = cellOf(b);
    var ga = ca.type === 'property' ? ca.group : 99, gb = cb.type === 'property' ? cb.group : 99;
    return (ga - gb) || (a - b);
  }
  function canTradeWith(s, pi) {
    return s.me >= 0 && pi !== s.me && s.players[pi] && !s.players[s.me].out && !s.players[pi].out && s.phase !== 'finished';
  }

  /** Имущество игрока. У себя — с кнопками «дом / заложить / выкупить», у других — просмотр и обмен. */
  function renderPlayerSheet(s, pi) {
    var p = s.players[pi];
    if (!p) { closeModal(); return; }
    var mine = pi === s.me;
    setModalHead('<span class="ms-pop__dot" style="background:' + playerColor(p) + '"></span>' + esc(mine ? T('Моё имущество') : p.name));
    var list = propsOf(s, pi).sort(byGroup);
    var stats = '<div class="ms-sheet__stats">' +
      '<div><span>' + T('Наличные') + '</span><b>' + money(p.cash) + '</b></div>' +
      '<div><span>' + T('Капитал') + '</span><b>' + money(p.worth) + '</b></div>' +
      '<div><span>' + T('Владений') + '</span><b>' + list.length + '</b></div></div>';
    var body = list.length ? '<div class="ms-sheet__list">' + list.map(function (pos) {
      var c = cellOf(pos);
      var pr = s.props[pos];
      var tag = pr.mortgaged ? (' <span class="ms-pill ms-pill--red">' + T('залог') + '</span>') : (pr.houses === 5 ? (' <span class="ms-pill">' + T('отель') + '</span>') : (pr.houses ? (' <span class="ms-pill">' + T('домов:') + ' ') + pr.houses + '</span>' : ''));
      var full = c.type === 'property' && ownsGroup(s, pi, c.group) ? (' <span class="ms-pill ms-pill--indigo">' + T('вся группа') + '</span>') : '';
      return '<div class="ms-prop"><span class="ms-prop__bar" style="background:' + cellColor(c) + '"></span>' +
        '<span><span class="ms-prop__name">' + esc(c.name) + '</span>' + tag + full +
        '<span class="ms-prop__sub">' + esc(typeLabel(c.type)) + (c.price ? ' · ' + money(c.price) : '') + '</span></span>' +
        '<span class="ms-prop__acts">' + (mine ? propButtons(s, pos) : '') + '</span></div>';
    }).join('') + '</div>' : '<p class="muted">' + (mine ? T('Пока ничего нет. Покупайте улицы, вокзалы и компании — соберите цветовую группу, чтобы строить дома.') : T('Пока ничего не куплено.')) + '</p>';
    var acts = [];
    if (canTradeWith(s, pi)) acts.push('<button type="button" class="ms-btn ms-btn--primary" data-trade-with="' + pi + '">' + T('Предложить обмен') + '</button>');
    if (p.team != null && s.me >= 0 && !mine && !p.out && !s.players[s.me].out && s.players[s.me].team === p.team && s.phase !== 'finished') {
      [100, 300].forEach(function (a) {
        if (s.players[s.me].cash >= a) acts.push(btn(T('Передать ') + money(a), 'gift', { to: p.id, amount: a }));
      });
    }
    var report = !mine && s.me >= 0 && !p.bot ? '<button type="button" class="ms-linkbtn ms-sheet__report" data-report="' + p.id + '">' + T('Пожаловаться на игрока') + '</button>' : '';
    els.panel.innerHTML = stats + body + (acts.length ? '<div class="ms-action__row ms-sheet__acts">' + acts.join('') + '</div>' : '') + report;
  }

  function tradeSide(s, list, cash) {
    var items = list.map(function (pos) {
      var c = cellOf(pos);
      return '<li><i style="background:' + cellColor(c) + '"></i>' + esc(c.name) + '</li>';
    });
    if (cash) items.push('<li class="ms-tcard__cash">' + money(cash) + '</li>');
    return items.length ? '<ul>' + items.join('') + '</ul>' : '<p class="muted small">' + T('ничего') + '</p>';
  }

  /** Карточка сделки: две колонки «отдаёт / получает» с точки зрения того, кто смотрит. */
  function tradeCard(s, id, t) {
    var me = s.me;
    var STATUS = { open: T('ожидает'), accepted: T('принята'), declined: T('отклонена'), cancelled: T('отменена'), failed: T('не состоялась') };
    var from = s.players[t.from], to = s.players[t.to];
    var head, left, right, lt, rt;
    if (t.to === me) {
      head = '<b>' + esc(from.name) + '</b> ' + T('предлагает вам обмен');
      lt = T('Вы получаете'); left = tradeSide(s, t.give, t.give_cash);
      rt = T('Вы отдаёте'); right = tradeSide(s, t.get, t.get_cash);
    } else if (t.from === me) {
      head = T('Вы предлагаете') + ' <b>' + esc(to.name) + '</b>';
      lt = T('Вы отдаёте'); left = tradeSide(s, t.give, t.give_cash);
      rt = T('Вы получаете'); right = tradeSide(s, t.get, t.get_cash);
    } else {
      head = '<b>' + esc(from.name) + '</b> ⇄ <b>' + esc(to.name) + '</b>';
      lt = esc(from.name) + ' ' + T('отдаёт'); left = tradeSide(s, t.give, t.give_cash);
      rt = esc(to.name) + ' ' + T('отдаёт'); right = tradeSide(s, t.get, t.get_cash);
    }
    var acts = '';
    if (t.status === 'open' && t.to === me) acts = btn(T('Принять'), 'trade_accept', { id: id }, 'ms-btn--sm ms-btn--primary') + btn(T('Отклонить'), 'trade_decline', { id: id }, 'ms-btn--sm');
    if (t.status === 'open' && t.from === me) acts = btn(T('Отозвать'), 'trade_cancel', { id: id }, 'ms-btn--sm');
    return '<div class="ms-tcard is-' + esc(t.status) + (t.status === 'open' && t.to === me ? ' is-incoming' : '') + '">' +
      '<div class="ms-tcard__head"><span>' + head + '</span><span class="ms-pill">' + (STATUS[t.status] || esc(t.status)) + '</span></div>' +
      '<div class="ms-tcard__cols"><div><div class="ms-tcard__label">' + lt + '</div>' + left + '</div>' +
      '<div><div class="ms-tcard__label">' + rt + '</div>' + right + '</div></div>' +
      (acts ? '<div class="ms-action__row">' + acts + '</div>' : '') + '</div>';
  }

  /** «Сделки»: шаг 1 — выбрать игрока; ниже — входящие и история. */
  function renderTrades(s) {
    setModalHead(esc(T('Сделки')));
    var me = s.me;
    var pick = '';
    var partners = s.players.map(function (p, i) { return i; }).filter(function (i) { return canTradeWith(s, i); });
    if (partners.length) {
      pick = '<section class="ms-pick"><h4>' + T('Новый обмен: с кем?') + '</h4><div class="ms-pick__list">' + partners.map(function (i) {
        var p = s.players[i];
        return '<button type="button" class="ms-pick__btn" data-trade-with="' + i + '"><span class="ms-player__dot" style="background:' + playerColor(p) + '"></span>' +
          '<span class="ms-pick__name">' + esc(p.name) + '</span><span class="ms-pick__meta">' + money(p.cash) + ' · ' + propsOf(s, i).length + ' ' + T('влад.') + '</span></button>';
      }).join('') + '</div><p class="muted small">' + T('Или нажмите на карточку игрока слева.') + '</p></section>';
    }
    var all = B.entries(s.trades).reverse();
    var inc = all.filter(function (e) { return e[1].status === 'open' && e[1].to === me; });
    var rest = all.filter(function (e) { return !(e[1].status === 'open' && e[1].to === me); });
    var list = inc.concat(rest).map(function (e) { return tradeCard(s, e[0], e[1]); }).join('');
    els.panel.innerHTML = pick + '<section class="ms-tlist"><h4>' + T('Предложения') + '</h4>' + (list || ('<p class="muted small">' + T('Сделок пока не было.') + '</p>')) + '</section>';
  }

  // ---- шаг 2: собрать предложение

  function startDeal(pi, wantPos) {
    S.trade = { to: pi, give: {}, get: {}, give_cash: 0, get_cash: 0 };
    if (wantPos !== undefined) S.trade.get[wantPos] = true;
    openModal('trade');
  }

  function picked(side) {
    return Object.keys(S.trade[side]).filter(function (k) { return S.trade[side][k]; }).map(Number);
  }

  function dealColumn(s, side, owner, title, cashId) {
    var cash = side === 'give' ? S.trade.give_cash : S.trade.get_cash;
    var max = s.players[owner].cash;
    var items = propsOf(s, owner).sort(byGroup).map(function (pos) {
      var c = cellOf(pos);
      var pr = s.props[pos];
      var ok = c.type !== 'property' || groupCells(s, c.group).every(function (g) { return !s.props[g] || s.props[g].houses === 0; });
      var note = ok ? esc(typeLabel(c.type)) + (pr.mortgaged ? ' · ' + T('заложена') : '') : T('в группе есть дома');
      return '<label class="ms-deal__item' + (ok ? '' : ' is-off') + '"><input type="checkbox" data-trade-side="' + side + '" value="' + pos + '"' +
        (S.trade[side][pos] && ok ? ' checked' : '') + (ok ? '' : ' disabled') + '>' +
        '<span class="ms-deal__bar" style="background:' + cellColor(c) + '"></span>' +
        '<span class="ms-deal__name">' + esc(c.name) + '<small>' + note + '</small></span>' +
        '<span class="ms-deal__price">' + (c.price ? money(c.price) : '') + '</span></label>';
    }).join('');
    return '<section class="ms-deal__col ms-deal__col--' + side + '"><h4>' + title + '</h4>' +
      '<div class="ms-deal__list">' + (items || ('<p class="muted small">' + T('Нет имущества') + '</p>')) + '</div>' +
      '<label class="ms-deal__cash"><span>' + T('Деньги') + '</span><input type="number" inputmode="numeric" min="0" step="10" max="' + max + '" id="' + cashId + '" value="' + (cash || '') + '" placeholder="0">' +
      '<small class="muted">' + T('есть') + ' ' + money(max) + '</small></label></section>';
  }

  function renderDeal(s) {
    var pi = S.trade.to;
    var p = s.players[pi];
    if (!canTradeWith(s, pi)) { openModal('trades'); return; }
    setModalHead('<span class="ms-pop__dot" style="background:' + playerColor(p) + '"></span>' + T('Обмен с') + ' ' + esc(p.name), true);
    els.panel.innerHTML = '<div class="ms-deal">' +
      dealColumn(s, 'give', s.me, T('Вы отдаёте'), 'ms-trade-gc') +
      '<div class="ms-deal__swap" aria-hidden="true">⇄</div>' +
      dealColumn(s, 'get', pi, T('Вы получаете'), 'ms-trade-tc') + '</div>' +
      '<div class="ms-deal__sum" id="ms-deal-sum" aria-live="polite"></div>' +
      '<div class="ms-action__row"><button type="button" class="ms-btn ms-btn--primary ms-btn--big" data-cmd="trade-send" id="ms-deal-send">' + T('Предложить обмен') + '</button></div>' +
      '<p class="muted small">' + (p.bot ? T('Бот ответит сразу: он сам оценивает выгоду.') : T('Обмен пройдёт, только если игрок согласится.')) + '</p>';
    renderDealSum(s);
  }

  function renderDealSum(s) {
    var box = document.getElementById('ms-deal-sum');
    if (!box) return;
    var me = s.me, pi = S.trade.to;
    var give = picked('give'), get = picked('get');
    var gc = Math.max(0, Math.floor(S.trade.give_cash || 0)), tc = Math.max(0, Math.floor(S.trade.get_cash || 0));
    var value = function (list) { return list.reduce(function (a, pos) { return a + (cellOf(pos).price || 0); }, 0); };
    var names = function (list, cash) {
      var out = list.map(function (pos) { return '«' + esc(cellOf(pos).name) + '»'; });
      if (cash) out.push(money(cash));
      return out.length ? out.join(', ') : '<span class="muted">' + T('ничего') + '</span>';
    };
    var diff = (value(get) + tc) - (value(give) + gc);
    // Чьи группы соберутся после обмена.
    var after = function (pos) {
      if (give.indexOf(pos) >= 0) return pi;
      if (get.indexOf(pos) >= 0) return me;
      return s.props[pos] ? s.props[pos].owner : null;
    };
    var notes = [];
    var groups = {};
    give.concat(get).forEach(function (pos) { var c = cellOf(pos); if (c.type === 'property') groups[c.group] = true; });
    Object.keys(groups).forEach(function (g) {
      g = Number(g);
      var cells = groupCells(s, g);
      var dot = '<i class="ms-deal__gdot" style="background:' + B.GROUP_COLORS[g % B.GROUP_COLORS.length] + '"></i>';
      if (cells.every(function (pos) { return after(pos) === me; }) && !ownsGroup(s, me, g)) notes.push('<li class="is-up">' + dot + T('Вы соберёте всю группу — можно строить дома') + '</li>');
      if (cells.every(function (pos) { return after(pos) === pi; }) && !ownsGroup(s, pi, g)) notes.push('<li class="is-down">' + dot + esc(s.players[pi].name) + ' ' + T('соберёт всю группу') + '</li>');
    });
    var empty = !give.length && !get.length && !gc && !tc;
    var errs = [];
    if (gc > s.players[me].cash) errs.push(T('У вас нет столько денег.'));
    if (tc > s.players[pi].cash) errs.push(esc(s.players[pi].name) + ' ' + T('не хватит денег.'));
    var bal = empty ? '' : '<div class="ms-deal__bal ' + (diff > 0 ? 'is-up' : diff < 0 ? 'is-down' : '') + '">' +
      (diff > 0 ? T('По ценам клеток вы в плюсе на') + ' ' + money(diff) : diff < 0 ? T('По ценам клеток вы отдаёте больше на') + ' ' + money(-diff) : T('По ценам клеток обмен равный')) + '</div>';
    box.innerHTML = empty ? '<p class="muted">' + T('Отметьте, что отдаёте и что хотите получить. Можно добавить деньги.') + '</p>' :
      '<div class="ms-deal__row"><span>' + T('Вы отдаёте') + '</span><b>' + names(give, gc) + '</b></div>' +
      '<div class="ms-deal__row"><span>' + T('Вы получаете') + '</span><b>' + names(get, tc) + '</b></div>' + bal +
      (notes.length ? '<ul class="ms-deal__notes">' + notes.join('') + '</ul>' : '') +
      (errs.length ? '<p class="ms-error small">' + errs.join(' ') + '</p>' : '');
    var sendBtn = document.getElementById('ms-deal-send');
    if (sendBtn) sendBtn.disabled = empty || errs.length > 0;
  }

  /** Входящие предложения — прямо в блоке хода, чтобы не искать их во вкладках. */
  function incomingHtml(s) {
    if (s.me < 0 || s.phase === 'finished') return '';
    return B.entries(s.trades).filter(function (e) { return e[1].status === 'open' && e[1].to === s.me; })
      .map(function (e) { return tradeCard(s, e[0], e[1]); }).join('');
  }

  /** Раздел правил о редких происшествиях: что бывает и как это проверить. */
  function incidentsRules(s) {
    var on = !!s.rules.incidents;
    var list = [
      ['🛸', T('НЛО украло корову'), T('с одной из улиц; владелец получает страховку 150.')],
      ['🌋', T('Землетрясение'), T('отели осыпаются до четырёх домов, страховая возвращает цену дома.')],
      ['🎉', T('Фестиваль'), T('на улицах одной группы до конца круга двойная аренда.')],
      ['🧸', T('Ярмарка Мишки'), T('каждый игрок получает 100.')],
      ['🏖️', T('Налоговые каникулы'), T('до конца круга налоги не берутся.')],
      ['💎', T('Клад'), T('случайный игрок получает 200.')],
      ['🔍', T('Налоговая проверка'), T('самый богатый по наличным платит банку 10%, не больше 300.')],
      ['🔌', T('Блэкаут'), T('до конца круга компании не берут плату.')],
      ['🌊', T('Наводнение'), T('до конца круга вокзалы и порты не берут плату.')]
    ];
    var seen = (s.incidents || []).map(function (x) { return T('круг') + ' ' + x.round; }).join(', ');
    return '<div class="ms-card small"><b>' + T('Редкие происшествия') + ': ' + (on ? T('включены') : T('выключены')) + '</b>' +
      '<p>' + T('Очень редко, в начале круга (с третьего), что-то случается на поле и вокруг него: шанс 1 из 80 за круг, не больше двух за партию — обычно раз в несколько партий. Что выпало и где, считается из того же секретного зерна, что и кубики, поэтому после партии это можно проверить.') + '</p>' +
      '<ul class="ms-incidents">' + list.map(function (x) { return '<li><span aria-hidden="true">' + x[0] + '</span> <b>' + x[1] + '</b> — ' + x[2] + '</li>'; }).join('') + '</ul>' +
      (seen ? '<div class="muted">' + T('В этой партии:') + ' ' + esc(seen) + '</div>' : '') + '</div>';
  }

  function renderRules(s) {
    setModalHead(esc(MODAL_TITLE.rules));
    var r = s.rules;
    var MODE_DESC = {
      classic: T('Классика: дома и отели, аукцион за отказ от покупки, двойная аренда за собранную группу.'),
      blitz: T('Блиц: у каждого на старте по две улицы, не больше ') + (r.max_rounds || 25) + T(' кругов, затем побеждает самый богатый.'),
      landlord: T('Рантье: строить нельзя; аренда — одна улица группы двойная, две — как с домом, вся группа — как с тремя домами.'),
      auction: T('Торги: всё продаётся только с аукциона.'),
      credit: T('Кредит: займы у банка по 500, всего до 1500; на каждом проходе «Старта» 10% долга уходит банку.'),
      nojail: T('Без тюрьмы: вместо тюрьмы штраф 100 и конец хода.'),
      speed: T('Скорость: третий кубик 1–3 добавляется к ходу.'),
      teams: T('Команды 2×2: союзнику аренду не платят, группы собираются на двоих, деньги можно передать союзнику. Побеждает команда.')
    };
    els.panel.innerHTML = '<div class="ms-card small">' +
      '<div><b>' + esc(MODE_DESC[r.mode || 'classic'] || '') + '</b></div>' +
      ('<div>' + T('Стартовый капитал:') + ' <b>') + money(r.start_cash) + '</b></div>' +
      ('<div>' + T('Боты:') + ' <b>') + ({ easy: T('лёгкие'), normal: T('обычные'), hard: T('сильные') }[r.bot_level || 'normal']) + '</b></div>' +
      ('<div>' + T('За проход «Старта»:') + ' <b>') + money(r.salary) + '</b></div>' +
      ('<div>' + T('Время на ход:') + ' <b>') + r.turn_seconds + (' ' + T('с') + '</b>' + T(', на развилку:') + ' <b>') + r.branch_seconds + (' ' + T('с') + '</b></div>') +
      ('<div>' + T('Длительность:') + ' <b>') + (r.duration_minutes ? r.duration_minutes + T(' мин, потом победа по капиталу') : T('до последнего игрока')) + '</b></div>' +
      ('<div>' + T('Аукцион при отказе:') + ' <b>') + (r.auction ? T('да') : T('нет')) + ('</b> ' + T('· Двойная рента за группу:') + ' <b>') + (r.double_rent ? T('да') : T('нет')) + '</b></div>' +
      ('<div>' + T('Три пропуска хода подряд — выбывание.') + '</div></div>') +
      incidentsRules(s) +
      ('<div class="ms-card small"><b>' + T('Честные кубики') + '</b><p>' + T('До первого броска сервер опубликовал отпечаток секретного зерна. Все броски выводятся из этого зерна. После партии зерно раскрывается: SHA-256 от зерна должен совпасть с отпечатком.') + '</p>') +
      ('<div class="muted">' + T('Отпечаток:') + '</div><div class="mono">') + esc(s.seed_hash) + '</div>' +
      (s.seed ? ('<div class="muted" style="margin-top:6px">' + T('Зерно (раскрыто):') + '</div><div class="mono">') + esc(s.seed) + '</div><div id="ms-verify" class="small"></div>' : '') + '</div>' +
      ('<div class="ms-card small"><b>' + T('Развилки') + '</b><p>' + T('Клетка со значком ⑂ — перекрёсток. Когда фишка проходит через него, вы выбираете путь: интерфейс заранее показывает номера шагов и клетку, где вы остановитесь. Если не выбрать — фишка пойдёт по первому маршруту.') + '</p></div>') +
      ('<div class="ms-card small"><b>' + T('Раскладка экрана') + '</b><div class="ms-layout ms-seg">' +
        [['solo', T('Поле и колонка справа')], ['focus', T('Без шапки сайта')], ['duo', T('Две колонки')]].map(function (o) {
          return '<button type="button" class="' + (layout() === o[0] ? 'is-active' : '') + '" data-layout="' + o[0] + '">' + o[1] + '</button>';
        }).join('') + '</div></div>') +
      ('<div class="ms-card small"><b>' + T('Горячие клавиши') + '</b><p>' + T('Пробел — главное действие, 1/2 — маршрут на развилке, Esc — снять выделение клетки.') + '</p></div>');
    if (s.seed && window.crypto && crypto.subtle) {
      crypto.subtle.digest('SHA-256', new TextEncoder().encode(s.seed)).then(function (buf) {
        var hex = Array.prototype.map.call(new Uint8Array(buf), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
        var v = document.getElementById('ms-verify');
        if (v) v.innerHTML = hex === s.seed_hash ? ('<span class="ms-ok">' + T('✓ Отпечаток совпадает') + '</span>') : ('<span class="ms-error">' + T('Отпечаток не совпал') + '</span>');
      });
    }
  }

  // ------------------------------------------------------------------ чат

  // Быстрые реакции: стикер Мишки всплывает над игроком на пару секунд; работают и при запрете чата.
  // На кнопках и в журнале чата — эмодзи: в 30 px они различаются лучше мордочек.
  function sticker(k, size) { return '<img class="ms-sticker" src="/assets/mascot/sticker-' + k + '.svg" alt="" width="' + size + '" height="' + size + '">'; }
  var REACTIONS = { like: '👍', clap: '👏', laugh: '😂', wow: '😮', oops: '😅', deal: '🤝', fire: '🔥', money: '💸' };
  S.pops = {};
  function popReaction(m) {
    if (!REACTIONS[m.text] || m.from == null) return;
    S.pops[m.from] = { e: sticker(m.text, 56), until: Date.now() + 2600 };
    var s = st();
    if (s) renderPlayers(s);
    setTimeout(function () { var s2 = st(); if (s2) renderPlayers(s2); }, 2700);
  }
  function renderReactBar(s) {
    var bar = document.getElementById('ms-react');
    if (!bar) return;
    var show = s && s.me >= 0 && !s.players[s.me].out && s.phase !== 'finished';
    bar.hidden = !show;
    if (show && !bar.firstChild) {
      bar.innerHTML = Object.keys(REACTIONS).map(function (k) {
        return '<button type="button" class="ms-react__btn" data-react="' + k + T('" aria-label="Реакция ') + REACTIONS[k] + '">' + REACTIONS[k] + '</button>';
      }).join('');
    }
  }

  function addChat(list) {
    var texts = 0;
    list.forEach(function (m) {
      if (m.id > S.chatId) S.chatId = m.id;
      S.chat.push(m);
      if (m.kind === 'react') { if (S.chatPrimed) popReaction(m); } else texts++;
    });
    if (S.chat.length > 200) S.chat = S.chat.slice(-200);
    if (S.tab !== 'chat' && texts > 0) S.unreadChat = true;
    if (S.tab === 'chat') renderChat(); else renderTabs();
  }

  function renderChat() {
    var box = els.panel.querySelector('.ms-chat');
    if (!box) {
      els.panel.innerHTML = '<div class="ms-chat" aria-live="polite"></div>' +
        ('<form class="ms-chat__form" id="ms-chat-form"><input type="text" maxlength="300" placeholder="' + T('Сообщение…') + '" id="ms-chat-input" autocomplete="off">') +
        '<button class="ms-btn ms-btn--primary" type="submit">→</button></form>';
      box = els.panel.querySelector('.ms-chat');
    }
    var atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 30;
    box.innerHTML = S.chat.length ? S.chat.map(function (m) {
      if (m.kind === 'react') return '<div class="ms-chat__msg muted small">' + esc(m.author || T('Игрок')) + ' ' + esc(REACTIONS[m.text] || '') + '</div>';
      return '<div class="ms-chat__msg' + (m.to ? ' ms-chat__msg--private' : '') + '"><b>' + esc(m.author || T('Игрок')) + ':</b> ' + esc(m.text) + '</div>';
    }).join('') : ('<p class="muted small">' + T('Сообщений пока нет. Мат фильтруется автоматически.') + '</p>');
    if (atBottom || !box.dataset.init) { box.scrollTop = box.scrollHeight; box.dataset.init = '1'; }
    S.unreadChat = false;
    renderTabs();
  }

  // ------------------------------------------------------------------ ожидание игроков

  function renderWaiting() {
    var snap = S.snap;
    var l = Object.assign({}, snap.lobby || {});
    l.bots = Math.max(0, Math.min(l.bots || 0, l.max_players - (l.players || []).length));
    if (l.board && S.boardKey !== 'lobby') {
      board.setBoard(l.board);
      S.boardKey = 'lobby';
      fitCells();
    }
    els.title.textContent = T('Ожидание игроков');
    els.dice.innerHTML = '';
    els.phase.innerHTML = ('<span class="ms-pill">' + T('игроков') + ' ') + (l.players || []).length + T(' · ботов ') + l.bots + T(' · мест ') + l.max_players + '</span>';
    var seats = [];
    (l.players || []).forEach(function (p) {
      seats.push('<div class="ms-player' + (p.id === snap.self_player_id ? ' is-me' : '') + '"><span class="ms-player__dot" style="background:#3B3FD8"></span><span class="ms-player__name">' + esc(p.name) + '</span><span></span></div>');
    });
    for (var i = 0; i < l.bots; i++) {
      seats.push(('<div class="ms-player"><span class="ms-player__dot" style="background:#A7AAF0"></span><span class="ms-player__name">' + T('Бот') + '</span><span class="ms-pill">' + T('бот') + '</span></div>'));
    }
    for (var j = (l.players || []).length + l.bots; j < l.max_players; j++) {
      seats.push(('<div class="ms-player"><span class="ms-player__dot" style="background:#DDE1E7"></span><span class="ms-player__name muted">' + T('свободное место') + '</span><span></span></div>'));
    }
    els.players.innerHTML = seats.join('');
    var r = l.rules || {};
    els.log.hidden = false;
    els.log.innerHTML = ('<div class="ms-log__item">' + T('Ход:') + ' ') + (r.turn_seconds || 60) + T(' с · Старт: ') + money(r.start_cash || 1500) +
      ' · ' + (r.duration_minutes ? T('лимит ') + r.duration_minutes + T(' мин') : T('без лимита времени')) + '</div>' +
      ('<div class="ms-log__item">' + T('Свободные места при старте займут боты.') + '</div>');
    var act = ('<div class="ms-action__title">' + T('Комната ожидания') + '</div>');
    if (snap.self_player_id) {
      act += ('<div class="ms-invite"><input type="text" readonly id="ms-invite-url" placeholder="' + T('Ссылка-приглашение') + '">') +
        ('<button type="button" class="ms-btn" data-act="invite">' + T('Ссылка') + '</button></div>') +
        '<div class="ms-share" id="ms-share" hidden></div>';
      if (snap.is_creator) act += ('<button type="button" class="ms-btn ms-btn--amber ms-btn--big" data-act="start">' + T('Начать партию') + '</button>');
      else act += ('<p class="muted small">' + T('Ждём, когда создатель начнёт партию.') + '</p>');
      act += ('<button type="button" class="ms-btn ms-btn--danger" data-act="leave">' + T('Покинуть стол') + '</button>');
    } else {
      act += ('<button type="button" class="ms-btn ms-btn--primary ms-btn--big" data-act="join">' + T('Сесть за стол') + '</button>');
    }
    els.action.innerHTML = act;
    els.overlay.classList.remove('hidden');
    els.overlay.innerHTML = ('<div class="ms-overlay__box"><h2>' + T('Скоро начнём') + '</h2><p class="muted">' + T('Поле:') + ' ') + esc(root.getAttribute('data-board') || '') +
      (T('. Отправьте друзьям ссылку-приглашение или начните с ботами.') + '</p></div>');
    els.cellinfo.classList.add('hidden');
    renderModal();
  }

  /** Кнопки «Поделиться» в мессенджерах для ссылки-приглашения. */
  function shareLinks(box, url, text) {
    if (!box) return;
    var u = encodeURIComponent(url), t = encodeURIComponent(text);
    var links = [['Telegram', 'https://t.me/share/url?url=' + u + '&text=' + t], ['VK', 'https://vk.com/share.php?url=' + u + '&title=' + t], ['WhatsApp', 'https://wa.me/?text=' + t + '%20' + u]];
    box.innerHTML = '<span class="ms-share__label">' + T('Отправить:') + '</span>' + links.map(function (l) {
      return '<a class="ms-btn ms-btn--sm" href="' + esc(l[1]) + '" target="_blank" rel="noopener noreferrer">' + l[0] + '</a>';
    }).join('');
    box.hidden = false;
  }

  function lobbyAction(act) {
    var base = '/api/v1/game/' + gameId + '/';
    if (act === 'invite') {
      api('POST', base + 'invites', {}).then(function (inv) {
        var input = document.getElementById('ms-invite-url');
        input.value = inv.url;
        input.select();
        shareLinks(document.getElementById('ms-share'), inv.url, T('Сыграем в Моностейн? Зову за стол.'));
        if (navigator.clipboard) navigator.clipboard.writeText(inv.url).then(function () { toast(T('Ссылка скопирована')); }, function () {});
      }).catch(function (e) { toast(e.message, true); });
    } else if (act === 'start') {
      api('POST', base + 'start', {}).then(poll).catch(function (e) { toast(e.message, true); });
    } else if (act === 'leave') {
      api('POST', base + 'leave', {}).then(function () { location.href = '/game/new'; }).catch(function (e) { toast(e.message, true); });
    } else if (act === 'join') {
      api('POST', base + 'join', {}).then(function () { location.reload(); }).catch(function (e) { toast(e.message, true); });
    }
  }

  // ------------------------------------------------------------------ события

  // Жалоба на игрока: причина + комментарий, решение — на странице «Модерация».
  var REPORT_REASONS = [['abuse', T('Оскорбления в чате')], ['spam', T('Спам или реклама')], ['cheat', T('Сговор или нечестная игра')],
    ['afk', T('Бросил партию')], ['nick', T('Недопустимый ник')], ['other', T('Другое')]];
  function openReport(playerId) {
    var s = st();
    var target = s && s.players.filter(function (q) { return q.id === playerId; })[0];
    if (!target) return;
    var dlg = document.createElement('dialog');
    dlg.className = 'ms-dialog';
    dlg.innerHTML = '<form method="dialog" class="ms-form">' +
      ('<h3>' + T('Жалоба на') + ' ') + esc(target.name) + '</h3>' +
      '<div class="ms-dialog__reasons">' + REPORT_REASONS.map(function (r, k) {
        return '<label><input type="radio" name="reason" value="' + r[0] + '"' + (k === 0 ? ' checked' : '') + '> ' + r[1] + '</label>';
      }).join('') + '</div>' +
      ('<label class="ms-field">' + T('Что случилось') + ' <textarea name="comment" rows="3" maxlength="500" placeholder="' + T('Необязательно, кроме «Другое»') + '"></textarea></label>') +
      ('<p class="small muted">' + T('Модератор увидит сообщения игрока в этой партии. Решение появится на странице «Модерация».') + '</p>') +
      ('<div class="ms-action__row"><button type="submit" class="ms-btn ms-btn--primary" value="send">' + T('Отправить') + '</button>') +
      ('<button type="submit" class="ms-btn ms-btn--ghost" value="cancel" formnovalidate>' + T('Отмена') + '</button></div></form>');
    document.body.appendChild(dlg);
    var form = dlg.querySelector('form');
    form.addEventListener('submit', function (e) {
      if (!e.submitter || e.submitter.value !== 'send') return;
      e.preventDefault();
      e.submitter.disabled = true;
      api('POST', '/api/v1/reports', { game_id: gameId, player_id: playerId, reason: form.reason.value, comment: form.comment.value })
        .then(function (r) { toast(r.message); dlg.close(); })
        .catch(function (err) { toast(err.message, true); e.submitter.disabled = false; });
    });
    dlg.addEventListener('close', function () { dlg.remove(); });
    dlg.showModal();
  }

  // Итоги партии: график капитала по кругам, лучшие улицы, ключевые моменты, «поделиться».
  function plural(n, a, b, c) {
    return n + ' ' + TP(n, a, b, c);
  }
  function summaryChart(s) {
    var h = s.history || [];
    if (h.length < 2) return ('<p class="muted small">' + T('Партия была слишком короткой для графика.') + '</p>');
    var W = 420, H = 180, L = 44, R = 8, PT = 8, Bt = 22; // PT, а не T: T — перевод
    var max = 1;
    h.forEach(function (pt) { pt.w.forEach(function (v) { if (v > max) max = v; }); });
    var r0 = h[0].r, r1 = h[h.length - 1].r || r0 + 1;
    var x = function (r) { return L + (W - L - R) * (r - r0) / Math.max(1, r1 - r0); };
    var y = function (v) { return PT + (H - PT - Bt) * (1 - Math.max(0, v) / max); };
    var svg = '<svg class="ms-summary__chart" viewBox="0 0 ' + W + ' ' + H + T('" role="img" aria-label="Капитал игроков по кругам">');
    [0, 0.5, 1].forEach(function (f) {
      var v = Math.round(max * f);
      svg += '<line class="ms-summary__grid" x1="' + L + '" x2="' + (W - R) + '" y1="' + y(v) + '" y2="' + y(v) + '"/>' +
        '<text class="ms-summary__axis" x="' + (L - 4) + '" y="' + (y(v) + 4) + '" text-anchor="end">' + (v >= 1000 ? Math.round(v / 100) / 10 + T('к') : v) + '</text>';
    });
    svg += '<text class="ms-summary__axis" x="' + L + '" y="' + (H - 4) + T('">круг ') + r0 + '</text>' +
      '<text class="ms-summary__axis" x="' + (W - R) + '" y="' + (H - 4) + T('" text-anchor="end">круг ') + r1 + '</text>';
    s.players.forEach(function (p, i) {
      var pts = h.map(function (pt) { return x(pt.r).toFixed(1) + ',' + y(pt.w[i] || 0).toFixed(1); }).join(' ');
      svg += '<polyline fill="none" stroke-width="' + (i === s.me ? 3 : 2) + '" stroke-linejoin="round" stroke="' + playerColor(p) + '" points="' + pts + '"><title>' + esc(p.name) + '</title></polyline>';
    });
    return svg + '</svg>';
  }
  function summaryData(s) {
    var cells = s.board.cells;
    var rows = s.players.map(function (p, i) {
      var inc = (s.income || {})[i] || {}, best = null;
      Object.keys(inc).forEach(function (pos) { if (!best || inc[pos] > best.sum) best = { pos: +pos, sum: inc[pos] }; });
      var st0 = p.stats || {};
      // Выбывшие ранжируются по тому, как долго продержались.
      var alive = 0;
      (s.history || []).forEach(function (pt, k) { if ((pt.w[i] || 0) > 0) alive = k; });
      return { i: i, p: p, alive: alive, worth: p.out ? 0 : p.worth, earned: st0.earned || 0, buys: st0.buys || 0, builds: st0.builds || 0, trades: st0.trades || 0, best: best };
    });
    rows.sort(function (a, b) {
      var wa = s.winner === a.i || (s.winner_team != null && a.p.team === s.winner_team) ? 1 : 0;
      var wb = s.winner === b.i || (s.winner_team != null && b.p.team === s.winner_team) ? 1 : 0;
      return wb - wa || (a.p.out ? 1 : 0) - (b.p.out ? 1 : 0) || b.worth - a.worth || b.alive - a.alive;
    });
    var moments = [];
    if (s.top_rent) {
      var tr = s.top_rent;
      moments.push(T('Самая дорогая аренда: ') + esc(s.players[tr.from].name) + T(' заплатил ') + money(tr.amount) + T(' игроку ') + esc(s.players[tr.to].name) + T(' за «') + esc(cells[tr.pos].name) + T('» на ') + tr.round + T('-м круге'));
    }
    var topStreet = null;
    rows.forEach(function (r) { if (r.best && (!topStreet || r.best.sum > topStreet.best.sum)) topStreet = r; });
    if (topStreet) moments.push(T('Самая доходная улица: «') + esc(cells[topStreet.best.pos].name) + T('» принесла ') + esc(topStreet.p.name) + ' ' + money(topStreet.best.sum));
    var trader = rows.slice().sort(function (a, b) { return b.trades - a.trades; })[0];
    if (trader && trader.trades > 0) moments.push(T('Главный переговорщик: ') + esc(trader.p.name) + ' — ' + plural(trader.trades, T('сделка'), T('сделки'), T('сделок')));
    var builder = rows.slice().sort(function (a, b) { return b.builds - a.builds; })[0];
    if (builder && builder.builds > 0) moments.push(T('Больше всех строил: ') + esc(builder.p.name) + ' — ' + plural(builder.builds, T('постройка'), T('постройки'), T('построек')));
    return { rows: rows, moments: moments };
  }
  function openSummary() {
    var s = st();
    if (!s || !s.history) return;
    var d = summaryData(s);
    var rounds = s.history[s.history.length - 1].r;
    var mins = Math.max(1, Math.round(((s.last_action || s.now) - s.started_at) / 60));
    var place = -1;
    d.rows.forEach(function (r, k) { if (r.i === s.me) place = k + 1; });
    var dlg = document.createElement('dialog');
    dlg.className = 'ms-dialog ms-summary';
    dlg.innerHTML = '<form method="dialog" class="ms-form">' +
      ('<button type="submit" class="ms-close" value="close" formnovalidate aria-label="' + T('Закрыть') + '" title="' + T('Закрыть') + '">×</button>') +
      ('<h3>' + T('Итоги партии') + '</h3>') +
      '<p class="muted small">' + plural(rounds, T('круг'), T('круга'), T('кругов')) + ' · ' + plural(mins, T('минута'), T('минуты'), T('минут')) + (place > 0 ? (' ' + T('· ваше место:') + ' <b>') + place + '</b>' : '') + '</p>' +
      summaryChart(s) +
      '<ol class="ms-summary__rows">' + d.rows.map(function (r) {
        return '<li class="ms-summary__row' + (r.i === s.me ? ' is-me' : '') + '">' +
          '<span class="ms-summary__dot" style="background:' + playerColor(r.p) + '"></span>' +
          '<span class="ms-summary__name">' + esc(r.p.name) + (r.p.out ? (' <span class="muted small">' + T('выбыл') + '</span>') : '') + '</span>' +
          '<b>' + money(r.worth) + '</b>' +
          ('<span class="ms-summary__meta muted small">' + T('аренда') + ' ') + money(r.earned) + T(' · покупок ') + r.buys + T(' · построек ') + r.builds + T(' · сделок ') + r.trades +
          (r.best ? T(' · лучшая улица «') + esc(s.board.cells[r.best.pos].name) + '»' : '') + '</span></li>';
      }).join('') + '</ol>' +
      (d.moments.length ? '<ul class="ms-summary__moments">' + d.moments.map(function (m) { return '<li>' + m + '</li>'; }).join('') + '</ul>' : '') +
      ('<div class="ms-action__row"><button type="button" class="ms-btn ms-btn--primary" data-share>' + T('Поделиться') + '</button></div></form>');
    document.body.appendChild(dlg);
    dlg.querySelector('[data-share]').addEventListener('click', function (e) {
      var btnEl = e.currentTarget;
      var top = d.rows[0];
      var text = (place === 1 ? T('Я выиграл партию в Моностейне') : place > 0 ? T('Я занял ') + place + T(' место в Моностейне') : T('Партия в Моностейне: побеждает ') + top.p.name) +
        T(' за ') + plural(rounds, T('круг'), T('круга'), T('кругов')) + T('. Капитал победителя — ') + money(top.worth) + '.';
      var url = location.origin + '/';
      if (navigator.share) {
        navigator.share({ title: T('Моностейн'), text: text, url: url }).catch(function () { /* отменили */ });
      } else if (navigator.clipboard) {
        navigator.clipboard.writeText(text + ' ' + url).then(function () { btnEl.textContent = T('Скопировано'); }, function () { toast(T('Не удалось скопировать'), true); });
      }
    });
    dlg.addEventListener('close', function () { dlg.remove(); });
    dlg.showModal();
  }
  function maybeAutoSummary(s) {
    if (!s || s.phase !== 'finished' || !s.history || s.me < 0 || S.summaryShown) return;
    S.summaryShown = true;
    var key = 'ms_summary_' + gameId;
    try { if (localStorage.getItem(key)) return; localStorage.setItem(key, '1'); } catch (e) { return; }
    setTimeout(openSummary, 1200);
  }

  root.addEventListener('click', function (ev) {
    var rb = ev.target.closest('[data-react]');
    if (rb) {
      var bar = rb.parentNode;
      bar.classList.add('is-cooldown');
      Array.prototype.forEach.call(bar.children, function (b) { b.disabled = true; });
      setTimeout(function () { bar.classList.remove('is-cooldown'); Array.prototype.forEach.call(bar.children, function (b) { b.disabled = false; }); }, 3000);
      api('POST', '/api/v1/game/' + gameId + '/react', { code: rb.getAttribute('data-react') })
        .then(function () { poll(); })
        .catch(function (e) { toast(e.message, true); });
      return;
    }
    var sm = ev.target.closest('[data-summary]');
    if (sm) {
      openSummary();
      return;
    }
    var co = ev.target.closest('[data-coach]');
    if (co) {
      try { localStorage.setItem('ms_coach_off', co.getAttribute('data-coach') === 'off' ? '1' : '0'); } catch (e) { /* приватный режим */ }
      render();
      return;
    }
    var rp = ev.target.closest('[data-report]');
    if (rp) {
      openReport(parseInt(rp.getAttribute('data-report'), 10));
      return;
    }
    var bf = ev.target.closest('[data-befriend]');
    if (bf) {
      bf.disabled = true;
      api('POST', '/api/v1/friends/from-game/' + gameId)
        .then(function (r) { bf.textContent = r.sent ? T('Заявки отправлены') : T('Некого добавить'); })
        .catch(function (e) { bf.textContent = e.message; });
      return;
    }
    var dc = ev.target.closest('[data-dice-check]');
    if (dc && window.MSDiceCheck) {
      dc.disabled = true;
      S.diceOut = T('Проверяем…');
      renderAction(st());
      api('GET', '/api/v1/game/' + gameId + '/dice')
        .then(function (d) { return window.MSDiceCheck.verify(d); })
        .then(function (r) {
          S.diceOut = !r.hashOk ? ('<span class="ms-error">' + T('Отпечаток не совпал с раскрытым секретом.') + '</span>')
            : r.bad === 0 ? ('<span class="ms-pill ms-pill--amber">' + T('Честно') + '</span> ' + T('Отпечаток совпал, все') + ' ') + r.total + T(' значений кубиков пересчитаны и совпали.')
            : ('<span class="ms-error">' + T('Не совпало') + ' ') + r.bad + T(' из ') + r.total + (' ' + T('значений.') + '</span>');
          if (r.hashOk && r.incidents) {
            S.diceOut += ' ' + (r.incidents.ok
              ? (r.incidents.count ? T('Происшествия тоже совпали:') + ' ' + r.incidents.count + '.' : T('Происшествий по зерну не было — и не случилось.'))
              : '<span class="ms-error">' + T('Происшествия не совпали с зерном.') + '</span>');
          }
        })
        .catch(function (e) { S.diceOut = esc(e.message || T('Не удалось проверить')); })
        .then(function () { renderAction(st()); });
      return;
    }
    if (ev.target.closest('[data-pop-close]')) { closeModal(); return; }
    var ly = ev.target.closest('[data-layout]');
    if (ly) { applyLayout(ly.getAttribute('data-layout')); if (st()) renderRules(st()); return; }
    var lp = ev.target.closest('[data-log-p],[data-log-k]');
    if (lp) {
      if (lp.hasAttribute('data-log-p')) S.logFilter.p = lp.getAttribute('data-log-p'); else S.logFilter.k = lp.getAttribute('data-log-k');
      if (st()) renderJournal(st());
      return;
    }
    if (ev.target.closest('[data-pop-back]')) { openModal('trades'); return; }
    var pl = ev.target.closest('[data-player]');
    if (pl && st()) {
      var pi = Number(pl.getAttribute('data-player'));
      openModal(pi === st().me ? 'props' : 'player', { pi: pi });
      return;
    }
    var tw = ev.target.closest('[data-trade-with]');
    if (tw) { startDeal(Number(tw.getAttribute('data-trade-with'))); return; }
    if (ev.target.closest('[data-auc-open]')) { openAuction(); return; }
    if (ev.target.closest('[data-auc-hide]')) { if (AUC.dlg) AUC.dlg.close(); return; }
    var t = ev.target.closest('[data-cmd],[data-act],[data-tab],[data-close-cell],[data-trade-for],[data-bid-step]');
    if (!t || !root.contains(t)) return;
    if (t.hasAttribute('data-tab')) {
      var kind = t.getAttribute('data-tab');
      if (S.modal && S.modal.kind === kind) closeModal(); else openModal(kind);
      return;
    }
    if (t.hasAttribute('data-act')) { lobbyAction(t.getAttribute('data-act')); return; }
    if (t.hasAttribute('data-close-cell')) { S.selected = null; renderCellInfo(); renderHighlights(); return; }
    if (t.hasAttribute('data-trade-for')) {
      var pos = Number(t.getAttribute('data-trade-for'));
      startDeal(st().props[pos].owner, pos);
      return;
    }
    var cmd = t.getAttribute('data-cmd');
    if (t.hasAttribute('data-bid-step')) {
      var bi = document.getElementById('ms-bid');
      var nv = (Number(bi.value) || 0) + Number(t.getAttribute('data-bid-step'));
      bi.value = Math.min(Number(bi.max), Math.max(Number(bi.min), nv));
      syncBid();
      return;
    }
    if (cmd === 'bid-custom') {
      var bv = Math.floor(Number(document.getElementById('ms-bid').value) || 0);
      var cur = st().pending.bid;
      if (bidBig(bv, cur) && !S.bidConfirm) {
        S.bidDraft = bv; S.bidConfirm = true;
        t.textContent = bidLabel(bv, cur); t.classList.remove('ms-btn--primary'); t.classList.add('ms-btn--amber');
        var hn = document.getElementById('ms-bid-hint'); if (hn) hn.textContent = bidHint(bv, cur);
        return;
      }
      S.bidConfirm = false;
      send('bid', { amount: bv });
      return;
    }
    if (cmd === 'trade-send') {
      var st0 = st();
      var give = Object.keys(S.trade.give).filter(function (k) { return S.trade.give[k]; }).map(Number);
      var get = Object.keys(S.trade.get).filter(function (k) { return S.trade.get[k]; }).map(Number);
      var gc = Math.max(0, Math.floor(Number(document.getElementById('ms-trade-gc').value) || 0));
      var tc = Math.max(0, Math.floor(Number(document.getElementById('ms-trade-tc').value) || 0));
      send('trade_offer', { to: st0.players[S.trade.to].id, give: give, get: get, give_cash: gc, get_cash: tc }).then(function (ok) {
        if (!ok) return;
        S.trade = { to: S.trade.to, give: {}, get: {}, give_cash: 0, get_cash: 0 };
        toast(T('Предложение отправлено'));
        openModal('trades');
      });
      return;
    }
    if (cmd === 'resign') {
      if (!window.confirm(T('Сдаться и выйти из партии?'))) return;
    }
    var extra = t.getAttribute('data-extra');
    send(cmd, extra ? JSON.parse(extra) : null);
  });

  root.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t.hasAttribute('data-trade-side')) {
      S.trade[t.getAttribute('data-trade-side')][t.value] = t.checked;
      if (st()) renderDealSum(st());
    }
  });

  document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-open-log]')) openModal('log');
  });

  root.addEventListener('input', function (ev) {
    var t = ev.target;
    if (t.id === 'ms-bid') { syncBid(); return; }
    if (t.id !== 'ms-trade-gc' && t.id !== 'ms-trade-tc') return;
    S.trade[t.id === 'ms-trade-gc' ? 'give_cash' : 'get_cash'] = Number(t.value) || 0;
    if (st()) renderDealSum(st());
  });

  root.addEventListener('submit', function (ev) {
    if (ev.target.id !== 'ms-chat-form') return;
    ev.preventDefault();
    var input = document.getElementById('ms-chat-input');
    var text = input.value.trim();
    if (!text) return;
    input.value = '';
    api('POST', '/api/v1/game/' + gameId + '/chat', { message: text })
      .then(poll)
      .catch(function (e) { toast(e.message, true); input.value = text; });
  });

  // Горячие клавиши: пробел — главное действие, 1/2/3 — маршрут на развилке.
  document.addEventListener('keydown', function (ev) {
    if (ev.target.id === 'ms-bid' && ev.key === 'Enter') {
      var go = document.querySelector('.ms-bid__go');
      if (go) { ev.preventDefault(); go.click(); }
      return;
    }
    if (ev.target.closest('input,textarea,select,[data-player]')) return;
    if ((dlg && dlg.open) || (AUC.dlg && AUC.dlg.open)) return; // в попапе клавиши работают как обычно
    var s = st();
    if (!s) return;
    if (ev.key === ' ' || ev.key === 'Enter') {
      var main = els.action.querySelector('.ms-btn--big[data-cmd],.ms-btn--big[data-auc-open]');
      if (main) { ev.preventDefault(); main.click(); }
    } else if (/^[1-4]$/.test(ev.key) && s.phase === 'branch') {
      var r = els.action.querySelector('[data-route="' + (Number(ev.key) - 1) + '"]');
      if (r) r.click();
    } else if (ev.key === 'Escape') {
      S.selected = null; renderCellInfo(); renderHighlights();
    }
  });

  var resignBtn = document.getElementById('ms-resign');
  if (resignBtn) {
    resignBtn.addEventListener('click', function () {
      if (window.confirm(T('Сдаться и выйти из партии?'))) send('resign');
    });
  }

  applySnapshot(initial);
  schedule(300);
  if (initial.status !== 'finished') wsConnect();
})();
