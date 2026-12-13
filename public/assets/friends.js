/* Друзья: список с онлайн-статусом, заявки, приглашение за стол. */
(function () {
  'use strict';
  var app = document.getElementById('ms-friends-app');
  if (!app) return;
  var data = JSON.parse(document.getElementById('ms-friends-data').textContent || '{}');
  var msg = document.getElementById('ms-friend-msg');

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  function api(method, url, body) {
    return fetch(url, {
      method: method, credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: body ? JSON.stringify(body) : undefined
    }).then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || T('Ошибка')); return d; }); });
  }
  function row(f, actions) {
    var status = f.online ? ('<span class="ms-pill ms-pill--amber">' + T('на сайте') + '</span>') : ('<span class="ms-pill">' + T('не в сети') + '</span>');
    if (f.game) {
      status += ' <a class="small" href="/game/' + esc(f.game.id) + '">' + (f.game.status === 'waiting' ? T('ждёт игроков за столом') : T('в партии — смотреть')) + '</a>';
    }
    return '<div class="ms-table-row"><div><b>' + esc(f.nickname) + ('</b> <span class="small muted">' + T('рейтинг') + ' ') + f.rating + '</span>' +
      '<div class="small">' + status + '</div></div><div class="ms-action__row">' + actions + '</div></div>';
  }
  function btn(label, act, id, cls) {
    return '<button type="button" class="ms-btn ms-btn--sm ' + (cls || '') + '" data-act="' + act + '" data-id="' + id + '">' + label + '</button>';
  }
  function render() {
    var html = '';
    if (data.invites && data.invites.length) {
      html += ('<section class="ms-card"><h2>' + T('Зовут за стол') + '</h2><div class="ms-tables">') + data.invites.map(function (i) {
        return '<div class="ms-table-row"><div><b>' + esc(i.from || T('Игрок')) + ('</b> ' + T('приглашает вас в партию') + '</div>') +
          '<a class="ms-btn ms-btn--sm ms-btn--amber" href="/game/' + esc(i.game_id) + '?invite=' + esc(i.token) + (T('">Сесть за стол') + '</a></div>');
      }).join('') + '</div></section>';
    }
    if (data.incoming.length) {
      html += ('<section class="ms-card"><h2>' + T('Заявки в друзья') + '</h2><div class="ms-tables">') + data.incoming.map(function (f) {
        return row(f, btn(T('Принять'), 'accept', f.id, 'ms-btn--primary') + btn(T('Отклонить'), 'remove', f.id));
      }).join('') + '</div></section>';
    }
    html += ('<section class="ms-card"><h2>' + T('Друзья') + '</h2>') + (data.friends.length ? '<div class="ms-tables">' + data.friends.map(function (f) {
      return row(f, btn(T('Позвать за стол'), 'invite', f.id, 'ms-btn--amber') + btn(T('Удалить'), 'remove', f.id, 'ms-btn--ghost'));
    }).join('') + '</div>' : ('<p class="muted">' + T('Пока никого. Добавьте по нику или после партии кнопкой «В друзья».') + '</p>')) + '</section>';
    if (data.outgoing.length) {
      html += ('<section class="ms-card"><h2>' + T('Ждут ответа') + '</h2><div class="ms-tables">') + data.outgoing.map(function (f) {
        return row(f, btn(T('Отменить'), 'remove', f.id, 'ms-btn--ghost'));
      }).join('') + '</div></section>';
    }
    app.innerHTML = html;
  }
  function reload() { return api('GET', '/api/v1/friends').then(function (d) { data = d; render(); }); }

  document.getElementById('ms-friend-add').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var input = ev.target.elements.nickname;
    api('POST', '/api/v1/friends', { nickname: input.value.trim() })
      .then(function (r) { msg.textContent = r.status === 'accepted' ? T('Теперь вы друзья.') : T('Заявка отправлена.'); input.value = ''; return reload(); })
      .catch(function (e) { msg.textContent = e.message; });
  });
  app.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-act]');
    if (!b) return;
    var id = b.getAttribute('data-id');
    var act = b.getAttribute('data-act');
    b.disabled = true;
    var p = act === 'remove' ? api('DELETE', '/api/v1/friends/' + id) : api('POST', '/api/v1/friends/' + id + '/' + act);
    p.then(function (r) {
      if (act === 'invite' && r.url) { location.href = r.url; return; }
      return reload();
    }).catch(function (e) { msg.textContent = e.message; b.disabled = false; });
  });
  render();
  setInterval(function () { if (!document.hidden) reload().catch(function () {}); }, 30000);
})();
