/* Моностейн: турниры выходного дня — запись, сетка по кругам, итоги. */
(function () {
  'use strict';

  var app = document.getElementById('ms-tour-app');
  if (!app) return;
  var data = JSON.parse(document.getElementById('ms-tour-data').textContent || '{}');
  var STATUS = { registration: [T('запись открыта'), 'ms-pill ms-pill--indigo'], running: [T('идёт'), 'ms-pill ms-pill--amber'],
    finished: [T('завершён'), 'ms-pill'], cancelled: [T('отменён'), 'ms-pill'] };
  var GAME = { active: T('идёт'), finished: T('сыграна'), waiting: T('ждёт') };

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
  function when(ts) {
    var d = new Date(ts * 1000);
    return d.toLocaleString(window.MS_LOCALE || 'ru-RU', { weekday: 'short', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Moscow' }) + T(' МСК');
  }
  function left(ts) {
    var s = Math.max(0, ts - Math.floor(Date.now() / 1000));
    if (s < 3600) return T('через ') + Math.max(1, Math.round(s / 60)) + T(' мин');
    if (s < 86400) return T('через ') + Math.round(s / 3600) + T(' ч');
    return T('через ') + Math.round(s / 86400) + T(' дн');
  }
  function place(p, t) {
    if (p.place) return p.place === 1 ? T('🏆 победитель') : p.place <= 3 ? T('призёр') : T('финалист');
    if (p.out_round) return T('вылет в ') + p.out_round + T(' круге');
    return t.status === 'running' ? T('в игре') : '';
  }

  function card(t) {
    var st = STATUS[t.status] || [t.status, 'ms-pill'];
    var out = '<article class="ms-card ms-tour" data-tour="' + t.id + '">' +
      '<div class="ms-tour__head"><div><h2 class="ms-tour__title">' + esc(t.title) + '</h2>' +
      '<div class="small muted">' + esc(t.mode_title) + ' · ' + esc(when(t.starts_at)) + (t.status === 'registration' ? ' · ' + left(t.starts_at) : '') + '</div></div>' +
      '<span class="' + st[1] + '">' + st[0] + '</span></div>';
    out += ('<div class="small">' + T('Участников:') + ' <b>') + t.players.length + ('</b> ' + T('из') + ' ') + t.max_players + (t.status === 'running' ? T(' · круг ') + t.round : '') + '</div>';
    if (t.status === 'registration') {
      out += '<div class="ms-action__row">' + (t.registered
        ? ('<span class="ms-pill ms-pill--indigo">' + T('вы записаны') + '</span><button type="button" class="ms-btn ms-btn--ghost ms-btn--sm" data-act="unregister">' + T('Отменить запись') + '</button>')
        : '<button type="button" class="ms-btn ms-btn--primary" data-act="register"' + (t.players.length >= t.max_players ? ' disabled' : '') + (T('>Записаться') + '</button>')) + '</div>';
    }
    if (t.games.length) {
      var rounds = {}, last = 0;
      t.games.forEach(function (g) { (rounds[g.round] = rounds[g.round] || []).push(g); last = Math.max(last, g.round); });
      out += '<div class="ms-tour__rounds">' + Object.keys(rounds).map(function (r) {
        var gs = rounds[r];
        var final = gs.length === 1 && +r === last;
        return '<div class="ms-tour__round"><div class="small muted">' + (final ? T('Финал') : T('Круг ') + r) + '</div>' +
          gs.map(function (g, k) {
            return '<a class="ms-tour__table" href="/game/' + esc(g.id) + '">' + (gs.length > 1 ? T('Стол ') + (k + 1) : T('Стол')) + ' · ' + esc(GAME[g.status] || g.status) + '</a>';
          }).join('') + '</div>';
      }).join('') + '</div>';
    }
    if (t.players.length) {
      var show = t.status === 'registration' ? t.players : t.players.slice(0, 16);
      out += '<details class="ms-tour__players"' + (t.status === 'finished' ? ' open' : '') + ('><summary class="small">' + T('Участники') + '</summary><ol>') +
        show.map(function (p) {
          return '<li class="' + (p.place && p.place <= 3 ? 'is-prize' : '') + '"><span>' + esc(p.name) + '</span><span class="small muted">' + esc(place(p, t)) + '</span></li>';
        }).join('') + '</ol></details>';
    }
    return out + '</article>';
  }

  function adminForm() {
    if (!data.isAdmin) return '';
    var d = new Date(Date.now() + 15 * 60000);
    var local = new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    return ('<form class="ms-card ms-form ms-tour-new" id="ms-tour-new"><h2>' + T('Новый турнир') + '</h2>') +
      ('<label>' + T('Название') + ' <input name="title" required minlength="3" maxlength="80" value="' + T('Вечерний кубок') + '"></label>') +
      ('<label>' + T('Режим') + ' <select name="mode">') + Object.keys(data.modes).map(function (m) { return '<option value="' + m + '">' + esc(data.modes[m]) + '</option>'; }).join('') + '</select></label>' +
      ('<label>' + T('Начало <input type="datetime-local" name="starts" required value="')) + local + '"></label>' +
      ('<label>' + T('Мест') + ' <input type="number" name="max" min="3" max="32" value="16"></label>') +
      ('<button type="submit" class="ms-btn ms-btn--primary">' + T('Создать') + '</button> <span class="small" role="status" id="ms-tour-msg"></span></form>');
  }

  function render() {
    var list = data.tournaments || [];
    app.innerHTML = (list.length ? list.map(card).join('') : ('<p class="muted">' + T('Турниров пока нет — расписание появится в ближайшую минуту.') + '</p>')) + adminForm();
  }

  function reload() {
    return api('GET', '/api/v1/tournaments').then(function (d) { data = d; render(); });
  }

  app.addEventListener('click', function (e) {
    var b = e.target.closest('[data-act]');
    if (!b) return;
    var id = b.closest('[data-tour]').getAttribute('data-tour');
    b.disabled = true;
    api('POST', '/api/v1/tournaments/' + id + '/' + b.getAttribute('data-act'))
      .then(reload)
      .catch(function (err) { b.disabled = false; b.insertAdjacentHTML('afterend', '<span class="ms-error small"> ' + esc(err.message) + '</span>'); });
  });
  app.addEventListener('submit', function (e) {
    if (e.target.id !== 'ms-tour-new') return;
    e.preventDefault();
    var f = e.target;
    api('POST', '/api/v1/tournaments', { title: f.title.value, mode: f.mode.value, starts_at: Math.floor(new Date(f.starts.value).getTime() / 1000), max_players: +f.max.value })
      .then(reload)
      .catch(function (err) { document.getElementById('ms-tour-msg').textContent = err.message; });
  });

  render();
  // Идущий турнир обновляется сам: новые круги и итоги.
  setInterval(function () {
    if (document.hidden) return;
    if ((data.tournaments || []).some(function (t) { return t.status === 'running' || (t.status === 'registration' && t.starts_at - Date.now() / 1000 < 120); })) reload().catch(function () {});
  }, 15000);
})();
