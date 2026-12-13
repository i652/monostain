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

  function action(it) {
    if (it.equipped) return ('<button type="button" class="ms-btn" disabled>' + T('Надето') + '</button>');
    if (it.owned) return '<button type="button" class="ms-btn ms-btn--primary" data-equip="' + esc(it.code) + (T('">Надеть') + '</button>');
    if (it.price) return '<button type="button" class="ms-btn ms-btn--amber" data-buy="' + esc(it.code) + T('">Купить за ') + esc(it.price_text) + '</button>';
    if (it.plus) return ('<button type="button" class="ms-btn" disabled>' + T('С подпиской «Моностейн+»') + '</button>');
    return ('<button type="button" class="ms-btn" disabled>' + T('Награда сезона') + '</button>');
  }

  var SECTIONS = [['token', T('Фишки')], ['dice', T('Кубики')], ['theme', T('Темы поля (видите только вы)')], ['frame', T('Рамки профиля')]];

  function resetText(iso) {
    var ms = new Date(iso) - Date.now();
    if (!(ms > 0)) return T('скоро');
    var h = Math.floor(ms / 3600000);
    return h >= 24 ? Math.floor(h / 24) + T(' д ') + (h % 24) + T(' ч') : h + T(' ч ') + Math.floor(ms % 3600000 / 60000) + T(' мин');
  }

  function questList(title, block) {
    if (!block) return '';
    return '<div class="ms-card ms-form"><h3>' + esc(title) + ('</h3><div class="small muted">' + T('обновятся через') + ' ') + esc(resetText(block.resets_at)) + '</div>' +
      '<div class="ms-quests">' + block.items.map(function (q) {
        var pct = Math.round(Math.min(q.progress, q.goal) * 100 / q.goal);
        return '<div class="ms-quest' + (q.done ? ' is-done' : '') + '"><div class="ms-quest__head"><span>' + esc(q.title) + '</span>' +
          '<span class="ms-pill' + (q.done ? ' ms-pill--amber' : '') + '">' + (q.done ? T('выполнено') : '+' + q.xp + T(' опыта')) + '</span></div>' +
          '<div class="ms-progress" aria-label="' + esc(q.title) + '"><span style="width:' + pct + '%"></span></div>' +
          '<div class="small muted">' + Math.min(q.progress, q.goal) + T(' из ') + q.goal + '</div></div>';
      }).join('') + '</div></div>';
  }

  function questsHtml(q) {
    return ('<section><h3 style="margin:8px 0">' + T('Задания сезона') + '</h3><div class="ms-form__row" style="align-items:stretch">') +
      questList(T('Ежедневные'), q.daily) + questList(T('Еженедельные'), q.weekly) + '</div></section>';
  }

  function render() {
    var s = data.season;
    var pct = Math.round(s.xp_in_level * 100 / s.xp_per_level);
    var pass = data.items.filter(function (i) { return i.kind === 'pass'; })[0];
    var plus = data.items.filter(function (i) { return i.kind === 'subscription'; })[0];
    var html = '<div class="ms-form__row" style="align-items:stretch">' +
      '<div class="ms-card ms-form"><h2>' + esc(s.title) + '</h2>' +
      ('<div class="small muted">' + T('до') + ' ') + esc(s.ends) + (' ' + T('· уровень') + ' <b>') + s.level + ('</b> ' + T('из') + ' ') + s.levels + ' · ' + s.xp + (' ' + T('опыта') + '</div>') +
      ('<div class="ms-progress" aria-label="' + T('Прогресс уровня') + '"><span style="width:') + pct + '%"></span></div>' +
      ('<div class="small muted">' + T('Опыт за партии: 40 за участие, +60 за победу, +20 за игру с людьми, плюс задания ниже. С подпиской — вдвое больше.') + '</div>') +
      '<div class="ms-track">' + s.rewards.map(function (r) {
        return '<div class="ms-reward' + (r.track === 'pass' ? ' is-pass' : '') + (r.unlocked ? '' : ' is-locked') + '">' +
          ('<span class="small muted">' + T('ур.') + ' ') + r.level + ' · ' + (r.track === 'pass' ? T('пропуск') : T('бесплатно')) + '</span>' +
          preview(r) + '<span>' + esc(r.title) + '</span>' + (r.unlocked ? ('<span class="ms-pill ms-pill--amber">' + T('получено') + '</span>') : '') + '</div>';
      }).join('') + '</div>' +
      (s.has_pass ? ('<span class="ms-pill ms-pill--amber">' + T('Пропуск активен') + '</span>')
        : (pass ? '<button type="button" class="ms-btn ms-btn--amber" data-buy="' + esc(pass.code) + T('">Купить пропуск за ') + esc(pass.price_text) + '</button>' : '')) +
      '</div>' +
      ('<div class="ms-card ms-form"><h2>' + T('Моностейн+') + '</h2>') +
      '<div class="small">' + esc(plus ? plus.desc : '') + '</div>' +
      (data.has_plus ? ('<span class="ms-pill ms-pill--indigo">' + T('Активна до') + ' ') + esc(String(data.plus_until).slice(0, 10)) + '</span>' : '') +
      (plus ? '<button type="button" class="ms-btn ms-btn--primary" data-buy="' + esc(plus.code) + '">' + (data.has_plus ? T('Продлить') : T('Оформить')) + T(' за ') + esc(plus.price_text) + (' ' + T('/ 30 дней') + '</button>') : '') +
      '</div></div>';
    if (s.quests) html += questsHtml(s.quests);
    if (s.archive && s.archive.length) {
      html += ('<div class="ms-card"><h2>' + T('Прошлые сезоны') + '</h2><p class="small muted">' + T('Награды прошлых сезонов остаются у вас навсегда.') + '</p>') +
        s.archive.map(function (a) {
          return '<div class="ms-archive"><b>' + esc(a.title) + ('</b> <span class="small muted">' + T('уровень') + ' ') + a.level + T(' из ') + a.levels + (a.has_pass ? T(' · с пропуском') : '') + '</span>' +
            '<div class="ms-track">' + (a.rewards.length ? a.rewards.map(function (r) {
              return '<div class="ms-reward' + (r.track === 'pass' ? ' is-pass' : '') + '">' + preview(r) + '<span>' + esc(r.title) + '</span></div>';
            }).join('') : ('<span class="small muted">' + T('Наград не получено.') + '</span>')) + '</div></div>';
        }).join('') + '</div>';
    }
    SECTIONS.forEach(function (sec) {
      var list = data.items.filter(function (i) { return i.kind === sec[0]; });
      html += '<section><h3 style="margin:8px 0">' + esc(sec[1]) + '</h3><div class="ms-shop__grid">' + list.map(function (it) {
        return '<div class="ms-card ms-item"><div class="ms-item__prev ms-light">' + preview(it) + '</div>' +
          '<div><div class="ms-item__title">' + esc(it.title) + '</div><div class="small muted">' + esc(it.desc) + '</div></div>' + action(it) + '</div>';
      }).join('') + '</div></section>';
    });
    if (data.orders && data.orders.length) {
      html += '<section class="ms-card" id="ms-orders"><h3 style="margin-bottom:6px">' + T('Мои заказы') + '</h3><div class="ms-tables">' +
        data.orders.map(orderRow).join('') + '</div>' +
        '<p class="small muted" style="margin-top:8px">' + T('Вернуть деньги можно в течение 14 дней, пока предмет у вас в профиле.') +
        (data.legal ? ' <a href="/refunds">' + T('Условия возврата') + '</a>' : '') + '</p></section>';
    }
    app.innerHTML = html;
  }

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
    var rf = ev.target.closest('[data-refund]');
    if (rf) { refundForm(rf.closest('.ms-order'), rf.getAttribute('data-refund'), T('Отправить заявку')); return; }
    var b = ev.target.closest('[data-buy],[data-equip]');
    if (!b) return;
    b.disabled = true;
    if (b.hasAttribute('data-equip')) {
      api('POST', '/api/v1/shop/equip', { code: b.getAttribute('data-equip') })
        .then(function () { toast(T('Готово: появится в следующей партии')); return reload(); })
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
