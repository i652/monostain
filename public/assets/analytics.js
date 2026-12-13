/* Моностейн: аналитика для владельца — ряды по дням, удержание, воронка, доходы. */
(function () {
  'use strict';

  var app = document.getElementById('ms-an-app');
  if (!app) return;
  var d = JSON.parse(document.getElementById('ms-an-data').textContent || '{}');

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function num(n) { return Number(n || 0).toLocaleString('ru-RU'); }
  function pct(a, b) { return b > 0 ? Math.round(a * 1000 / b) / 10 : 0; }
  function dayLabel(s) { var p = s.split('-'); return +p[2] + '.' + p[1]; }

  // Столбики по дням: один ряд — один цвет, без легенды; подсказка при наведении — у каждого столбика.
  function bars(key, title, unit) {
    var rows = d.series, W = 520, H = 150, L = 34, B = 20, T = 8;
    var max = Math.max(1, Math.max.apply(null, rows.map(function (r) { return r[key]; })));
    var step = (W - L) / rows.length, bw = Math.max(2, Math.min(28, step - 2));
    var y = function (v) { return T + (H - T - B) * (1 - v / max); };
    var total = rows.reduce(function (s, r) { return s + r[key]; }, 0);
    var svg = '<svg class="ms-an-chart" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="' + esc(title) + ' по дням">' +
      '<line class="ms-an-axis" x1="' + L + '" x2="' + W + '" y1="' + (H - B) + '" y2="' + (H - B) + '"/>' +
      '<text class="ms-an-tick" x="' + (L - 4) + '" y="' + (y(max) + 4) + '" text-anchor="end">' + num(max) + '</text>' +
      '<text class="ms-an-tick" x="' + (L - 4) + '" y="' + (H - B + 4) + '" text-anchor="end">0</text>';
    rows.forEach(function (r, i) {
      var x = L + i * step + (step - bw) / 2, h = Math.max(0, H - B - y(r[key]));
      svg += '<g class="ms-an-bar"><rect class="ms-an-hit" x="' + (L + i * step) + '" y="' + T + '" width="' + step + '" height="' + (H - T - B) + '"/>' +
        (h > 0 ? '<rect class="ms-an-mark" x="' + x.toFixed(1) + '" y="' + y(r[key]).toFixed(1) + '" width="' + bw.toFixed(1) + '" height="' + h.toFixed(1) + '" rx="' + Math.min(4, bw / 2) + '"/>' : '') +
        '<title>' + dayLabel(r.day) + ': ' + num(r[key]) + (unit || '') + '</title></g>';
    });
    var every = Math.ceil(rows.length / 7);
    rows.forEach(function (r, i) {
      if (i % every === 0 || i === rows.length - 1) svg += '<text class="ms-an-tick" x="' + (i === rows.length - 1 ? W : L + i * step + step / 2).toFixed(1) + '" y="' + (H - 4) + '" text-anchor="' + (i === rows.length - 1 ? 'end' : 'middle') + '">' + dayLabel(r.day) + '</text>';
    });
    return '<div class="ms-card ms-an-card"><div class="ms-an-card__head"><h3>' + esc(title) + '</h3><b>' + num(total) + (unit || '') + '</b></div>' + svg + '</div>';
  }

  function funnel() {
    var f = d.funnel, steps = [['Зарегистрировались', f.registered], ['Начали партию', f.first_game], ['Доиграли 3 партии', f.three_games], ['Купили', f.paid]];
    return '<div class="ms-card"><h3>Воронка новичков за период</h3><ol class="ms-an-funnel">' + steps.map(function (s, i) {
      var w = pct(s[1], f.registered);
      return '<li><span class="ms-an-funnel__label">' + s[0] + '</span><span class="ms-an-funnel__track"><span class="ms-an-funnel__bar" style="width:' + w + '%"></span></span>' +
        '<span class="ms-an-funnel__val"><b>' + num(s[1]) + '</b>' + (i > 0 ? ' <span class="muted small">' + w + '%</span>' : '') + '</span></li>';
    }).join('') + '</ol></div>';
  }

  function retention() {
    var cell = function (c, k, need) {
      if (c.age < need) return '<td class="muted">—</td>';
      var p = pct(c[k], c.size);
      return '<td class="ms-an-heat" style="--a:' + Math.min(100, Math.round(p * 1.5)) + '">' + p + '%</td>';
    };
    var tot = function (k, need) {
      var size = 0, kept = 0;
      d.cohorts.forEach(function (c) { if (c.age >= need) { size += c.size; kept += c[k]; } });
      return size > 0 ? pct(kept, size) + '%' : '—';
    };
    return '<div class="ms-card"><h3>Удержание</h3><p class="small muted">Доля новичков дня регистрации, которые начали партию ровно через 1, 7 и 30 дней. «—» — день ещё не наступил.</p>' +
      '<div class="ms-an-tablewrap"><table class="ms-an-table"><thead><tr><th>Регистрация</th><th>Новичков</th><th>День 1</th><th>День 7</th><th>День 30</th></tr></thead><tbody>' +
      '<tr class="ms-an-total"><td>Весь период</td><td>' + num(d.funnel.registered) + '</td><td>' + tot('d1', 1) + '</td><td>' + tot('d7', 7) + '</td><td>' + tot('d30', 30) + '</td></tr>' +
      d.cohorts.map(function (c) {
        return '<tr><td>' + dayLabel(c.day) + '</td><td>' + num(c.size) + '</td>' + cell(c, 'd1', 1) + cell(c, 'd7', 7) + cell(c, 'd30', 30) + '</tr>';
      }).join('') + '</tbody></table></div></div>';
  }

  function money() {
    return '<div class="ms-card"><h3>Магазин за период</h3><div class="ms-status-grid">' +
      '<div class="ms-card ms-stat"><span class="ms-stat__v">' + num(d.revenue) + ' ₽</span><span class="muted small">выручка</span></div>' +
      '<div class="ms-card ms-stat"><span class="ms-stat__v">' + num(d.payers) + '</span><span class="muted small">платящих</span></div>' +
      '<div class="ms-card ms-stat"><span class="ms-stat__v">' + num(d.arppu) + ' ₽</span><span class="muted small">на платящего</span></div>' +
      '<div class="ms-card ms-stat"><span class="ms-stat__v">' + d.conversion + '%</span><span class="muted small">игравших платят</span></div></div>' +
      (d.items.length ? '<table class="ms-an-table"><thead><tr><th>Товар</th><th>Продаж</th><th>Выручка</th></tr></thead><tbody>' + d.items.map(function (i) {
        return '<tr><td>' + esc(i.title) + '</td><td>' + num(i.count) + '</td><td>' + num(i.revenue) + ' ₽</td></tr>';
      }).join('') + '</tbody></table>' : '<p class="muted small">Покупок за период нет.</p>') + '</div>';
  }

  function table() {
    return '<details class="ms-card"><summary>Таблица по дням</summary><div class="ms-an-tablewrap"><table class="ms-an-table"><thead><tr><th>День</th><th>Играли</th><th>Регистрации</th><th>Партий</th><th>Выручка</th></tr></thead><tbody>' +
      d.series.slice().reverse().map(function (r) {
        return '<tr><td>' + dayLabel(r.day) + '</td><td>' + num(r.players) + '</td><td>' + num(r.registered) + '</td><td>' + num(r.games) + '</td><td>' + num(r.revenue) + ' ₽</td></tr>';
      }).join('') + '</tbody></table></div></details>';
  }

  app.innerHTML = '<div class="ms-an-grid ms-an-grid--charts">' + bars('players', 'Играли (уникальных)') + bars('registered', 'Регистрации') + bars('games', 'Сыграно партий') + bars('revenue', 'Выручка', ' ₽') + '</div>' +
    '<div class="ms-status-cols ms-an-cols">' + funnel() + money() + '</div>' + retention() + table();
})();
