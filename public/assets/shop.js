/* Моностейн: магазин косметики, подписка и сезонный пропуск. */
(function () {
  'use strict';

  var app = document.getElementById('ms-shop-app');
  if (!app) return;
  var data = JSON.parse(document.getElementById('ms-shop-data').textContent || '{}');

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

  function toast(msg, isError) {
    var n = document.createElement('div');
    n.className = 'ms-toast' + (isError ? ' ms-toast--error' : '');
    n.textContent = msg;
    n.setAttribute('role', 'status');
    document.body.appendChild(n);
    setTimeout(function () { n.remove(); }, 3500);
  }

  function key() {
    var a = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }

  function preview(it) {
    if (it.kind === 'token') return '<span class="ms-token-prev">' + esc(it.glyph || T('И')) + '</span>';
    if (it.kind === 'dice') return '<span class="ms-dice"><span class="ms-die ms-die--' + esc(it.style) + '">5</span><span class="ms-die ms-die--' + esc(it.style) + '">2</span></span>';
    if (it.kind === 'theme') return '<span class="ms-theme-prev ms-theme-' + esc(it.style) + '"><span></span><span></span><span></span><span></span><span></span><span></span></span>';
    if (it.kind === 'frame') return '<span class="ms-frame-prev ms-frame--' + esc(it.style) + '"></span>';
    return '';
  }

  // Свои предметы: глагол по типу и где это видно.
  var USE = {
    token: [T('Играть этой фишкой'), T('Ваша фишка на поле в партиях')],
    dice: [T('Бросать этими'), T('Ваши броски в партиях')],
    theme: [T('Включить'), T('Поле в ваших партиях, видите только вы')],
    frame: [T('Поставить рамку'), T('Вокруг аватара в шапке сайта')]
  };

  function action(it) {
    var use = USE[it.kind];
    if (use && (it.equipped || it.owned)) {
      return (it.equipped
        ? '<button type="button" class="ms-btn ms-item__inuse" disabled>✓ ' + T('Используется') + '</button>'
        : '<button type="button" class="ms-btn ms-btn--primary" data-equip="' + esc(it.code) + '">' + esc(it.code === 'frame_none' ? T('Убрать рамку') : use[0]) + '</button>');
    }
    if (it.price) return '<button type="button" class="ms-btn ms-btn--amber" data-buy="' + esc(it.code) + '"><span class="ms-item__buyword">' + T('Купить за ') + '</span>' + esc(it.price_text) + '</button>';
    if (it.plus) return '<button type="button" class="ms-btn" disabled>' + T('По подписке') + '</button>';
    return '<button type="button" class="ms-btn" disabled>' + T('Награда') + '</button>';
  }

  // Карточка предмета: превью, текст растягивается, кнопка всегда прижата к низу.
  function itemCard(it) {
    return '<div class="ms-card ms-item' + (it.offer && !it.owned ? ' is-offer' : '') + (it.equipped ? ' is-used' : '') + '">' +
      '<div class="ms-item__prev ms-light">' + preview(it) +
      (it.offer && !it.owned && it.discount ? '<span class="ms-item__badge">−' + it.discount + '%</span>' : '') +
      (it.equipped ? '<span class="ms-item__badge ms-item__badge--use">' + T('Используется') + '</span>' : '') + '</div>' +
      '<div class="ms-item__body"><div class="ms-item__title">' + esc(it.title) + '</div>' +
      (it.desc ? '<div class="small muted">' + esc(it.desc) + '</div>' : '') +
      (it.price_full_text && !it.owned ? '<div class="ms-item__old">' + esc(it.price_full_text) + '</div>' : '') +
      (USE[it.kind] && it.owned && it.code !== 'frame_none' ? '<div class="ms-item__where small">' + esc(USE[it.kind][1]) + '</div>' : '') + '</div>' +
      '<div class="ms-item__act">' + action(it) + '</div></div>';
  }

  var KINDS = [['token', T('Фишки')], ['dice', T('Кубики')], ['theme', T('Темы поля')], ['frame', T('Рамки')]];
  var PAGE = 12;
  // Состояние витрины между перерисовками.
  var ui = { cat: 'token', filter: 'all', shown: PAGE, col: 'token' };

  function left(iso) {
    var ms = new Date(iso) - Date.now();
    if (!(ms > 0)) return T('скоро');
    var m = Math.floor(ms / 60000), d = Math.floor(m / 1440), h = Math.floor(m % 1440 / 60);
    if (d > 0) return d + T(' д ') + h + T(' ч');
    return h + T(' ч ') + (m % 60) + T(' мин');
  }

  function offersHtml() {
    var codes = (data.offers && data.offers.codes) || [];
    var list = codes.map(function (c) { return data.items.filter(function (i) { return i.code === c; })[0]; }).filter(Boolean);
    if (!list.length) return '';
    return '<section class="ms-offers" aria-labelledby="ms-offers-h"><div class="ms-shophead">' +
      '<div><h2 id="ms-offers-h">' + T('Предложения недели') + '</h2>' +
      '<div class="small muted">' + T('Шесть предметов со скидкой. Каждый понедельник — новая подборка.') + '</div></div>' +
      '<span class="ms-countdown" data-timer="' + esc(data.offers.resets_at) + '">' + T('Обновление через') + ' <b>' + esc(left(data.offers.resets_at)) + '</b></span></div>' +
      '<div class="ms-shop__grid">' + list.map(itemCard).join('') + '</div></section>';
  }

  function tabs(name, active, counts) {
    return '<div class="ms-tabs ms-shop__tabs" role="tablist">' + KINDS.map(function (k) {
      return '<button type="button" role="tab" aria-selected="' + (k[0] === active) + '" class="' + (k[0] === active ? 'is-active' : '') + '" data-' + name + '="' + k[0] + '">' +
        esc(k[1]) + ' <span class="muted">' + (counts[k[0]] || 0) + '</span></button>';
    }).join('') + '</div>';
  }

  function countBy(list) {
    var c = {};
    list.forEach(function (i) { c[i.kind] = (c[i.kind] || 0) + 1; });
    return c;
  }

  function catalogHtml() {
    var all = data.items.filter(function (i) { return i.source === 'shop' || i.source === 'default'; });
    var list = all.filter(function (i) { return i.kind === ui.cat; }).filter(function (i) {
      return ui.filter === 'all' || (ui.filter === 'mine' ? i.owned : !i.owned);
    });
    var page = list.slice(0, ui.shown);
    var F = [['all', T('Все')], ['new', T('Нет у меня')], ['mine', T('Мои')]];
    return '<section class="ms-catalog" id="ms-catalog"><div class="ms-shophead"><div><h2>' + T('Каталог') + '</h2>' +
      '<div class="small muted">' + T('Всё, что продаётся, по полной цене. Скидки — в «Предложениях недели».') + '</div></div>' +
      '<div class="ms-seg" role="group" aria-label="' + T('Фильтр') + '">' + F.map(function (f) {
        return '<button type="button" class="' + (f[0] === ui.filter ? 'is-active' : '') + '" data-filter="' + f[0] + '">' + esc(f[1]) + '</button>';
      }).join('') + '</div></div>' +
      tabs('cat', ui.cat, countBy(all)) +
      (page.length ? '<div class="ms-shop__grid">' + page.map(itemCard).join('') + '</div>'
        : '<p class="muted">' + (ui.filter === 'mine' ? T('Здесь пока пусто.') : T('Всё из этого раздела уже у вас.')) + '</p>') +
      (list.length > page.length ? '<button type="button" class="ms-btn ms-shop__more" data-more>' + T('Показать ещё') + ' (' + (list.length - page.length) + ')</button>' : '') +
      '</section>';
  }

  function plusHtml() {
    var plus = data.items.filter(function (i) { return i.kind === 'subscription'; })[0];
    if (!plus) return '';
    return '<div class="ms-card ms-plus"><div class="ms-plus__badge">+</div><div class="ms-plus__body"><h3>' + T('Моностейн+') + '</h3>' +
      '<div class="small">' + esc(plus.desc) + '</div>' +
      (data.has_plus ? '<span class="ms-pill ms-pill--indigo">' + T('Активна до') + ' ' + esc(String(data.plus_until).slice(0, 10)) + '</span>' : '') + '</div>' +
      '<button type="button" class="ms-btn ms-btn--primary" data-buy="' + esc(plus.code) + '">' + (data.has_plus ? T('Продлить') : T('Оформить')) + T(' за ') + esc(plus.price_text) + ' ' + T('/ 30 дней') + '</button></div>';
  }

  function collectionHtml() {
    var all = data.items.filter(function (i) { return i.source === 'reward' || i.source === 'plus'; });
    var got = all.filter(function (i) { return i.owned; }).length;
    var list = all.filter(function (i) { return i.kind === ui.col; });
    return '<section class="ms-collection" id="ms-collection"><div class="ms-shophead"><div><h2>' + T('Награды и подписка') + '</h2>' +
      '<div class="small muted">' + T('Эти предметы не продаются: их дают уровни сезона, праздники, турниры и «Моностейн+».') + '</div></div>' +
      '<span class="ms-pill ms-pill--amber">' + T('Собрано') + ' ' + got + T(' из ') + all.length + '</span></div>' +
      plusHtml() + tabs('col', ui.col, countBy(all)) +
      '<div class="ms-shop__grid ms-shop__grid--sm">' + list.map(itemCard).join('') + '</div></section>';
  }

  // ---------- сезон: что даёт опыт ----------

  function nextRewardHtml(s) {
    var r = s.next_reward;
    if (!r) return '<div class="ms-next ms-next--done"><b>' + T('Все награды вашей дорожки получены!') + '</b></div>';
    return '<div class="ms-next"><div class="ms-next__prev ms-light">' + preview(r) + '</div><div>' +
      '<div class="small muted">' + T('Следующая награда') + ' · ' + T('уровень') + ' ' + r.level + (r.track === 'pass' ? ' · ' + T('пропуск') : '') + '</div>' +
      '<b>' + esc(r.title) + '</b><div class="small">' + T('ещё') + ' <b>' + r.xp_left + '</b> ' + T('опыта') + '</div></div></div>';
  }

  function seasonHtml() {
    var s = data.season;
    var pct = Math.round(s.xp_in_level * 100 / s.xp_per_level);
    var pass = data.items.filter(function (i) { return i.kind === 'pass'; })[0];
    var max = s.level >= s.levels;
    var x2 = data.has_plus ? ' ×2' : '';
    var road = '<ol class="ms-road">' + s.rewards.map(function (r) {
      var cls = 'ms-road__step' + (r.track === 'pass' ? ' is-pass' : '') + (r.unlocked ? ' is-got' : '') + (s.level >= r.level && !r.unlocked ? ' is-lockpass' : '');
      return '<li class="' + cls + '"><span class="ms-road__lvl">' + r.level + '</span>' +
        '<span class="ms-road__prev ms-light">' + preview(r) + '</span><span class="ms-road__title">' + esc(r.title) + '</span>' +
        '<span class="ms-road__tag">' + (r.unlocked ? T('получено') : (r.track === 'pass' ? T('пропуск') : T('бесплатно'))) + '</span></li>';
    }).join('') + '</ol>';
    return '<section class="ms-card ms-season"><div class="ms-season__top">' +
      '<div class="ms-season__lvl" aria-label="' + T('Уровень сезона') + '"><span>' + T('уровень') + '</span><b>' + s.level + '</b></div>' +
      '<div class="ms-season__main"><h2>' + esc(s.title) + '</h2>' +
      '<div class="small muted">' + T('до') + ' ' + esc(s.ends) + ' · ' + T('всего уровней') + ': ' + s.levels + '</div>' +
      '<div class="ms-progress ms-progress--lg" aria-label="' + T('Прогресс уровня') + '"><span style="width:' + pct + '%"></span></div>' +
      '<div class="small">' + (max ? T('Максимальный уровень!') : s.xp_in_level + ' / ' + s.xp_per_level + ' ' + T('опыта до уровня') + ' ' + (s.level + 1)) + '</div></div>' +
      nextRewardHtml(s) + '</div>' +
      '<div class="ms-howxp"><span class="ms-howxp__title">' + T('Как получить опыт') + x2 + '</span>' +
      '<span class="ms-chip">⚄ ' + T('партия') + ' <b>+40</b></span><span class="ms-chip">♛ ' + T('победа') + ' <b>+60</b></span>' +
      '<span class="ms-chip">☺ ' + T('с людьми') + ' <b>+20</b></span><span class="ms-chip">✓ ' + T('задания') + ' <b>+120…800</b></span>' +
      '<span class="ms-chip">☀ ' + T('вход каждый день') + ' <b>+20…150</b></span>' +
      '<span class="small muted">' + T('Каждые') + ' ' + s.xp_per_level + ' ' + T('опыта — новый уровень, на уровнях открываются награды.') + '</span></div>' +
      road +
      '<div class="ms-season__foot">' + (s.has_pass ? '<span class="ms-pill ms-pill--amber">' + T('Пропуск активен') + '</span>'
        : (pass ? '<span class="small muted">' + T('Пропуск открывает янтарные награды дорожки.') + '</span><button type="button" class="ms-btn ms-btn--amber" data-buy="' + esc(pass.code) + '">' + T('Купить пропуск за ') + esc(pass.price_text) + '</button>' : '')) +
      '</div></section>';
  }

  // ---------- задания: карточки-квесты ----------

  var QI = { games: '⚄', wins: '♛', buys: '⌂', forks: '⑂', builds: '⚒', auctions: '⚖', trades: '⇄', earned: '₽' };

  function questCard(q) {
    var n = Math.min(q.progress, q.goal);
    var bar = q.goal <= 10
      ? '<span class="ms-qsteps">' + Array.apply(null, Array(q.goal)).map(function (_, i) { return '<i class="' + (i < n ? 'is-on' : '') + '"></i>'; }).join('') + '</span>'
      : '<span class="ms-progress"><span style="width:' + Math.round(n * 100 / q.goal) + '%"></span></span>';
    return '<li class="ms-qcard' + (q.done ? ' is-done' : '') + '"><span class="ms-qcard__icon" aria-hidden="true">' + (QI[q.metric] || '★') + '</span>' +
      '<div class="ms-qcard__body"><b>' + esc(q.title) + '</b>' + bar + '<span class="small muted">' + n + T(' из ') + q.goal + '</span></div>' +
      '<div class="ms-qcard__side"><span class="ms-xpcoin">+' + q.xp + '</span>' +
      (q.done ? '<span class="ms-qcard__stamp">' + T('Готово') + ' ✓</span>' : '<a class="ms-btn ms-btn--sm ms-btn--primary" href="/game/new">' + T('Играть') + '</a>') + '</div></li>';
  }

  function questBoard(title, block) {
    if (!block) return '';
    var done = block.items.filter(function (q) { return q.done; }).length;
    return '<div class="ms-qboard"><div class="ms-qboard__head"><h3>' + esc(title) + '</h3>' +
      '<span class="ms-pill' + (done === block.items.length ? ' ms-pill--ok' : '') + '">' + done + T(' из ') + block.items.length + '</span>' +
      '<span class="ms-countdown ms-countdown--sm" data-timer="' + esc(block.resets_at) + '">↻ <b>' + esc(left(block.resets_at)) + '</b></span></div>' +
      '<ul class="ms-qlist">' + block.items.map(questCard).join('') + '</ul></div>';
  }

  function questsHtml(q) {
    return '<section class="ms-quests-sec"><div class="ms-shophead"><div><h2>' + T('Задания сезона') + '</h2>' +
      '<div class="small muted">' + T('Выполняйте в любых партиях — опыт придёт сам.') + '</div></div>' +
      '<a class="ms-btn ms-btn--primary" href="/game/new">' + T('Играть') + '</a></div>' +
      '<div class="ms-qboards">' + questBoard(T('Задания дня'), q.daily) + questBoard(T('Задания недели'), q.weekly) + '</div></section>';
  }

  function archiveHtml(s) {
    if (!s.archive || !s.archive.length) return '';
    return '<div class="ms-card"><h2>' + T('Прошлые сезоны') + '</h2><p class="small muted">' + T('Награды прошлых сезонов остаются у вас навсегда.') + '</p>' +
      s.archive.map(function (a) {
        return '<div class="ms-archive"><b>' + esc(a.title) + '</b> <span class="small muted">' + T('уровень') + ' ' + a.level + T(' из ') + a.levels + (a.has_pass ? T(' · с пропуском') : '') + '</span>' +
          '<div class="ms-track">' + (a.rewards.length ? a.rewards.map(function (r) {
            return '<div class="ms-reward' + (r.track === 'pass' ? ' is-pass' : '') + '">' + preview(r) + '<span>' + esc(r.title) + '</span></div>';
          }).join('') : '<span class="small muted">' + T('Наград не получено.') + '</span>') + '</div></div>';
      }).join('') + '</div>';
  }

  function render() {
    var html = offersHtml() + catalogHtml() + seasonHtml();
    if (data.season.quests) html += questsHtml(data.season.quests);
    html += collectionHtml() + archiveHtml(data.season);
    if (data.orders && data.orders.length) {
      html += '<section class="ms-card" id="ms-orders"><h3 style="margin-bottom:6px">' + T('Мои заказы') + '</h3><div class="ms-tables">' +
        data.orders.map(orderRow).join('') + '</div>' +
        '<p class="small muted" style="margin-top:8px">' + T('Вернуть деньги можно в течение 14 дней, пока предмет у вас в профиле.') +
        (data.legal ? ' <a href="/refunds">' + T('Условия возврата') + '</a>' : '') + '</p></section>';
    }
    app.innerHTML = html;
  }

  // Таймеры обновления: раз в 30 секунд; когда подборка сменилась — перезагружаем витрину.
  setInterval(function () {
    var expired = false;
    app.querySelectorAll('[data-timer]').forEach(function (el) {
      var iso = el.getAttribute('data-timer');
      if (new Date(iso) - Date.now() <= 0) expired = true;
      var b = el.querySelector('b');
      if (b) b.textContent = left(iso);
    });
    if (expired && !reloading) { reloading = true; reload().then(function () { reloading = false; }, function () { reloading = false; }); }
  }, 30000);
  var reloading = false;

  var ST = { pending: T('ожидает оплаты'), paid: T('оплачен'), failed: T('не прошёл'), cancelled: T('отменён'), refunded: T('возвращён') };
  var RS = { requested: T('возврат на рассмотрении'), declined: T('в возврате отказано'), done: T('деньги возвращены') };

  function orderRow(o) {
    var pill = o.status === 'paid' ? ' ms-pill--ok' : (o.status === 'failed' ? ' ms-pill--red' : (o.status === 'refunded' ? ' ms-pill--indigo' : ''));
    var more = [];
    if (o.method) more.push('<span class="muted">' + (o.method === 'sbp' ? T('СБП') : T('карта')) + '</span>');
    if (o.fail_reason && o.status !== 'paid') more.push('<span class="muted">' + esc(T(o.fail_reason)) + '</span>');
    (o.receipts || []).forEach(function (k) {
      more.push('<a href="/shop/receipt/' + esc(o.id) + '/' + esc(k) + '">' + (k === 'income' ? T('Чек') : T('Чек возврата')) + '</a>');
    });
    if (o.refund_status) {
      more.push('<span class="ms-pill' + ({ declined: ' ms-pill--red', done: ' ms-pill--ok' }[o.refund_status] || ' ms-pill--amber') + '">' + esc(RS[o.refund_status] || o.refund_status) +
        (o.refund_amount_text && o.refund_status !== 'declined' ? ' · ' + esc(o.refund_amount_text) : '') + '</span>');
      if (o.refund_note) more.push('<span class="muted">' + esc(o.refund_note) + '</span>');
    }
    if (o.status === 'pending') more.push('<a href="/pay/emulator/' + esc(o.id) + '">' + T('Перейти к оплате') + '</a>');
    if (o.refund) more.push('<button type="button" class="ms-linkbtn" data-refund="' + esc(o.id) + '">' + T('Вернуть деньги') + ' (' + esc(o.refund.amount_text) + ')</button>');
    return '<div class="ms-order" data-order="' + esc(o.id) + '"><span>' + esc(o.title) + '</span><span>' + esc(o.amount_text) + '</span>' +
      '<span class="ms-pill' + pill + '">' + esc(ST[o.status] || o.status) + '</span>' +
      (more.length ? '<div class="ms-order__more">' + more.join('') + '</div>' : '') + '</div>';
  }

  function refundForm(row, id, label) {
    if (row.querySelector('form')) return;
    var f = document.createElement('form');
    f.className = 'ms-order__refund';
    f.innerHTML = '<input type="text" maxlength="300" required placeholder="' + T('Почему хотите вернуть деньги?') + '" aria-label="' + T('Причина возврата') + '">' +
      '<button class="ms-btn ms-btn--sm ms-btn--primary">' + esc(label) + '</button>' +
      '<button type="button" class="ms-btn ms-btn--sm ms-btn--ghost" data-close>' + T('Отмена') + '</button>';
    row.appendChild(f);
    f.querySelector('input').focus();
    f.addEventListener('click', function (ev) { if (ev.target.closest('[data-close]')) f.remove(); });
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
      api('POST', '/api/v1/shop/orders/' + id + '/refund', { reason: f.querySelector('input').value })
        .then(function () { toast(T('Заявка отправлена. Ответ придёт сюда, обычно в течение 1–3 дней.')); return reload(); })
        .catch(function (e) { toast(e.message, true); f.querySelectorAll('button').forEach(function (b) { b.disabled = false; }); });
    });
  }

  function reload() {
    return api('GET', '/api/v1/shop').then(function (d) { data = d; render(); });
  }

  app.addEventListener('click', function (ev) {
    var tab = ev.target.closest('[data-cat],[data-col],[data-filter],[data-more]');
    if (tab) {
      if (tab.hasAttribute('data-cat')) { ui.cat = tab.getAttribute('data-cat'); ui.shown = PAGE; }
      else if (tab.hasAttribute('data-col')) ui.col = tab.getAttribute('data-col');
      else if (tab.hasAttribute('data-filter')) { ui.filter = tab.getAttribute('data-filter'); ui.shown = PAGE; }
      else ui.shown += PAGE;
      render();
      return;
    }
    var rf = ev.target.closest('[data-refund]');
    if (rf) { refundForm(rf.closest('.ms-order'), rf.getAttribute('data-refund'), T('Отправить заявку')); return; }
    var b = ev.target.closest('[data-buy],[data-equip]');
    if (!b) return;
    b.disabled = true;
    if (b.hasAttribute('data-equip')) {
      api('POST', '/api/v1/shop/equip', { code: b.getAttribute('data-equip') })
        .then(function () {
          var k = (data.items.filter(function (i) { return i.code === b.getAttribute('data-equip'); })[0] || {}).kind;
          toast(k === 'frame' ? T('Готово: аватар в шапке обновится сейчас') : T('Готово: появится в следующей партии'));
          if (k === 'frame') setTimeout(function () { location.reload(); }, 900);
          return reload();
        })
        .catch(function (e) { toast(e.message, true); b.disabled = false; });
      return;
    }
    api('POST', '/api/v1/shop/orders', { item_code: b.getAttribute('data-buy'), idempotency_key: key() })
      .then(function (o) { location.href = o.pay_url; })
      .catch(function (e) { toast(e.message, true); b.disabled = false; });
  });

  // Возврат с платёжной страницы: ждём вебхук и показываем итог.
  var orderId = new URLSearchParams(location.search).get('order');
  if (orderId && /^[0-9a-f-]{36}$/.test(orderId)) {
    var tries = 0;
    var check = function () {
      api('GET', '/api/v1/shop/orders/' + orderId).then(function (o) {
        if (o.status === 'paid') { toast(T('Покупка прошла: ') + o.title); reload(); }
        else if (o.status === 'pending' && tries++ < 10) setTimeout(check, 1000);
        else if (o.status === 'cancelled') { toast(T('Оплата отменена: ') + o.title, true); reload(); }
        else if (o.status !== 'pending') { toast(T('Оплата не прошла: ') + (o.fail_reason ? T(o.fail_reason) : o.title), true); reload(); }
        history.replaceState(null, '', '/shop');
      }).catch(function () {});
    };
    check();
  }

  render();
  // Серия входов: после награды обновляем витрину — вырос опыт сезона.
  if (window.MSStreak) window.MSStreak.mount(document.getElementById('ms-streak'), data.streak, { onClaim: function () { reload(); } });
})();
