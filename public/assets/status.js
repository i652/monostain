/* Моностейн: страница состояния для администратора — обновляется раз в 30 секунд. */
(function () {
  'use strict';

  var app = document.getElementById('ms-status-app');
  if (!app) return;
  var data = JSON.parse(document.getElementById('ms-status-data').textContent || '{}');

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function num(n) { return Number(n || 0).toLocaleString('ru-RU'); }
  function bytes(b) {
    if (b > 1073741824) return (b / 1073741824).toFixed(1) + ' ГБ';
    if (b > 1048576) return (b / 1048576).toFixed(1) + ' МБ';
    return Math.round(b / 1024) + ' КБ';
  }
  function ago(s) { return s < 90 ? s + ' с назад' : s < 5400 ? Math.round(s / 60) + ' мин назад' : Math.round(s / 3600) + ' ч назад'; }
  function tile(v, label, bad) {
    return '<div class="ms-card ms-stat' + (bad ? ' is-bad' : '') + '"><span class="ms-stat__v">' + v + '</span><span class="muted small">' + label + '</span></div>';
  }
  function beat(name, title, hint) {
    var b = (data.heartbeats || {})[name];
    if (!b) return '<li><span class="ms-status-dot"></span><b>' + title + '</b> <span class="small muted">не запускался · ' + hint + '</span></li>';
    var info = Object.keys(b.info || {}).map(function (k) { return k + ': ' + esc(b.info[k]); }).join(', ');
    return '<li><span class="ms-status-dot ' + (b.stale ? 'is-bad' : 'is-ok') + '"></span><b>' + title + '</b> <span class="small muted">' +
      (b.stale ? 'остановлен? ' : 'работает · ') + 'пульс ' + ago(b.age) + (info ? ' · ' + info : '') + '</span></li>';
  }

  function render() {
    var p = data.players, g = data.games, sh = data.shop, db = data.db, er = data.errors;
    app.innerHTML =
      '<h2>Игроки</h2><div class="ms-status-grid">' + tile(num(p.online), 'на сайте сейчас') + tile(num(p.day), 'за сутки') +
        tile(num(p.registered_today), 'новых сегодня') + tile(num(p.total), 'всего') + tile(num(p.in_queue), 'в поиске рейтинговой') + '</div>' +
      '<h2>Партии</h2><div class="ms-status-grid">' + tile(num(g.active_live), 'идут (ход за 10 мин)') + tile(num(g.active), 'активных всего') +
        tile(num(g.waiting), 'ждут игроков') + tile(num(g.finished_today), 'сыграно сегодня') + tile(num(g.overdue), 'просрочен шаг', g.overdue > 0) +
        tile(num(g.tournaments_running), 'турниров идёт') + '</div>' +
      '<div class="ms-status-cols"><div class="ms-card"><h2>Фоновые процессы</h2><ul class="ms-status-list">' +
        beat('tick', 'bin/tick.php', 'нужен cron раз в минуту') + beat('ws', 'bin/ws.php', 'сервис monostain-ws, если WS_ENABLED=1') + '</ul>' +
        '<p class="small muted">Web Push: подписок ' + num(data.push.subscriptions) + ', в очереди ' + num(data.push.queued) + '.</p></div>' +
      '<div class="ms-card"><h2>Магазин сегодня</h2><p>Оплат: <b>' + num(sh.paid_today) + '</b> на <b>' + num(Math.round(sh.revenue_today_kop / 100)) + ' ₽</b></p>' +
        '<p class="small muted">Незавершённых заказов за сутки: ' + num(sh.pending) + '</p></div></div>' +
      '<div class="ms-status-cols"><div class="ms-card"><h2>База данных</h2><p>Отклик <b>' + db.ping_ms + ' мс</b> · размер <b>' + bytes(db.size_bytes) + '</b> · соединений ' + db.connections + '</p>' +
        '<ul class="ms-status-list small">' + db.tables.map(function (t) { return '<li>' + esc(t.name) + ' — ' + bytes(t.bytes) + '</li>'; }).join('') + '</ul></div>' +
      '<div class="ms-card"><h2>Ошибки за час: ' + er.count + '</h2>' + (er.last.length ? '<ul class="ms-status-list small">' + er.last.map(function (e) {
          return '<li><span class="muted">' + esc(e.ts.slice(11, 19)) + '</span> ' + esc(e.msg) + (e.path ? ' <span class="muted">' + esc(e.path) + '</span>' : '') + '</li>';
        }).join('') + '</ul>' : '<p class="muted small">Ошибок нет.</p>') + '</div></div>' +
      '<p class="small muted"><a href="/panel/analytics">Аналитика: удержание, воронка, доходы</a> · PHP ' + esc(data.php.version) + ' · для внешнего мониторинга — <a href="/api/v1/health">/api/v1/health</a> (200 — всё в порядке, 503 — нет).</p>';
    document.getElementById('ms-status-time').textContent = 'обновлено ' + new Date(data.time).toLocaleTimeString('ru-RU');
  }

  render();
  setInterval(function () {
    if (document.hidden) return;
    fetch('/api/v1/admin/status', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d) { data = d; render(); } })
      .catch(function () {});
  }, 30000);
})();
