/* Моностейн: плашка «Вернуться в партию» на страницах сайта + сигнал, когда наступил ход. */
(function () {
  'use strict';
  if (window.location.pathname.indexOf('/game/') === 0 && /\/game\/[0-9a-f-]{36}/.test(window.location.pathname)) return;

  var link = null;
  var prevTurn = null;
  var prevInvites = null;
  var css = document.createElement('style');
  css.textContent = '.ms-return{position:fixed;right:20px;bottom:20px;z-index:900;padding:12px 18px;border-radius:12px;' +
    'background:#3B3FD8;color:#fff;font:600 14px Inter,system-ui,sans-serif;text-decoration:none;box-shadow:0 8px 24px rgba(20,23,31,.25)}' +
    '.ms-return:hover{background:#272AA8;color:#fff}.ms-return.is-turn{background:#F2A900;color:#2A1C00;animation:ms-ret 1.2s ease-in-out infinite alternate}' +
    '@keyframes ms-ret{from{transform:translateY(0)}to{transform:translateY(-3px)}}';
  document.head.appendChild(css);

  function signal(kind) {
    if (window.MSTurnSignal) window.MSTurnSignal.notify(kind);
  }

  function show(d) {
    var games = (d && d.games) || [];
    var invites = (d && d.invites) || [];
    var turn = games.some(function (x) { return x.my_turn; });
    // Сигналим только о переменах, а не при каждой загрузке страницы.
    if (prevTurn === false && turn) signal('turn');
    if (prevInvites !== null && invites.length > prevInvites) signal('invite');
    prevTurn = turn;
    prevInvites = invites.length;

    if (!games.length && !invites.length) {
      if (link) { link.remove(); link = null; }
      return;
    }
    if (!link) {
      link = document.createElement('a');
      document.body.appendChild(link);
    }
    var g = games.filter(function (x) { return x.my_turn; })[0] || games[0];
    link.title = '';
    if (g && (g.my_turn || !invites.length)) {
      link.href = '/game/' + encodeURIComponent(g.id);
      link.className = 'ms-return' + (g.my_turn ? ' is-turn' : '');
      link.textContent = g.my_turn ? T('Ваш ход — вернуться в партию') : (g.status === 'waiting' ? T('Стол ждёт игроков — вернуться') : T('Партия идёт — вернуться'));
      if (games.length > 1) link.title = T('Активных партий: ') + games.length;
    } else {
      // Приглашение от друга: сразу за стол.
      var inv = invites[0];
      link.href = '/game/' + encodeURIComponent(inv.game_id) + '?invite=' + encodeURIComponent(inv.token);
      link.className = 'ms-return is-turn';
      link.textContent = (inv.from ? inv.from + T(' зовёт') : T('Вас зовут')) + T(' за стол — сесть');
    }
  }

  function poll() {
    fetch('/api/v1/game/mine', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d) show(d); })
      .catch(function () {})
      .then(function () { setTimeout(poll, document.hidden ? 30000 : 15000); });
  }
  poll();
})();
