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
        if (!r.ok) throw new Error(d.error || ('Ошибка ' + r.status));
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
    if (it.kind === 'token') return '<span class="ms-token-prev">' + esc(it.glyph || 'И') + '</span>';
    if (it.kind === 'dice') return '<span class="ms-dice"><span class="ms-die ms-die--' + esc(it.style) + '">5</span><span class="ms-die ms-die--' + esc(it.style) + '">2</span></span>';
    if (it.kind === 'theme') return '<span class="ms-theme-prev ms-theme-' + esc(it.style) + '"><span></span><span></span><span></span><span></span><span></span><span></span></span>';
    if (it.kind === 'frame') return '<span class="ms-frame-prev ms-frame--' + esc(it.style) + '"></span>';
    return '';
  }

  function action(it) {
    if (it.equipped) return '<button type="button" class="ms-btn" disabled>Надето</button>';
    if (it.owned) return '<button type="button" class="ms-btn ms-btn--primary" data-equip="' + esc(it.code) + '">Надеть</button>';
    if (it.price) return '<button type="button" class="ms-btn ms-btn--amber" data-buy="' + esc(it.code) + '">Купить за ' + esc(it.price_text) + '</button>';
    if (it.plus) return '<button type="button" class="ms-btn" disabled>С подпиской «Моностейн+»</button>';
    return '<button type="button" class="ms-btn" disabled>Награда сезона</button>';
  }

  var SECTIONS = [['token', 'Фишки'], ['dice', 'Кубики'], ['theme', 'Темы поля (видите только вы)'], ['frame', 'Рамки профиля']];

  function resetText(iso) {
    var ms = new Date(iso) - Date.now();
    if (!(ms > 0)) return 'скоро';
    var h = Math.floor(ms / 3600000);
    return h >= 24 ? Math.floor(h / 24) + ' д ' + (h % 24) + ' ч' : h + ' ч ' + Math.floor(ms % 3600000 / 60000) + ' мин';
  }

  function questList(title, block) {
    if (!block) return '';
    return '<div class="ms-card ms-form"><h3>' + esc(title) + '</h3><div class="small muted">обновятся через ' + esc(resetText(block.resets_at)) + '</div>' +
      '<div class="ms-quests">' + block.items.map(function (q) {
        var pct = Math.round(Math.min(q.progress, q.goal) * 100 / q.goal);
        return '<div class="ms-quest' + (q.done ? ' is-done' : '') + '"><div class="ms-quest__head"><span>' + esc(q.title) + '</span>' +
          '<span class="ms-pill' + (q.done ? ' ms-pill--amber' : '') + '">' + (q.done ? 'выполнено' : '+' + q.xp + ' опыта') + '</span></div>' +
          '<div class="ms-progress" aria-label="' + esc(q.title) + '"><span style="width:' + pct + '%"></span></div>' +
          '<div class="small muted">' + Math.min(q.progress, q.goal) + ' из ' + q.goal + '</div></div>';
      }).join('') + '</div></div>';
  }

  function questsHtml(q) {
    return '<section><h3 style="margin:8px 0">Задания сезона</h3><div class="ms-form__row" style="align-items:stretch">' +
      questList('Ежедневные', q.daily) + questList('Еженедельные', q.weekly) + '</div></section>';
  }

  function render() {
    var s = data.season;
    var pct = Math.round(s.xp_in_level * 100 / s.xp_per_level);
    var pass = data.items.filter(function (i) { return i.kind === 'pass'; })[0];
    var plus = data.items.filter(function (i) { return i.kind === 'subscription'; })[0];
    var html = '<div class="ms-form__row" style="align-items:stretch">' +
      '<div class="ms-card ms-form"><h2>' + esc(s.title) + '</h2>' +
      '<div class="small muted">до ' + esc(s.ends) + ' · уровень <b>' + s.level + '</b> из ' + s.levels + ' · ' + s.xp + ' опыта</div>' +
      '<div class="ms-progress" aria-label="Прогресс уровня"><span style="width:' + pct + '%"></span></div>' +
      '<div class="small muted">Опыт за партии: 40 за участие, +60 за победу, +20 за игру с людьми, плюс задания ниже. С подпиской — вдвое больше.</div>' +
      '<div class="ms-track">' + s.rewards.map(function (r) {
        return '<div class="ms-reward' + (r.track === 'pass' ? ' is-pass' : '') + (r.unlocked ? '' : ' is-locked') + '">' +
          '<span class="small muted">ур. ' + r.level + ' · ' + (r.track === 'pass' ? 'пропуск' : 'бесплатно') + '</span>' +
          preview(r) + '<span>' + esc(r.title) + '</span>' + (r.unlocked ? '<span class="ms-pill ms-pill--amber">получено</span>' : '') + '</div>';
      }).join('') + '</div>' +
      (s.has_pass ? '<span class="ms-pill ms-pill--amber">Пропуск активен</span>'
        : (pass ? '<button type="button" class="ms-btn ms-btn--amber" data-buy="' + esc(pass.code) + '">Купить пропуск за ' + esc(pass.price_text) + '</button>' : '')) +
      '</div>' +
      '<div class="ms-card ms-form"><h2>Моностейн+</h2>' +
      '<div class="small">' + esc(plus ? plus.desc : '') + '</div>' +
      (data.has_plus ? '<span class="ms-pill ms-pill--indigo">Активна до ' + esc(String(data.plus_until).slice(0, 10)) + '</span>' : '') +
      (plus ? '<button type="button" class="ms-btn ms-btn--primary" data-buy="' + esc(plus.code) + '">' + (data.has_plus ? 'Продлить' : 'Оформить') + ' за ' + esc(plus.price_text) + ' / 30 дней</button>' : '') +
      '</div></div>';
    if (s.quests) html += questsHtml(s.quests);
    if (s.archive && s.archive.length) {
      html += '<div class="ms-card"><h2>Прошлые сезоны</h2><p class="small muted">Награды прошлых сезонов остаются у вас навсегда.</p>' +
        s.archive.map(function (a) {
          return '<div class="ms-archive"><b>' + esc(a.title) + '</b> <span class="small muted">уровень ' + a.level + ' из ' + a.levels + (a.has_pass ? ' · с пропуском' : '') + '</span>' +
            '<div class="ms-track">' + (a.rewards.length ? a.rewards.map(function (r) {
              return '<div class="ms-reward' + (r.track === 'pass' ? ' is-pass' : '') + '">' + preview(r) + '<span>' + esc(r.title) + '</span></div>';
            }).join('') : '<span class="small muted">Наград не получено.</span>') + '</div></div>';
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
      var ST = { pending: 'ожидает оплаты', paid: 'оплачен', failed: 'ошибка', cancelled: 'отменён', refunded: 'возврат' };
      html += '<section class="ms-card"><h3 style="margin-bottom:6px">Мои заказы</h3><div class="ms-tables">' + data.orders.map(function (o) {
        return '<div class="ms-table-row" style="grid-template-columns:1fr auto auto"><span>' + esc(o.title) + '</span><span>' + esc(o.amount_text) + '</span>' +
          '<span class="ms-pill' + (o.status === 'paid' ? ' ms-pill--amber' : '') + '">' + esc(ST[o.status] || o.status) + '</span></div>';
      }).join('') + '</div></section>';
    }
    app.innerHTML = html;
  }

  function reload() {
    return api('GET', '/api/v1/shop').then(function (d) { data = d; render(); });
  }

  app.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-buy],[data-equip]');
    if (!b) return;
    b.disabled = true;
    if (b.hasAttribute('data-equip')) {
      api('POST', '/api/v1/shop/equip', { code: b.getAttribute('data-equip') })
        .then(function () { toast('Готово: появится в следующей партии'); return reload(); })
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
        if (o.status === 'paid') { toast('Покупка прошла: ' + o.title); reload(); }
        else if (o.status === 'pending' && tries++ < 10) setTimeout(check, 1000);
        else if (o.status !== 'pending') toast('Оплата не прошла: ' + o.title, true);
        history.replaceState(null, '', '/shop');
      }).catch(function () {});
    };
    check();
  }

  render();
  // Серия входов: после награды обновляем витрину — вырос опыт сезона.
  if (window.MSStreak) window.MSStreak.mount(document.getElementById('ms-streak'), data.streak, { onClaim: function () { reload(); } });
})();
