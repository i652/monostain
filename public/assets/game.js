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
    tab: 'props',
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
    action: $('#ms-action'), cellinfo: $('#ms-cellinfo'), tabs: $('#ms-tabs'), panel: $('#ms-tabpanel')
  };

  var board = B.create(els.svg, { onCellClick: onCellClick });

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
            toast(snap.state.players[t.from].name + T(' предлагает сделку — вкладка «Сделки»'));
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
      .then(function (snap) { applySnapshot(snap); })
      .catch(function (e) { toast(e.message, true); })
      .then(function () { S.busy = false; setBusy(false); });
  }

  function setBusy(on) {
    root.querySelectorAll('[data-cmd]').forEach(function (b) { b.disabled = on; });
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
    renderCellInfo();
    renderTab();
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
  }
  setInterval(tickTimer, 500);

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
      if (p.team != null && s.me >= 0 && i !== s.me && !p.out && !s.players[s.me].out && s.players[s.me].team === p.team && s.phase !== 'finished') {
        [100, 300].forEach(function (a) {
          if (s.players[s.me].cash >= a) meta.push(btn(T('Передать ') + money(a), 'gift', { to: p.id, amount: a }, 'ms-btn--sm'));
        });
      }
      meta.push(('<span>' + T('капитал') + ' ') + money(p.worth) + '</span>');
      meta.push('<span>' + propsOf(s, i).length + (' ' + T('влад.') + '</span>'));
      var pop = S.pops && S.pops[p.id] && S.pops[p.id].until > Date.now() ? '<span class="ms-react-pop" aria-hidden="true">' + S.pops[p.id].e + '</span>' : '';
      return '<div class="ms-player' + (s.turn === i && s.phase !== 'finished' ? ' is-turn' : '') + (p.out ? ' is-out' : '') + (s.me === i ? ' is-me' : '') + '">' + pop +
        '<span class="ms-player__dot" style="background:' + playerColor(p) + '"></span>' +
        '<span class="ms-player__name">' + (p.skin && p.skin.club ? ('<span class="ms-club-tag" title="' + T('Клуб') + '">') + esc(p.skin.club) + '</span> ' : '') + esc(p.name) +
        (s.me >= 0 && i !== s.me && !p.bot ? ' <button type="button" class="ms-report-btn" data-report="' + p.id + T('" title="Пожаловаться" aria-label="Пожаловаться на ') + esc(p.name) + '">⚑</button>' : '') + '</span>' +
        '<span class="ms-player__cash' + cashFxClass(i) + '">' + money(p.cash) + cashFxHtml(i) + '</span>' +
        '<span class="ms-player__meta">' + meta.join(' ') + '</span></div>';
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

  function renderLog(s) {
    els.log.innerHTML = (s.log || []).slice().reverse().map(function (l) {
      return '<div class="ms-log__item ms-log__item--' + esc(l.k) + '">' + esc(l.f ? T(l.f, l.a) : T(l.m)) + '</div>';
    }).join('');
  }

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
    act: T('Можно строить дома (нужна вся группа одного цвета), закладывать улицы и предлагать сделки во вкладке «Сделки». Потом завершите ход.'),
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
      (tip ? ('<p class="small"><b>' + T('Как играть.') + '</b> ') + esc(tip) + '</p>' : '') +
      (advice ? ('<p class="small"><b>' + T('Совет.') + '</b> ') + esc(advice.text) + '</p>' : '') +
      ('<button type="button" class="ms-linkbtn small" data-coach="off">' + T('Скрыть подсказки') + '</button></div>');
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
        ratingLine(s) + achievementsLine() +
        ('<p class="muted small">' + T('Перед партией сервер показал отпечаток секрета, из которого считались все броски. Теперь секрет раскрыт — проверьте, что кубики никто не подкручивал.') + '</p>') +
        ('<div class="ms-action__row"><a class="ms-btn ms-btn--primary" href="/game/new">' + T('Новая партия') + '</a>') +
        (s.history ? ('<button type="button" class="ms-btn" data-summary>' + T('Итоги партии') + '</button>') : '') +
        ('<button type="button" class="ms-btn" data-dice-check>' + T('Проверить кубики') + '</button>') +
        (s.me >= 0 && s.players.some(function (q, i) { return i !== s.me && !q.bot; }) ? ('<button type="button" class="ms-btn ms-btn--ghost" data-befriend>' + T('Соперников в друзья') + '</button>') : '') + '</div>' +
        '<p class="small" id="ms-dice-out" role="status">' + (S.diceOut || '') + '</p>';
    } else if (!p) {
      out = ('<div class="ms-action__title">' + T('Вы зритель') + '</div><p class="muted">' + T('Ходит') + ' ') + esc(turnP.name) + ('.</p><a class="ms-btn ms-btn--sm" href="/watch">' + T('Другие партии') + '</a>');
    } else if (p.out) {
      out = ('<div class="ms-action__title">' + T('Вы выбыли') + '</div><p class="muted">' + T('Можно досмотреть партию.') + '</p>');
    } else if (s.phase === 'auction') {
      var a = s.pending;
      var bidder = a.bidder !== null && a.bidder !== undefined ? s.players[a.bidder].name : T('нет');
      var min = Math.max(10, a.bid + 10);
      out = ('<div class="ms-action__title">' + T('Аукцион') + '</div>') + deedHtml(a.pos) +
        ('<div>' + T('Ставка:') + ' <b>') + money(a.bid) + ('</b> ' + T('· лидирует:') + ' <b>') + esc(bidder) + '</b></div>';
      if (can('bid')) {
        out += '<div class="ms-action__row">' +
          [min, a.bid + 50, a.bid + 100].filter(function (v, i, arr) { return v >= min && v <= p.cash && arr.indexOf(v) === i; })
            .map(function (v) { return btn('+ ' + money(v - a.bid) + ' → ' + money(v), 'bid', { amount: v }, 'ms-btn--sm'); }).join('') + '</div>' +
          '<div class="ms-action__row"><input type="number" id="ms-bid" min="' + min + '" max="' + p.cash + '" value="' + Math.min(min, p.cash) + '">' +
          ('<button type="button" class="ms-btn ms-btn--primary" data-cmd="bid-custom">' + T('Ставка') + '</button></div>');
        if (can('pass')) out += btn(T('Пас'), 'pass', null, 'ms-btn--big');
      } else {
        out += ('<p class="muted small">' + T('Вы не участвуете в этом аукционе.') + '</p>');
      }
    } else if (s.phase === 'debt') {
      var d = s.pending;
      var debtor = s.players[d.debtor];
      if (d.debtor === me) {
        out = ('<div class="ms-action__title">' + T('Нужно заплатить') + ' ') + money(d.amount) + '</div>' +
          '<p class="small">' + esc(d.reason) + T('. На руках ') + money(p.cash) + (T('. Продайте дома или заложите имущество во вкладке «Имущество».') + '</p>') +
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
          (buildable(s, me).length ? ('<p class="muted small">' + T('До броска можно строить — вкладка «Имущество».') + '</p>') : '');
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
            ('<p class="muted small">' + (buildable(s, me).length ? T('Можно строить — вкладка «Имущество». Потом завершите ход.') : T('Стройте, закладывайте, предлагайте сделки. Потом завершите ход.')) + '</p>') +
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
    out = drawnCardHtml(s) + out + coachHtml(s);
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

  // ------------------------------------------------------------------ вкладки

  function renderTabs() {
    els.tabs.querySelectorAll('button').forEach(function (b) {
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

  function renderTab() {
    renderTabs();
    var s = st();
    if (S.tab === 'chat') { renderChat(); return; }
    if (!s) {
      els.panel.innerHTML = ('<p class="muted">' + T('Вкладка станет доступна после старта партии.') + '</p>');
      return;
    }
    if (S.tab === 'props') renderProps(s);
    else if (S.tab === 'trades') renderTrades(s);
    else if (S.tab === 'rules') renderRules(s);
  }

  function renderProps(s) {
    if (s.me < 0) { els.panel.innerHTML = ('<p class="muted">' + T('Вы не участвуете в партии.') + '</p>'); return; }
    var mine = propsOf(s, s.me).sort(function (a, b) {
      var ca = cellOf(a); var cb = cellOf(b);
      return ((ca.group === null ? 99 : ca.group) - (cb.group === null ? 99 : cb.group)) || (a - b);
    });
    if (!mine.length) {
      els.panel.innerHTML = ('<p class="muted">' + T('Пока ничего нет. Покупайте улицы, вокзалы и компании — соберите цветовую группу, чтобы строить дома.') + '</p>');
      return;
    }
    els.panel.innerHTML = mine.map(function (pos) {
      var c = cellOf(pos);
      var pr = s.props[pos];
      var color = c.type === 'property' ? B.GROUP_COLORS[(c.group || 0) % B.GROUP_COLORS.length] : '#159A9C';
      var tag = pr.mortgaged ? (' <span class="ms-pill ms-pill--red">' + T('залог') + '</span>') : (pr.houses === 5 ? (' <span class="ms-pill">' + T('отель') + '</span>') : (pr.houses ? (' <span class="ms-pill">' + T('домов:') + ' ') + pr.houses + '</span>' : ''));
      return '<div class="ms-prop"><span class="ms-prop__bar" style="background:' + color + '"></span>' +
        '<span><span class="ms-prop__name">' + esc(c.name) + '</span>' + tag + '</span>' +
        '<span class="ms-prop__acts">' + propButtons(s, pos) + '</span></div>';
    }).join('');
  }

  function tradeDesc(s, t) {
    var names = function (list) { return list.map(function (p) { return '«' + esc(cellOf(p).name) + '»'; }); };
    var give = names(t.give);
    if (t.give_cash) give.push(money(t.give_cash));
    var get = names(t.get);
    if (t.get_cash) get.push(money(t.get_cash));
    return '<b>' + esc(s.players[t.from].name) + ('</b> ' + T('отдаёт') + ' ') + (give.join(', ') || T('ничего')) +
      (' ' + T('и получает от') + ' <b>') + esc(s.players[t.to].name) + '</b> ' + (get.join(', ') || T('ничего'));
  }

  function renderTrades(s) {
    var me = s.me;
    var STATUS = { open: T('ожидает'), accepted: T('принята'), declined: T('отклонена'), cancelled: T('отменена'), failed: T('не состоялась') };
    var list = B.entries(s.trades).reverse().map(function (e) {
      var id = e[0]; var t = e[1];
      var acts = '';
      if (t.status === 'open' && t.to === me) acts = btn(T('Принять'), 'trade_accept', { id: id }, 'ms-btn--sm ms-btn--primary') + btn(T('Отклонить'), 'trade_decline', { id: id }, 'ms-btn--sm');
      if (t.status === 'open' && t.from === me) acts = btn(T('Отозвать'), 'trade_cancel', { id: id }, 'ms-btn--sm');
      return '<div class="ms-trade"><div>' + tradeDesc(s, t) + '</div><div class="ms-action__row"><span class="ms-pill">' + (STATUS[t.status] || esc(t.status)) + '</span>' + acts + '</div></div>';
    }).join('');
    var form = '';
    if (me >= 0 && !s.players[me].out && s.phase !== 'finished') {
      var partners = s.players.map(function (p, i) { return [p, i]; }).filter(function (x) { return x[1] !== me && !x[0].out; });
      if (S.trade.to === null || !partners.some(function (x) { return x[1] === S.trade.to; })) {
        S.trade.to = partners.length ? partners[0][1] : null;
      }
      var tradeable = function (pi) {
        return propsOf(s, pi).filter(function (pos) {
          var c = cellOf(pos);
          if (c.type !== 'property') return true;
          return groupCells(s, c.group).every(function (g) { return !s.props[g] || s.props[g].houses === 0; });
        });
      };
      var checks = function (list, side) {
        if (!list.length) return ('<span class="muted small">' + T('нечего предложить') + '</span>');
        return list.map(function (pos) {
          return '<label class="ms-check small"><input type="checkbox" data-trade-side="' + side + '" value="' + pos + '"' + (S.trade[side][pos] ? ' checked' : '') + '> ' + esc(cellOf(pos).name) + '</label>';
        }).join('');
      };
      if (S.trade.to !== null) {
        form = ('<div class="ms-trade"><b>' + T('Новая сделка') + '</b>') +
          ('<label class="ms-field">' + T('С кем') + '<select id="ms-trade-to">') + partners.map(function (x) {
            return '<option value="' + x[1] + '"' + (x[1] === S.trade.to ? ' selected' : '') + '>' + esc(x[0].name) + (x[0].bot ? T(' (бот)') : '') + '</option>';
          }).join('') + '</select></label>' +
          ('<div class="ms-trade__cols"><div><div class="small muted">' + T('Отдаю') + '</div><div class="ms-trade__list">') + checks(tradeable(me), 'give') + '</div>' +
          ('<label class="ms-field">' + T('Деньги<input type="number" min="0" id="ms-trade-gc" value="')) + (S.trade.give_cash || 0) + '"></label></div>' +
          ('<div><div class="small muted">' + T('Получаю') + '</div><div class="ms-trade__list">') + checks(tradeable(S.trade.to), 'get') + '</div>' +
          ('<label class="ms-field">' + T('Деньги<input type="number" min="0" id="ms-trade-tc" value="')) + (S.trade.get_cash || 0) + '"></label></div></div>' +
          ('<button type="button" class="ms-btn ms-btn--primary" data-cmd="trade-send">' + T('Предложить') + '</button>') +
          ('<span class="muted small">' + T('Сделка проходит только после согласия второй стороны. Боты оценивают выгоду сами.') + '</span></div>');
      }
    }
    els.panel.innerHTML = form + (list || ('<p class="muted small">' + T('Сделок пока не было.') + '</p>'));
  }

  function renderRules(s) {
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
      ('<div class="ms-card small"><b>' + T('Честные кубики') + '</b><p>' + T('До первого броска сервер опубликовал отпечаток секретного зерна. Все броски выводятся из этого зерна. После партии зерно раскрывается: SHA-256 от зерна должен совпасть с отпечатком.') + '</p>') +
      ('<div class="muted">' + T('Отпечаток:') + '</div><div class="mono">') + esc(s.seed_hash) + '</div>' +
      (s.seed ? ('<div class="muted" style="margin-top:6px">' + T('Зерно (раскрыто):') + '</div><div class="mono">') + esc(s.seed) + '</div><div id="ms-verify" class="small"></div>' : '') + '</div>' +
      ('<div class="ms-card small"><b>' + T('Развилки') + '</b><p>' + T('Клетка со значком ⑂ — перекрёсток. Когда фишка проходит через него, вы выбираете путь: интерфейс заранее показывает номера шагов и клетку, где вы остановитесь. Если не выбрать — фишка пойдёт по первому маршруту.') + '</p></div>');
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
    renderTab();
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
    var W = 420, H = 180, L = 44, R = 8, T = 8, Bt = 22;
    var max = 1;
    h.forEach(function (pt) { pt.w.forEach(function (v) { if (v > max) max = v; }); });
    var r0 = h[0].r, r1 = h[h.length - 1].r || r0 + 1;
    var x = function (r) { return L + (W - L - R) * (r - r0) / Math.max(1, r1 - r0); };
    var y = function (v) { return T + (H - T - Bt) * (1 - Math.max(0, v) / max); };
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
        })
        .catch(function (e) { S.diceOut = esc(e.message || T('Не удалось проверить')); })
        .then(function () { renderAction(st()); });
      return;
    }
    var t = ev.target.closest('[data-cmd],[data-act],[data-tab],[data-close-cell],[data-trade-for]');
    if (!t || !root.contains(t)) return;
    if (t.hasAttribute('data-tab')) {
      S.tab = t.getAttribute('data-tab');
      if (S.tab === 'chat') els.panel.innerHTML = '';
      renderTab();
      return;
    }
    if (t.hasAttribute('data-act')) { lobbyAction(t.getAttribute('data-act')); return; }
    if (t.hasAttribute('data-close-cell')) { S.selected = null; renderCellInfo(); renderHighlights(); return; }
    if (t.hasAttribute('data-trade-for')) {
      var pos = Number(t.getAttribute('data-trade-for'));
      var s = st();
      S.trade = { to: s.props[pos].owner, give: {}, get: {}, give_cash: 0, get_cash: 0 };
      S.trade.get[pos] = true;
      S.tab = 'trades';
      renderTab();
      return;
    }
    var cmd = t.getAttribute('data-cmd');
    if (cmd === 'bid-custom') {
      send('bid', { amount: Number(document.getElementById('ms-bid').value) });
      return;
    }
    if (cmd === 'trade-send') {
      var st0 = st();
      var give = Object.keys(S.trade.give).filter(function (k) { return S.trade.give[k]; }).map(Number);
      var get = Object.keys(S.trade.get).filter(function (k) { return S.trade.get[k]; }).map(Number);
      var gc = Number(document.getElementById('ms-trade-gc').value) || 0;
      var tc = Number(document.getElementById('ms-trade-tc').value) || 0;
      send('trade_offer', { to: st0.players[S.trade.to].id, give: give, get: get, give_cash: gc, get_cash: tc }).then(function () {
        S.trade = { to: S.trade.to, give: {}, get: {}, give_cash: 0, get_cash: 0 };
        renderTab();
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
    if (t.id === 'ms-trade-to') {
      S.trade = { to: Number(t.value), give: S.trade.give, get: {}, give_cash: S.trade.give_cash, get_cash: S.trade.get_cash };
      renderTab();
    } else if (t.hasAttribute('data-trade-side')) {
      S.trade[t.getAttribute('data-trade-side')][t.value] = t.checked;
    } else if (t.id === 'ms-trade-gc') {
      S.trade.give_cash = Number(t.value) || 0;
    } else if (t.id === 'ms-trade-tc') {
      S.trade.get_cash = Number(t.value) || 0;
    }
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
    if (ev.target.closest('input,textarea,select')) return;
    var s = st();
    if (!s) return;
    if (ev.key === ' ' || ev.key === 'Enter') {
      var main = els.action.querySelector('.ms-btn--big[data-cmd]');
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
