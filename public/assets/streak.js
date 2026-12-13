/* Моностейн: серия входов — 7 дней наград опытом сезона, кнопка «Забрать». */
(function () {
  'use strict';

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function days(n) {
    var m10 = n % 10, m100 = n % 100;
    return n + ' ' + (m10 === 1 && m100 !== 11 ? 'день' : (m10 >= 2 && m10 <= 4 && (m100 < 10 || m100 >= 20) ? 'дня' : 'дней'));
  }

  function html(v, compact) {
    var head = v.streak > 0 ? 'Серия: ' + days(v.streak) + ' подряд' : 'Серия входов';
    var sub = v.claimed_today ? 'Награда за сегодня получена. Завтра — +' + v.week.filter(function (d) { return d.state === 'next'; }).concat([{ xp: 0 }])[0].xp + ' опыта.'
      : (v.streak > 0 ? 'Заходите каждый день: пропуск обнуляет серию.' : 'Заходите каждый день — награда растёт до 7-го дня.');
    return '<div class="ms-streak__head"><div><b>' + esc(head) + '</b>' + (v.best > 1 ? ' <span class="small muted">рекорд ' + days(v.best) + '</span>' : '') +
      '<div class="small muted">' + esc(sub) + '</div></div>' +
      (v.claimed_today ? '' : '<button type="button" class="ms-btn ms-btn--amber' + (compact ? ' ms-btn--sm' : '') + '" data-streak-claim>Забрать +' + v.today_xp + ' опыта</button>') + '</div>' +
      '<ol class="ms-streak__days">' + v.week.map(function (d) {
        return '<li class="ms-streak__day is-' + d.state + '"><span class="small">день ' + d.day + '</span><b>+' + d.xp + '</b>' +
          (d.state === 'done' ? '<span class="ms-streak__mark" aria-label="получено">✓</span>' : '') + '</li>';
      }).join('') + '</ol>';
  }

  function mount(el, view, opts) {
    if (!el || !view) return;
    opts = opts || {};
    if (opts.hideWhenClaimed && view.claimed_today) { el.hidden = true; return; }
    el.hidden = false;
    el.innerHTML = html(view, opts.compact);
    el.onclick = function (ev) {
      var b = ev.target.closest('[data-streak-claim]');
      if (!b) return;
      b.disabled = true;
      fetch('/api/v1/shop/streak', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: '{}' })
        .then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || 'Ошибка'); return d; }); })
        .then(function (d) {
          mount(el, d.streak, Object.assign({}, opts, { hideWhenClaimed: false }));
          if (opts.onClaim) opts.onClaim(d);
        })
        .catch(function (e) { b.disabled = false; b.textContent = e.message; });
    };
  }

  window.MSStreak = { mount: mount };
})();
