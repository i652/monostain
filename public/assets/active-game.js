/* Моностейн: плашка «Вернуться в партию» на страницах сайта. */
(function () {
  'use strict';
  if (window.location.pathname.indexOf('/game/') === 0 && /\/game\/[0-9a-f-]{36}/.test(window.location.pathname)) return;
  fetch('/api/v1/game/mine', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
    .then(function (r) { return r.ok ? r.json() : { games: [] }; })
    .then(function (d) {
      var games = (d && d.games) || [];
      var invites = (d && d.invites) || [];
      if (!games.length && !invites.length) return;
      var a = document.createElement('a');
      var g = games.filter(function (x) { return x.my_turn; })[0] || games[0];
      if (g && (g.my_turn || !invites.length)) {
        a.href = '/game/' + encodeURIComponent(g.id);
        a.className = 'ms-return' + (g.my_turn ? ' is-turn' : '');
        a.textContent = g.my_turn ? 'Ваш ход — вернуться в партию' : (g.status === 'waiting' ? 'Стол ждёт игроков — вернуться' : 'Партия идёт — вернуться');
        if (games.length > 1) a.title = 'Активных партий: ' + games.length;
      } else {
        // Приглашение от друга: сразу за стол.
        var inv = invites[0];
        a.href = '/game/' + encodeURIComponent(inv.game_id) + '?invite=' + encodeURIComponent(inv.token);
        a.className = 'ms-return is-turn';
        a.textContent = (inv.from ? inv.from + ' зовёт' : 'Вас зовут') + ' за стол — сесть';
      }
      var css = document.createElement('style');
      css.textContent = '.ms-return{position:fixed;right:20px;bottom:20px;z-index:900;padding:12px 18px;border-radius:12px;' +
        'background:#3B3FD8;color:#fff;font:600 14px Inter,system-ui,sans-serif;text-decoration:none;box-shadow:0 8px 24px rgba(20,23,31,.25)}' +
        '.ms-return:hover{background:#272AA8;color:#fff}.ms-return.is-turn{background:#F2A900;color:#2A1C00;animation:ms-ret 1.2s ease-in-out infinite alternate}' +
        '@keyframes ms-ret{from{transform:translateY(0)}to{transform:translateY(-3px)}}';
      document.head.appendChild(css);
      document.body.appendChild(a);
    })
    .catch(function () {});
})();
