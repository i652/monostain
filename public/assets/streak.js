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
    return n + ' ' + (m10 === 1 && m100 !== 11 ? T('день') : (m10 >= 2 && m10 <= 4 && (m100 < 10 || m100 >= 20) ? T('дня') : T('дней')));
  }

  function html(v, compact) {
    var head = v.streak > 0 ? T('Серия: ') + days(v.streak) + T(' подряд') : T('Серия входов');
    var sub = v.claimed_today ? T('Награда за сегодня получена. Завтра — +') + v.week.filter(function (d) { return d.state === 'next'; }).concat([{ xp: 0 }])[0].xp + T(' опыта.')
      : (v.streak > 0 ? T('Заходите каждый день: пропуск обнуляет серию.') : T('Заходите каждый день — награда растёт до 7-го дня.'));
    return '<div class="ms-streak__head"><div><b>' + esc(head) + '</b>' + (v.best > 1 ? (' <span class="small muted">' + T('рекорд') + ' ') + days(v.best) + '</span>' : '') +
      '<div class="small muted">' + esc(sub) + '</div></div>' +
      (v.claimed_today ? '' : '<button type="button" class="ms-btn ms-btn--amber' + (compact ? ' ms-btn--sm' : '') + T('" data-streak-claim>Забрать +') + v.today_xp + (' ' + T('опыта') + '</button>')) + '</div>' +
      '<ol class="ms-streak__days">' + v.week.map(function (d, i) {
        // Получено: вместо суммы — круглая отметка по центру; седьмой день — сундук недели.
        var last = i === v.week.length - 1;
        return '<li class="ms-streak__day is-' + d.state + (last ? ' is-chest' : '') + '"><span class="small"><span class="ms-streak__word">' + T('день') + ' </span>' + d.day + '</span>' +
          (d.state === 'done' ? '<span class="ms-streak__mark" aria-label="' + T('получено') + ' +' + d.xp + '">✓</span>'
            : '<b>' + (last ? '<span class="ms-streak__chest" aria-hidden="true">★</span>' : '') + '+' + d.xp + '</b>') + '</li>';
      }).join('') + '</ol>';
  }

  // Всплывающая награда над серией: «+20 опыта» поднимается и гаснет (без анимации при reduced-motion).
  function burst(el, text) {
    var n = document.createElement('span');
    n.className = 'ms-xpburst';
    n.textContent = text;
    n.setAttribute('role', 'status');
    el.appendChild(n);
    var days = el.querySelectorAll('.ms-streak__day.is-done');
    if (days.length) days[days.length - 1].classList.add('is-just');
    setTimeout(function () { n.remove(); }, 1600);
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
        .then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || T('Ошибка')); return d; }); })
        .then(function (d) {
          mount(el, d.streak, Object.assign({}, opts, { hideWhenClaimed: false }));
          burst(el, '+' + d.xp + ' ' + T('опыта'));
          if (opts.onClaim) opts.onClaim(d);
        })
        .catch(function (e) { b.disabled = false; b.textContent = e.message; });
    };
  }

  window.MSStreak = { mount: mount };
})();
