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
  function shareLinks(url, text) {
    var u = encodeURIComponent(url), t = encodeURIComponent(text);
    return '<div class="ms-share"><span class="ms-share__label">' + T('Отправить:') + '</span>' +
      '<a class="ms-btn ms-btn--sm" target="_blank" rel="noopener noreferrer" href="https://t.me/share/url?url=' + u + '&text=' + t + '">Telegram</a>' +
      '<a class="ms-btn ms-btn--sm" target="_blank" rel="noopener noreferrer" href="https://vk.com/share.php?url=' + u + '&title=' + t + '">VK</a>' +
      '<a class="ms-btn ms-btn--sm" target="_blank" rel="noopener noreferrer" href="https://wa.me/?text=' + t + '%20' + u + '">WhatsApp</a></div>';
  }
  function inviteBox(club) {
    var url = (data.appUrl || location.origin) + '/clubs/' + club.id;
    return '<div class="ms-club-invite"><h2 class="ms-club-h">' + T('Позовите друзей') + '</h2>' +
      '<p class="muted">' + T('Отправьте ссылку: друг откроет клуб и вступит в один клик. Партии для этого не нужны.') + '</p>' +
      '<div class="ms-club-invite__link"><input type="text" readonly value="' + esc(url) + '" aria-label="' + T('Ссылка на клуб') + '">' +
      '<button type="button" class="ms-btn ms-btn--primary" data-copy="' + esc(url) + '">' + T('Копировать') + '</button></div>' +
      shareLinks(url, T('Вступай в мой клуб «{name}» в Моностейне', { name: club.name })) + '</div>';
  }
  function createBox() {
    var need = data.rules.min_games, played = Math.min(data.played || 0, need);
    if (data.myClub) {
      return '<div class="ms-club-start is-member"><span class="ms-club-badge" aria-hidden="true">' + esc(data.myClub.tag) + '</span>' +
        '<div><p class="ms-club-kicker">' + T('Ваш клуб') + '</p><h2 class="ms-club-start__title">' + esc(data.myClub.name) + '</h2>' +
        '<p class="muted">' + T('Рейтинг') + ' <b>' + data.myClub.rating + '</b> · ' + data.myClub.members + ' ' + T('из') + ' ' + data.rules.max_members + ' ' + T('участников') + '</p>' +
        '<div class="ms-action__row"><a class="ms-btn ms-btn--primary ms-btn--xl" href="/clubs/' + data.myClub.id + '">' + T('Открыть клуб') + '</a></div></div>' +
        inviteBox(data.myClub) + '</div>';
    }
    if (data.canCreate) {
      return '<form class="ms-club-start ms-form ms-club-form" id="ms-club-new">' +
        '<img class="ms-mascot ms-club-start__bear" src="/assets/mascot/mishka-hello.svg" alt="" width="120" height="130">' +
        '<div class="ms-club-start__form"><p class="ms-club-kicker">' + (data.plus ? T('С «Моностейн+» — сразу') : T('Сыграно партий: {n} — можно!', { n: data.played })) + '</p>' +
        '<h2 class="ms-club-start__title">' + T('Создайте свой клуб') + '</h2>' +
        '<div class="ms-club-form__grid"><label class="ms-field">' + T('Название') + ' <input type="text" name="name" required minlength="3" maxlength="32" placeholder="' + T('Например, Северный ветер') + '"></label>' +
        '<label class="ms-field">' + T('Тег (2–5 букв)') + ' <input type="text" name="tag" required minlength="2" maxlength="5" style="text-transform:uppercase" placeholder="' + T('СВ') + '"></label></div>' +
        '<label class="ms-field">' + T('О клубе') + ' <textarea name="about" rows="2" maxlength="300" placeholder="' + T('Кого ждёте, когда играете') + '"></textarea></label>' +
        '<label class="ms-check"><input type="checkbox" name="open" checked> ' + T('Вступление без заявки — друзья войдут по ссылке сразу') + '</label>' +
        '<div><button type="submit" class="ms-btn ms-btn--amber ms-btn--xl">' + T('Создать клуб') + '</button></div></div></form>';
    }
    var pct = need > 0 ? Math.round(played * 100 / need) : 100;
    return '<div class="ms-club-start">' +
      '<img class="ms-mascot ms-club-start__bear" src="/assets/mascot/mishka-think.svg" alt="" width="120" height="130">' +
      '<div><p class="ms-club-kicker">' + T('Свой клуб') + '</p>' +
      '<h2 class="ms-club-start__title">' + T('Ещё {n} {w} — и клуб ваш', { n: need - played, w: TP(need - played, T('партия'), T('партии'), T('партий')) }) + '</h2>' +
      '<p class="muted">' + T('Создать клуб можно после {need} доигранных партий или сразу с «Моностейн+». А вступить в чужой открытый клуб можно уже сейчас.', { need: need }) + '</p>' +
      '<div class="ms-club-progress" role="progressbar" aria-valuemin="0" aria-valuemax="' + need + '" aria-valuenow="' + played + '"><span style="width:' + pct + '%"></span></div>' +
      '<p class="small muted">' + T('Сыграно {a} из {b}', { a: played, b: need }) + '</p>' +
      '<div class="ms-action__row"><a class="ms-btn ms-btn--amber ms-btn--xl" href="/game/new">' + T('Сыграть партию') + '</a>' +
      '<a class="ms-btn ms-btn--soft ms-btn--xl" href="/shop">' + T('Моностейн+') + '</a></div></div></div>';
  }
  function renderList() {
    var rows = (data.clubs || []).map(function (c, k) {
      return '<a class="ms-club-row' + (c.id === data.my ? ' is-mine' : '') + '" href="/clubs/' + c.id + '">' +
        '<span class="ms-club-row__place ms-club-row__place--' + (k < 3 ? k + 1 : 'x') + '">' + (k + 1) + '</span>' +
        '<span class="ms-club-row__main"><span class="ms-club-row__name">' + esc(c.name) + ' <span class="ms-club-tag">' + esc(c.tag) + '</span>' + (c.open ? '' : (' <span class="ms-pill">' + T('по заявке') + '</span>')) + '</span>' +
        '<span class="small muted ms-club-row__about">' + esc(c.about || '—') + '</span></span>' +
        '<span class="ms-club-row__stats"><b>' + c.rating + '</b><span class="small muted">' + c.members + ' / ' + data.rules.max_members + '</span></span></a>';
    }).join('');
    var q = new URLSearchParams(location.search).get('q') || '';
    var steps = '<ol class="ms-steps ms-club-steps">' +
      '<li class="ms-step"><span class="ms-step__num">1</span><h3 class="ms-step__title">' + T('Создайте клуб') + '</h3><p>' + T('Название, тег из 2–5 букв и пара слов о себе.') + '</p></li>' +
      '<li class="ms-step"><span class="ms-step__num">2</span><h3 class="ms-step__title">' + T('Позовите друзей') + '</h3><p>' + T('Ссылка на клуб — в Telegram, VK или WhatsApp. До {n} человек.', { n: data.rules.max_members }) + '</p></li>' +
      '<li class="ms-step"><span class="ms-step__num">3</span><h3 class="ms-step__title">' + T('Играйте вместе') + '</h3><p>' + T('Ваши открытые столы видны всему клубу, а победы поднимают его в рейтинге.') + '</p></li></ol>';
    var empty = '<div class="ms-empty"><img class="ms-mascot ms-mascot--empty" src="/assets/mascot/mishka-empty.svg" alt="" width="96" height="96"><p>' +
      (q ? T('Клубов по запросу «{q}» нет.', { q: esc(q) }) : T('Клубов пока нет — создайте первый и позовите друзей.')) + '</p></div>';
    app.innerHTML = createBox() + (data.myClub ? '' : steps) +
      '<section class="ms-card ms-club-rating"><div class="ms-club-rating__head"><div><h2 class="ms-club-h">' + T('Рейтинг клубов') + '</h2>' +
      '<p class="muted small">' + T('Рейтинг клуба — средний рейтинг пяти сильнейших участников. До') + ' ' + data.rules.max_members + ' ' + T('человек в клубе.') + '</p></div>' +
      '<form class="ms-search" method="get" action="/clubs" role="search">' +
      '<svg class="ms-search__icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="M20 20l-4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>' +
      '<input type="search" name="q" value="' + esc(q) + '" placeholder="' + T('Название или тег') + '" aria-label="' + T('Поиск клуба') + '">' +
      '<button class="ms-btn ms-btn--primary" type="submit">' + T('Найти') + '</button></form></div>' +
      '<div class="ms-clubs">' + (rows || empty) + '</div></section>';
  }

  // ------------------------------------------------------------------ клуб
  function renderClub() {
    var c = data.club, role = data.myRole, staff = role === 'owner' || role === 'officer';
    var head = '<p class="ms-club-back"><a href="/clubs">' + T('← Все клубы') + '</a></p>' +
      '<section class="ms-club-hero"><span class="ms-club-badge" aria-hidden="true">' + esc(c.tag) + '</span>' +
      '<div class="ms-club-hero__text"><h1 class="ms-club-hero__name">' + esc(c.name) + '</h1>' +
      '<p class="ms-club-hero__about">' + esc(c.about || T('Без описания')) + '</p>' +
      '<ul class="ms-club-hero__stats"><li><b>' + c.rating + '</b><span>' + T('рейтинг') + '</span></li>' +
      '<li><b>' + c.members + ' / ' + (data.rules ? data.rules.max_members : 30) + '</b><span>' + T('участников') + '</span></li>' +
      '<li><b>' + (c.open ? T('свободно') : T('по заявке')) + '</b><span>' + T('вступление') + '</span></li></ul></div>' +
      '<div class="ms-club-hero__actions">' +
      (role ? ('<span class="ms-pill ms-pill--indigo">' + T('вы —') + ' ') + esc(roleTitle(role)) + '</span><button type="button" class="ms-btn ms-btn--ghost ms-btn--sm" data-act="leave">' + (role === 'owner' && c.members === 1 ? T('Распустить клуб') : T('Выйти из клуба')) + '</button>'
        : data.inOtherClub ? ('<span class="small muted">' + T('Вы состоите в другом клубе') + '</span>')
        : data.requested ? ('<span class="ms-pill">' + T('заявка отправлена') + '</span><button type="button" class="ms-btn ms-btn--ghost ms-btn--sm" data-act="cancel">' + T('Отозвать') + '</button>')
        : '<button type="button" class="ms-btn ms-btn--amber ms-btn--xl" data-act="join">' + (c.open ? T('Вступить') : T('Подать заявку')) + '</button>') +
      (data.isAdmin ? ('<button type="button" class="ms-btn ms-btn--ghost ms-btn--sm" data-act="delete">' + T('Удалить (админ)') + '</button>') : '') +
      '</div></section>';

    var members = ('<div class="ms-card"><h2 class="ms-club-h">' + T('Участники') + '</h2><ul class="ms-club-members">') + data.members.map(function (m) {
      var ctl = '';
      if (role === 'owner' && m.role !== 'owner') {
        ctl += '<button type="button" class="ms-linkbtn small" data-act="role" data-user="' + m.id + '" data-role="' + (m.role === 'officer' ? 'member' : 'officer') + '">' + (m.role === 'officer' ? T('снять офицера') : T('в офицеры')) + '</button>' +
          '<button type="button" class="ms-linkbtn small" data-act="role" data-user="' + m.id + (T('" data-role="owner">передать клуб') + '</button>');
      }
      if ((role === 'owner' && m.role !== 'owner') || (role === 'officer' && m.role === 'member')) {
        ctl += '<button type="button" class="ms-linkbtn small" data-act="kick" data-user="' + m.id + (T('">исключить') + '</button>');
      }
      return '<li><span class="ms-club-avatar" aria-hidden="true">' + esc((m.name || '?').charAt(0).toUpperCase()) + '<span class="ms-club-online' + (m.online ? ' is-on' : '') + '"></span></span><span class="sr-only">' + (m.online ? T('на сайте') : T('не в сети')) + '</span>' +
        '<span class="ms-club-members__name"><b>' + esc(m.name) + '</b> <span class="small muted">' + esc(m.role_title) + ' · ' + m.rating + '</span></span>' + ctl + '</li>';
    }).join('') + '</ul></div>';

    var side = '';
    if (role) {
      side += '<div class="ms-card">' + inviteBox(c) + '</div>';
      side += ('<div class="ms-card"><h2 class="ms-club-h">' + T('Столы клуба') + '</h2>') + (data.games.length ? '<div class="ms-clubs">' + data.games.map(function (g) {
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
    var cp = e.target.closest('[data-copy]');
    if (cp) {
      var done = function () { cp.textContent = T('Скопировано'); setTimeout(function () { cp.textContent = T('Копировать'); }, 2000); };
      if (navigator.clipboard) navigator.clipboard.writeText(cp.getAttribute('data-copy')).then(done, function () {});
      else { var inp = cp.parentNode.querySelector('input'); inp.select(); document.execCommand('copy'); done(); }
      return;
    }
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
