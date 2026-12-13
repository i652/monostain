/* Запись партии: повтор по кадрам и проверка честности кубиков (commit–reveal). */
(function () {
  'use strict';
  var root = document.getElementById('ms-replay');
  if (!root) return;
  var B = window.MSBoard;
  var $ = function (id) { return document.getElementById(id); };
  var els = {
    svg: $('ms-svg'), players: $('ms-players'), log: $('ms-log'), title: $('ms-title'), dice: $('ms-dice'),
    seek: $('ms-seek'), pos: $('ms-pos'), play: $('ms-play'), prev: $('ms-prev'), next: $('ms-next'), speed: $('ms-speed'),
    hash: $('ms-hash'), verify: $('ms-verify'), out: $('ms-verify-out'), error: $('ms-error')
  };
  var MODE = { classic: 'Классика', blitz: 'Блиц', landlord: 'Рантье', auction: 'Торги', teams: 'Команды 2×2', credit: 'Кредит', nojail: 'Без тюрьмы', speed: 'Скорость' };
  var R = null;
  var board = B.create(els.svg, {});
  var idx = 0;
  var timer = null;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }

  function stateAt(i) {
    var f = R.frames[i];
    var props = {};
    Object.keys(f.pr || {}).forEach(function (pos) {
      var v = f.pr[pos];
      props[pos] = { owner: v[0], houses: v[1], mortgaged: !!v[2] };
    });
    return {
      board: R.board,
      players: R.players.map(function (p, k) {
        var fp = f.p[k] || [0, 0, 0];
        return { name: p.name, color: p.color, skin: p.skin, team: p.team, bot: p.bot, pos: fp[0], cash: fp[1], out: !!fp[2] };
      }),
      props: props, turn: f.turn, phase: f.ph, dice: f.dice, round: f.r
    };
  }

  function render(animate) {
    var s = stateAt(idx);
    board.opts.noAnim = !animate;
    board.update(s);
    els.title.textContent = (MODE[R.rules.mode] || 'Классика') + ' · ' + R.board_name + ' · раунд ' + s.round;
    els.dice.innerHTML = s.dice ? s.dice.map(function (v) { return '<span class="ms-die">' + v + '</span>'; }).join('') : '';
    els.players.innerHTML = s.players.map(function (p, i) {
      var win = R.winner === i && idx === R.frames.length - 1;
      return '<div class="ms-player' + (s.turn === i && s.phase !== 'finished' ? ' is-turn' : '') + (p.out ? ' is-out' : '') + '">' +
        '<span class="ms-player__dot" style="background:' + B.TOKEN_COLORS[p.color % 8] + '"></span>' +
        '<span class="ms-player__name">' + esc(p.name) + '</span>' +
        '<span class="ms-player__cash">' + B.money(p.cash) + '</span>' +
        '<span class="ms-player__meta">' + (p.bot ? '<span class="ms-pill">бот</span> ' : '') + (win ? '<span class="ms-pill ms-pill--amber">победитель</span>' : '') + '</span></div>';
    }).join('');
    // Журнал: всё, что произошло до текущего кадра, новые сверху.
    var lines = [];
    for (var k = idx; k >= 0 && lines.length < 60; k--) {
      var lg = R.frames[k].log || [];
      for (var j = lg.length - 1; j >= 0 && lines.length < 60; j--) {
        lines.push('<div class="ms-log__item ms-log__item--' + esc(lg[j][0]) + (k === idx ? ' is-new' : '') + '">' + esc(lg[j][1]) + '</div>');
      }
    }
    els.log.innerHTML = lines.join('');
    els.seek.value = String(idx);
    els.pos.textContent = 'Шаг ' + (idx + 1) + ' из ' + R.frames.length;
  }

  function go(i, animate) {
    idx = Math.max(0, Math.min(R.frames.length - 1, i));
    render(animate);
  }

  function stop() {
    if (timer) clearInterval(timer);
    timer = null;
    els.play.textContent = 'Смотреть';
  }

  function play() {
    if (timer) { stop(); return; }
    if (idx >= R.frames.length - 1) go(0, false);
    els.play.textContent = 'Пауза';
    timer = setInterval(function () {
      if (idx >= R.frames.length - 1) { stop(); return; }
      go(idx + 1, true);
    }, Number(els.speed.value));
  }

  // --- проверка кубиков: те же формулы, что FairDice на сервере
  var enc = new TextEncoder();
  function hex(buf) {
    return Array.prototype.map.call(new Uint8Array(buf), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }
  function dieFn(key) {
    var limit = Math.floor(0xFFFFFFFF / 6) * 6;
    return function die(n) {
      var attempt = 0;
      function tryOnce() {
        return crypto.subtle.sign('HMAC', key, enc.encode(n + ':0:' + attempt)).then(function (sig) {
          var v = new DataView(sig).getUint32(0, false);
          if (v < limit) return (v % 6) + 1;
          attempt++;
          return tryOnce();
        });
      }
      return tryOnce();
    };
  }

  function verify() {
    if (!window.crypto || !crypto.subtle) {
      els.out.textContent = 'Браузер не поддерживает проверку (нужен HTTPS).';
      return;
    }
    els.verify.disabled = true;
    els.out.textContent = 'Проверяем…';
    var seed = R.seed;
    crypto.subtle.digest('SHA-256', enc.encode(seed)).then(function (h) {
      if (hex(h) !== R.seed_hash) {
        els.out.innerHTML = '<span class="ms-error">Отпечаток не совпал с раскрытым секретом.</span>';
        throw new Error('stop');
      }
      return crypto.subtle.importKey('raw', enc.encode(seed), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    }).then(function (key) {
      var die = dieFn(key);
      var checks = [];
      var prevRn = 0;
      R.frames.forEach(function (f, i) {
        if (f.rn > prevRn && f.dice) {
          var from = f.rn - f.dice.length + 1;
          checks.push({ frame: i, from: from, dice: f.dice.slice(), gap: from !== prevRn + 1 });
        }
        prevRn = Math.max(prevRn, f.rn);
      });
      var bad = 0;
      var total = 0;
      return checks.reduce(function (p, c) {
        return p.then(function () {
          return Promise.all(c.dice.map(function (_, k) { return die(c.from + k); })).then(function (vals) {
            vals.forEach(function (v, k) {
              total++;
              var expect = k === 2 ? ((v - 1) % 3) + 1 : v; // третий кубик «Скорости» — 1..3
              if (expect !== c.dice[k]) bad++;
            });
          });
        });
      }, Promise.resolve()).then(function () {
        els.out.innerHTML = bad === 0
          ? '<span class="ms-pill ms-pill--amber">Совпали все ' + total + ' значений кубиков</span> Отпечаток секрета тоже совпал: броски были определены до начала партии.'
          : '<span class="ms-error">Не совпало ' + bad + ' из ' + total + '.</span>';
      });
    }).catch(function (e) {
      if (e && e.message !== 'stop') els.out.textContent = 'Не удалось проверить: ' + e.message;
    }).then(function () { els.verify.disabled = false; });
  }

  fetch(root.getAttribute('data-src'), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
    .then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || 'Ошибка'); return d; }); })
    .then(function (d) {
      R = d;
      board.setBoard(R.board);
      els.seek.max = String(R.frames.length - 1);
      els.hash.textContent = 'Отпечаток: ' + R.seed_hash;
      go(R.frames.length - 1, false);
    })
    .catch(function (e) {
      els.error.textContent = e.message;
      els.error.classList.remove('hidden');
    });

  els.seek.addEventListener('input', function () { stop(); go(Number(els.seek.value), false); });
  els.prev.addEventListener('click', function () { stop(); go(idx - 1, false); });
  els.next.addEventListener('click', function () { stop(); go(idx + 1, true); });
  els.play.addEventListener('click', play);
  els.speed.addEventListener('change', function () { if (timer) { stop(); play(); } });
  els.verify.addEventListener('click', verify);
  document.addEventListener('keydown', function (ev) {
    if (!R || ev.target.closest('input,select,textarea')) return;
    if (ev.key === 'ArrowLeft') { stop(); go(idx - 1, false); }
    if (ev.key === 'ArrowRight') { stop(); go(idx + 1, true); }
    if (ev.key === ' ') { ev.preventDefault(); play(); }
  });
})();
