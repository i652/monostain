/* Моностейн: обмен оформлением с друзьями — предложение и ответы. */
(function () {
  'use strict';

  var app = document.getElementById('ms-trades-app');
  if (!app) return;
  var data = JSON.parse(document.getElementById('ms-trades-data').textContent || '{}');
  var KIND = { token: T('фишка'), dice: T('кубики'), theme: T('тема'), frame: T('рамка') };
  var STATUS = { open: [T('ждёт ответа'), 'ms-pill ms-pill--amber'], accepted: [T('состоялся'), 'ms-pill ms-pill--indigo'], declined: [T('отклонён'), 'ms-pill'],
    cancelled: [T('отменён'), 'ms-pill'], failed: [T('не состоялся'), 'ms-pill ms-pill--red'] };
  var friendItems = [];

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function api(method, url, body) {
    var o = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body !== undefined) { o.headers['Content-Type'] = 'application/json'; o.body = JSON.stringify(body); }
    return fetch(url, o).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok) throw new Error(d.error || (T('Ошибка ') + r.status)); return d; });
    });
  }

  function chip(it, name, disabled, note) {
    return '<label class="ms-trade-item' + (disabled ? ' is-off' : '') + '"><input type="checkbox" name="' + name + '" value="' + esc(it.code) + '"' + (disabled ? ' disabled' : '') + '>' +
      '<span class="ms-trade-item__glyph" aria-hidden="true">' + esc(it.glyph || '◇') + '</span>' +
      '<span><b>' + esc(it.title) + '</b><span class="small muted"> · ' + esc(KIND[it.kind] || it.kind) + (note ? ' · ' + esc(note) : '') + '</span></span></label>';
  }

  function render() {
    var blocked = !!data.blocker;
    var mine = data.items || [];
    var html = '';
    if (!blocked) {
      html += '<form class="ms-card ms-form" id="ms-trade-form">' +
        ('<h2>' + T('Новое предложение') + '</h2>') +
        (data.friends.length ? ('<label class="ms-field">' + T('С кем меняемся') + ' <select name="to" id="ms-trade-to"><option value="">' + T('— выберите друга —') + '</option>') +
          data.friends.map(function (f) { return '<option value="' + f.id + '">' + esc(f.nickname) + '</option>'; }).join('') + '</select></label>'
          : ('<p class="small muted">' + T('Сначала') + ' <a href="/friends">' + T('добавьте друзей') + '</a>.</p>')) +
        ('<div class="ms-form__row" style="align-items:start"><div><h3>' + T('Вы отдаёте') + '</h3><div class="ms-trade-list">') +
        (mine.length ? mine.map(function (it) { return chip(it, 'give', !it.ready, it.ready ? '' : T('можно с ') + it.ready_at); }).join('')
          : ('<p class="small muted">' + T('Купленного оформления пока нет.') + '</p>')) + '</div></div>' +
        ('<div><h3>' + T('Вы получаете') + '</h3><div class="ms-trade-list" id="ms-trade-get"><p class="small muted">' + T('Выберите друга.') + '</p></div></div></div>') +
        ('<button type="submit" class="ms-btn ms-btn--primary">' + T('Предложить обмен') + '</button><p class="small" id="ms-trade-msg" role="status"></p></form>');
    }
    var trades = data.trades || [];
    html += ('<div class="ms-card"><h2 style="margin-bottom:8px">' + T('Предложения') + '</h2>') + (trades.length ? '<div class="ms-mod-list">' + trades.map(function (t) {
      var st = STATUS[t.status] || [t.status, 'ms-pill'];
      var acts = '';
      if (t.status === 'open' && t.incoming) acts = '<button type="button" class="ms-btn ms-btn--sm ms-btn--primary" data-act="accept" data-id="' + t.id + (T('">Принять') + '</button>') +
        '<button type="button" class="ms-btn ms-btn--sm" data-act="decline" data-id="' + t.id + (T('">Отказаться') + '</button>');
      if (t.status === 'open' && !t.incoming) acts = '<button type="button" class="ms-btn ms-btn--sm ms-btn--ghost" data-act="cancel" data-id="' + t.id + (T('">Отменить') + '</button>');
      return '<div class="ms-mod-item"><div class="ms-topbar"><b>' + (t.incoming ? T('От ') : T('Для ')) + esc(t.partner) + '</b><span class="small muted">' + esc(t.created_at) + '</span>' +
        '<span class="' + st[1] + '">' + st[0] + '</span></div>' +
        ('<div class="small">' + T('Вы отдаёте:') + ' <b>') + esc(t.i_give.join(', ')) + ('</b> ' + T('· получаете:') + ' <b>') + esc(t.i_get.join(', ')) + '</b></div>' +
        (t.note ? '<div class="small muted">' + esc(t.note) + '</div>' : '') +
        (acts ? '<div class="ms-action__row">' + acts + '</div>' : '') + '</div>';
    }).join('') + '</div>' : ('<p class="small muted">' + T('Предложений пока нет.') + '</p>')) + '</div>';
    app.innerHTML = html;
  }

  app.addEventListener('change', function (ev) {
    if (ev.target.id !== 'ms-trade-to') return;
    var box = document.getElementById('ms-trade-get');
    var id = ev.target.value;
    if (!id) { box.innerHTML = ('<p class="small muted">' + T('Выберите друга.') + '</p>'); return; }
    box.innerHTML = ('<p class="small muted">' + T('Загружаем…') + '</p>');
    api('GET', '/api/v1/trades/items/' + id).then(function (d) {
      friendItems = d.items || [];
      box.innerHTML = friendItems.length ? friendItems.map(function (it) { return chip(it, 'get', false, ''); }).join('')
        : ('<p class="small muted">' + T('У друга нет вещей, готовых к обмену.') + '</p>');
    }).catch(function (e) { box.textContent = e.message; });
  });

  app.addEventListener('submit', function (ev) {
    if (ev.target.id !== 'ms-trade-form') return;
    ev.preventDefault();
    var f = ev.target;
    var pick = function (n) { return Array.prototype.map.call(f.querySelectorAll('input[name="' + n + '"]:checked'), function (i) { return i.value; }); };
    var msg = document.getElementById('ms-trade-msg');
    api('POST', '/api/v1/trades', { to: parseInt(f.to.value, 10) || 0, give: pick('give'), get: pick('get') })
      .then(function () { location.reload(); })
      .catch(function (e) { msg.textContent = e.message; msg.className = 'small ms-error-text'; });
  });

  app.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-act]');
    if (!b) return;
    b.disabled = true;
    api('POST', '/api/v1/trades/' + b.getAttribute('data-id') + '/' + b.getAttribute('data-act'), {})
      .then(function () { location.reload(); })
      .catch(function (e) { b.disabled = false; b.textContent = e.message; });
  });

  render();
})();
