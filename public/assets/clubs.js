/* Моностейн: клубы — список с рейтингом, страница клуба, заявки и роли. */
(function () {
  'use strict';

  var app = document.getElementById('ms-clubs-app');
  if (!app) return;
  var data = JSON.parse(document.getElementById('ms-clubs-data').textContent || '{}');

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function api(url, body) {
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok) throw new Error(d.error || (T('Ошибка ') + r.status)); return d; });
      });
  }
  function fail(el, err) {
    var n = el.parentNode.querySelector('.ms-error');
    if (!n) { n = document.createElement('span'); n.className = 'ms-error small'; el.insertAdjacentElement('afterend', n); }
    n.textContent = ' ' + err.message;
    el.disabled = false;
  }

  // ------------------------------------------------------------------ список
  function renderList() {
    var rows = (data.clubs || []).map(function (c, k) {
      return '<a class="ms-club-row' + (c.id === data.my ? ' is-mine' : '') + '" href="/clubs/' + c.id + '">' +
        '<span class="ms-club-row__place">' + (k + 1) + '</span>' +
        '<span><b>' + esc(c.name) + '</b> <span class="ms-club-tag">' + esc(c.tag) + '</span>' + (c.open ? '' : (' <span class="ms-pill">' + T('по заявке') + '</span>')) +
        '<span class="small muted ms-club-row__about" style="display:block">' + esc(c.about || '—') + '</span></span>' +
        '<span class="small"><b>' + c.rating + '</b><span class="muted"> · ' + c.members + (' ' + T('чел.') + '</span></span></a>');
    }).join('');
    var q = new URLSearchParams(location.search).get('q') || '';
    var create = data.my ? '<p class="small"><a class="ms-btn ms-btn--primary" href="/clubs/' + data.my + (T('">Мой клуб') + '</a></p>')
      : data.canCreate ? ('<form class="ms-card ms-form ms-club-form" id="ms-club-new"><h2>' + T('Создать клуб') + '</h2>') +
          ('<label>' + T('Название') + ' <input name="name" required minlength="3" maxlength="32" placeholder="' + T('Например, Северный ветер') + '"></label>') +
          ('<label>' + T('Тег (2–5 букв)') + ' <input name="tag" required minlength="2" maxlength="5" style="text-transform:uppercase" placeholder="' + T('СВ') + '"></label>') +
          ('<label>' + T('О клубе') + ' <textarea name="about" rows="2" maxlength="300" placeholder="' + T('Кого ждёте, когда играете') + '"></textarea></label>') +
          ('<label class="ms-check"><input type="checkbox" name="open" checked> ' + T('Вступление без заявки') + '</label>') +
          ('<div><button type="submit" class="ms-btn ms-btn--primary">' + T('Создать') + '</button></div></form>')
      : '<p class="ms-banner small" role="note">' + esc(data.createBlocker || '') + '</p>';
    app.innerHTML = '<div class="ms-club-cols"><div class="ms-card"><form class="ms-action__row" style="margin-bottom:12px" method="get" action="/clubs" role="search">' +
      '<input type="search" name="q" value="' + esc(q) + (T('" placeholder="Название или тег" aria-label="Поиск клуба">') + '<button class="ms-btn ms-btn--sm" type="submit">' + T('Найти') + '</button></form>') +
      ('<h2>' + T('Рейтинг клубов') + '</h2><p class="small muted">' + T('Рейтинг клуба — средний рейтинг пяти сильнейших участников. До') + ' ') + data.rules.max_members + (' ' + T('человек в клубе.') + '</p>') +
      '<div class="ms-clubs">' + (rows || ('<p class="muted">' + T('Клубов пока нет — создайте первый.') + '</p>')) + '</div></div>' +
      '<div>' + create + '</div></div>';
  }

  // ------------------------------------------------------------------ клуб
  function renderClub() {
    var c = data.club, role = data.myRole, staff = role === 'owner' || role === 'officer';
    var head = '<div class="ms-card"><div class="ms-club-head"><div><h1>' + esc(c.name) + ' <span class="ms-club-tag">' + esc(c.tag) + '</span></h1>' +
      '<p class="muted">' + esc(c.about || T('Без описания')) + '</p>' +
      ('<div class="small">' + T('Рейтинг') + ' <b>') + c.rating + ('</b> ' + T('· участников') + ' ') + c.members + ' · ' + (c.open ? T('вступление свободное') : T('вступление по заявке')) + '</div></div>' +
      '<div class="ms-action__row">' +
      (role ? ('<span class="ms-pill ms-pill--indigo">' + T('вы —') + ' ') + esc(roleTitle(role)) + '</span><button type="button" class="ms-btn ms-btn--ghost ms-btn--sm" data-act="leave">' + (role === 'owner' && c.members === 1 ? T('Распустить клуб') : T('Выйти из клуба')) + '</button>'
        : data.inOtherClub ? ('<span class="small muted">' + T('Вы состоите в другом клубе') + '</span>')
        : data.requested ? ('<span class="ms-pill">' + T('заявка отправлена') + '</span><button type="button" class="ms-btn ms-btn--ghost ms-btn--sm" data-act="cancel">' + T('Отозвать') + '</button>')
        : '<button type="button" class="ms-btn ms-btn--primary" data-act="join">' + (c.open ? T('Вступить') : T('Подать заявку')) + '</button>') +
      (data.isAdmin ? ('<button type="button" class="ms-btn ms-btn--ghost ms-btn--sm" data-act="delete">' + T('Удалить (админ)') + '</button>') : '') +
      ('</div></div><p class="small"><a href="/clubs">' + T('← Все клубы') + '</a></p></div>');

    var members = ('<div class="ms-card"><h2>' + T('Участники') + '</h2><ul class="ms-club-members">') + data.members.map(function (m) {
      var ctl = '';
      if (role === 'owner' && m.role !== 'owner') {
        ctl += '<button type="button" class="ms-linkbtn small" data-act="role" data-user="' + m.id + '" data-role="' + (m.role === 'officer' ? 'member' : 'officer') + '">' + (m.role === 'officer' ? T('снять офицера') : T('в офицеры')) + '</button>' +
          '<button type="button" class="ms-linkbtn small" data-act="role" data-user="' + m.id + (T('" data-role="owner">передать клуб') + '</button>');
      }
      if ((role === 'owner' && m.role !== 'owner') || (role === 'officer' && m.role === 'member')) {
        ctl += '<button type="button" class="ms-linkbtn small" data-act="kick" data-user="' + m.id + (T('">исключить') + '</button>');
      }
      return '<li><span class="ms-club-online' + (m.online ? ' is-on' : '') + '" title="' + (m.online ? T('на сайте') : T('не в сети')) + '"></span>' +
        '<span class="ms-club-members__name"><b>' + esc(m.name) + '</b> <span class="small muted">' + esc(m.role_title) + ' · ' + m.rating + '</span></span>' + ctl + '</li>';
    }).join('') + '</ul></div>';

    var side = '';
    if (role) {
      side += ('<div class="ms-card"><h2>' + T('Столы клуба') + '</h2>') + (data.games.length ? '<div class="ms-clubs">' + data.games.map(function (g) {
        return '<a class="ms-tour__table" href="/game/' + esc(g.id) + '">' + (g.status === 'waiting' ? T('Ждёт игроков · ') + g.seated + T(' из ') + Math.max(g.max, g.seated) : T('Идёт партия')) + ' · ' + esc(g.host) + '</a>';
      }).join('') + '</div>' : ('<p class="muted small">' + T('Сейчас никто из клуба не играет.') + '</p>')) +
        ('<p class="small"><a class="ms-btn ms-btn--sm" href="/game/new">' + T('Открыть стол') + '</a> <span class="muted">' + T('— открытый стол участника появится здесь у всего клуба.') + '</span></p></div>');
    }
    if (staff && data.requests.length) {
      side += ('<div class="ms-card"><h2>' + T('Заявки') + '</h2><ul class="ms-club-members">') + data.requests.map(function (r) {
        return '<li><span class="ms-club-members__name"><b>' + esc(r.name) + '</b> <span class="small muted">' + r.rating + '</span></span>' +
          '<button type="button" class="ms-btn ms-btn--sm ms-btn--primary" data-act="request" data-user="' + r.id + (T('" data-accept="1">Принять') + '</button>') +
          '<button type="button" class="ms-btn ms-btn--sm ms-btn--ghost" data-act="request" data-user="' + r.id + (T('">Отклонить') + '</button></li>');
      }).join('') + '</ul></div>';
    }
    if (role === 'owner') {
      side += ('<form class="ms-card ms-form ms-club-form" id="ms-club-edit"><h2>' + T('Настройки') + '</h2>') +
        ('<label>' + T('О клубе') + ' <textarea name="about" rows="3" maxlength="300">') + esc(c.about) + '</textarea></label>' +
        '<label class="ms-check"><input type="checkbox" name="open"' + (c.open ? ' checked' : '') + (T('> Вступление без заявки') + '</label>') +
        ('<div><button type="submit" class="ms-btn ms-btn--sm">' + T('Сохранить') + '</button></div></form>');
    }
    app.innerHTML = head + '<div class="ms-club-cols">' + members + '<div style="display:grid;gap:14px">' + side + '</div></div>';
  }
  function roleTitle(r) { return { owner: T('владелец'), officer: T('офицер'), member: T('участник') }[r] || r; }

  function render() { if (data.view === 'club') renderClub(); else renderList(); }

  app.addEventListener('click', function (e) {
    var b = e.target.closest('[data-act]');
    if (!b) return;
    var act = b.getAttribute('data-act'), id = data.club ? data.club.id : 0;
    var user = +b.getAttribute('data-user') || 0;
    var url, body = { user_id: user };
    if (act === 'leave') {
      if (!window.confirm || !confirm(T('Выйти из клуба?'))) return;
      url = '/api/v1/clubs/leave';
    } else if (act === 'role' && b.getAttribute('data-role') === 'owner') {
      if (!confirm(T('Передать клуб? Вы станете офицером.'))) return;
      url = '/api/v1/clubs/' + id + '/role'; body.role = 'owner';
    } else if (act === 'role') {
      url = '/api/v1/clubs/' + id + '/role'; body.role = b.getAttribute('data-role');
    } else if (act === 'request') {
      url = '/api/v1/clubs/' + id + '/request'; body.accept = b.hasAttribute('data-accept');
    } else if (act === 'kick') {
      if (!confirm(T('Исключить игрока из клуба?'))) return;
      url = '/api/v1/clubs/' + id + '/kick';
    } else if (act === 'delete') {
      if (!confirm(T('Удалить клуб?'))) return;
      url = '/api/v1/clubs/' + id + '/delete';
    } else {
      url = '/api/v1/clubs/' + id + '/' + act;
    }
    b.disabled = true;
    api(url, body).then(function (r) { location.href = r.state === 'disbanded' || act === 'delete' ? '/clubs' : location.pathname; }).catch(function (err) { fail(b, err); });
  });

  app.addEventListener('submit', function (e) {
    var f = e.target, btnEl = f.querySelector('[type=submit]');
    if (f.id === 'ms-club-new') {
      e.preventDefault(); btnEl.disabled = true;
      api('/api/v1/clubs', { name: f.name.value, tag: f.tag.value, about: f.about.value, open: f.open.checked })
        .then(function (r) { location.href = r.url; }).catch(function (err) { fail(btnEl, err); });
    } else if (f.id === 'ms-club-edit') {
      e.preventDefault(); btnEl.disabled = true;
      api('/api/v1/clubs/' + data.club.id + '/update', { about: f.about.value, open: f.open.checked })
        .then(function () { location.reload(); }).catch(function (err) { fail(btnEl, err); });
    }
  });

  render();
})();
