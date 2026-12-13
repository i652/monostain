/* Моностейн: события партии «отыгрываются» прямо на поле — монеты, домики, штампы, решётка.
   Источник — свежие записи журнала с полем x (клетка, игрок, сумма), которые присылает сервер.
   Лёгкие SVG-эффекты на одном цикле requestAnimationFrame; при prefers-reduced-motion — только короткие подписи без движения. */
(function () {
  'use strict';

  var NS = 'http://www.w3.org/2000/svg';
  var B = window.MSBoard;
  if (!B) return;
  var reduceQ = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
  function reduced() { return !!(reduceQ && reduceQ.matches); }
  var tr = typeof window.T === 'function' ? window.T : function (s) { return s; };

  function el(name, attrs, parent) {
    var n = document.createElementNS(NS, name);
    if (attrs) Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (parent) parent.appendChild(n);
    return n;
  }
  function txt(parent, x, y, s, cls, size) {
    var t = el('text', { x: x, y: y, 'text-anchor': 'middle', class: cls || '' }, parent);
    if (size) t.setAttribute('font-size', size);
    t.textContent = s;
    return t;
  }

  // ------------------------------------------------------------------ движок анимаций

  var tweens = [];
  var raf = 0;
  function loop(now) {
    raf = 0;
    for (var i = tweens.length - 1; i >= 0; i--) {
      var t = tweens[i];
      if (now < t.at) continue;
      var k = Math.min(1, (now - t.at) / t.dur);
      try { t.step(t.ease ? t.ease(k) : k, k); } catch (e) { k = 1; }
      if (k >= 1) {
        tweens.splice(i, 1);
        if (t.done) t.done();
      }
    }
    if (tweens.length) raf = requestAnimationFrame(loop);
  }
  /** Анимация: step(e, k) на каждом кадре; e — после сглаживания, k — линейное время 0..1. */
  function tween(dur, step, opts) {
    opts = opts || {};
    tweens.push({ at: performance.now() + (opts.delay || 0), dur: Math.max(1, dur), step: step, ease: opts.ease, done: opts.done });
    if (!raf) raf = requestAnimationFrame(loop);
  }
  var E = {
    out: function (k) { return 1 - Math.pow(1 - k, 3); },
    inq: function (k) { return k * k; },
    back: function (k) { var c = 1.70158; return 1 + (c + 1) * Math.pow(k - 1, 3) + c * Math.pow(k - 1, 2); },
    bounce: function (k) {
      if (k < 1 / 2.75) return 7.5625 * k * k;
      if (k < 2 / 2.75) { k -= 1.5 / 2.75; return 7.5625 * k * k + 0.75; }
      if (k < 2.5 / 2.75) { k -= 2.25 / 2.75; return 7.5625 * k * k + 0.9375; }
      k -= 2.625 / 2.75; return 7.5625 * k * k + 0.984375;
    }
  };
  function at(n, x, y, s, r) {
    n.setAttribute('transform', 'translate(' + x.toFixed(1) + ',' + y.toFixed(1) + ')' + (s !== undefined && s !== 1 ? ' scale(' + s.toFixed(3) + ')' : '') + (r ? ' rotate(' + r.toFixed(1) + ')' : ''));
  }
  /** Появиться, подержаться и исчезнуть, потом удалить узел. */
  function life(n, hold, fade) {
    fade = fade || 350;
    tween(fade, function (e) { n.setAttribute('opacity', String(1 - e)); }, { delay: hold, done: function () { n.remove(); } });
  }

  // ------------------------------------------------------------------ эффекты

  function Fx(board, opts) {
    this.board = board;
    this.opts = opts || {};
    this.queue = [];
    this.running = false;
  }

  Fx.prototype.layer = function () {
    var g = this.board.gFx;
    if (!g || !g.parentNode) return null;
    return g;
  };
  Fx.prototype.cell = function (pos) {
    var c = this.board.board && this.board.board.cells[pos];
    return c ? this.board.center(Number(pos)) : null;
  };
  Fx.prototype.token = function (pi, fallbackPos) {
    return (pi !== null && pi !== undefined && this.board.tokenXY(pi)) || (fallbackPos !== undefined ? this.cell(fallbackPos) : null);
  };
  Fx.prototype.color = function (pi) {
    var s = this.state;
    var p = s && s.players && s.players[pi];
    return p ? B.TOKEN_COLORS[p.color % 8] : 'var(--ms-indigo)';
  };
  Fx.prototype.w = function () { return this.board.sx || B.CELL; };

  /** Всплывающая подпись: «+200», «Куплено!»… поднимается и тает. */
  Fx.prototype.float = function (x, y, label, cls, delay, size) {
    var g = this.layer();
    if (!g) return;
    var n = el('g', { class: 'ms-fx-float ' + (cls || '') }, g);
    txt(n, 0, 0, label, '', Math.round((size || 20) * 1.3));
    at(n, x, y);
    n.setAttribute('opacity', '0');
    var rise = reduced() ? 0 : 34;
    tween(1200, function (e, k) {
      at(n, x, y - rise * e);
      n.setAttribute('opacity', String(k < 0.15 ? k / 0.15 : k > 0.7 ? (1 - k) / 0.3 : 1));
    }, { delay: delay || 0, ease: E.out, done: function () { n.remove(); } });
  };
  Fx.prototype.money = function (x, y, n, delay) {
    if (!n) return;
    this.float(x, y - 22, (n > 0 ? '+' : '−') + B.money(Math.abs(n)), n > 0 ? 'is-up' : 'is-down', delay);
  };

  /** Обводка клетки, которая расходится волной. */
  Fx.prototype.pulse = function (pos, color, delay) {
    var c = this.cell(pos);
    var g = this.layer();
    if (!c || !g) return;
    var w = this.w();
    var r = el('rect', { class: 'ms-fx-pulse', x: -w / 2, y: -B.CELL / 2, width: w, height: B.CELL, rx: 10 }, g);
    r.style.stroke = color || '';
    at(r, c.x, c.y);
    if (reduced()) { life(r, 500); return; }
    r.setAttribute('opacity', '0');
    tween(650, function (e, k) { at(r, c.x, c.y, 1 + 0.18 * e); r.setAttribute('opacity', String(1 - k)); }, { delay: delay || 0, ease: E.out, done: function () { r.remove(); } });
  };

  /** Штамп поверх клетки: «Куплено!», «Продано!», «Залог». */
  Fx.prototype.stamp = function (pos, label, cls, delay) {
    var c = this.cell(pos);
    var g = this.layer();
    if (!c || !g) return;
    var n = el('g', { class: 'ms-fx-stamp ' + (cls || '') }, g);
    var w = Math.min(this.w() + 10, 16 + label.length * 13);
    el('rect', { x: -w / 2, y: -18, width: w, height: 34, rx: 7 }, n);
    txt(n, 0, 7, label, '', 20);
    at(n, c.x, c.y - 8, 1, -8);
    n.setAttribute('opacity', '0');
    if (reduced()) { n.setAttribute('opacity', '1'); life(n, 900); return; }
    tween(380, function (e, k) { at(n, c.x, c.y - 8, 2.2 - 1.2 * e, -8); n.setAttribute('opacity', String(Math.min(1, k * 3))); },
      { delay: delay || 0, ease: E.back, done: function () { life(n, 800); } });
  };

  /** Искры/конфетти из точки. */
  Fx.prototype.burst = function (x, y, color, count, spread, delay) {
    var g = this.layer();
    if (!g || reduced()) return;
    count = count || 8;
    spread = spread || 40;
    for (var i = 0; i < count; i++) {
      (function (i) {
        var a = (Math.PI * 2 * i) / count + Math.random() * 0.5;
        var d = spread * (0.6 + Math.random() * 0.6);
        var p = el('rect', { class: 'ms-fx-spark', x: -3, y: -3, width: 6, height: 6, rx: 1.5 }, g);
        if (color) p.style.fill = color;
        p.setAttribute('opacity', '0');
        var spin = Math.random() * 360;
        tween(700, function (e, k) {
          at(p, x + Math.cos(a) * d * e, y + Math.sin(a) * d * e + 20 * k * k, 1, spin * k);
          p.setAttribute('opacity', String(1 - k));
        }, { delay: (delay || 0) + i * 12, ease: E.out, done: function () { p.remove(); } });
      })(i);
    }
  };

  /** Монетка: кружок с рёбрышком и знаком. */
  function coin(parent) {
    var c = el('g', { class: 'ms-fx-coin' }, parent);
    el('circle', { r: 10 }, c);
    el('circle', { r: 6, class: 'ms-fx-coin__in' }, c);
    return c;
  }
  /** Монеты летят дугой из точки в точку. */
  Fx.prototype.coins = function (from, to, n, delay, onArrive) {
    var g = this.layer();
    if (!g || !from || !to) { if (onArrive) onArrive(); return; }
    if (reduced()) { if (onArrive) onArrive(); return; }
    n = Math.max(2, Math.min(8, n || 4));
    var arrived = false;
    for (var i = 0; i < n; i++) {
      (function (i) {
        var c = coin(g);
        c.setAttribute('opacity', '0');
        var lift = 50 + Math.random() * 30;
        var jx = (Math.random() - 0.5) * 16;
        tween(620, function (e, k) {
          var x = from.x + (to.x - from.x) * e + jx * (1 - k);
          var y = from.y + (to.y - from.y) * e - Math.sin(Math.PI * e) * lift;
          at(c, x, y, 1, 0);
          c.setAttribute('opacity', String(k < 0.1 ? k * 10 : 1));
        }, {
          delay: (delay || 0) + i * 70, ease: E.out,
          done: function () {
            c.remove();
            if (!arrived && onArrive) { arrived = true; onArrive(); }
          }
        });
      })(i);
    }
  };
  /** Фонтан монет из клетки (зарплата, ярмарка). */
  Fx.prototype.fountain = function (x, y, n, delay) {
    var g = this.layer();
    if (!g || reduced()) return;
    for (var i = 0; i < n; i++) {
      (function (i) {
        var c = coin(g);
        c.setAttribute('opacity', '0');
        var vx = (Math.random() - 0.5) * 90;
        var h = 60 + Math.random() * 40;
        tween(800, function (e, k) {
          at(c, x + vx * k, y - (4 * h * k * (1 - k)), 1, 0);
          c.setAttribute('opacity', String(k > 0.8 ? (1 - k) * 5 : 1));
        }, { delay: (delay || 0) + i * 45, done: function () { c.remove(); } });
      })(i);
    }
  };

  /** Домик (или отель) падает на клетку и подпрыгивает, из-под него — пыль. */
  Fx.prototype.house = function (pos, hotel, delay) {
    var c = this.cell(pos);
    var g = this.layer();
    if (!c || !g) return;
    var n = el('g', { class: 'ms-fx-house' + (hotel ? ' is-hotel' : '') }, g);
    if (hotel) {
      el('rect', { x: -14, y: -34, width: 28, height: 34, rx: 2 }, n);
      [-8, 2].forEach(function (yy) { [-7, 3].forEach(function (xx) { el('rect', { class: 'ms-fx-win', x: xx, y: -30 + yy + 8, width: 4, height: 5 }, n); }); });
      el('path', { class: 'ms-fx-flag', d: 'M0,-34 L0,-46 L9,-42 L0,-39' }, n);
    } else {
      el('path', { d: 'M-12,0 L-12,-14 L0,-24 L12,-14 L12,0 Z' }, n);
      el('rect', { class: 'ms-fx-win', x: -3, y: -9, width: 6, height: 9 }, n);
    }
    var gx = c.x, gy = c.y + 10;
    if (reduced()) { at(n, gx, gy, 1.4); life(n, 900); return; }
    n.setAttribute('opacity', '0');
    var self = this;
    tween(560, function (e, k) {
      at(n, gx, gy - 90 * (1 - e), (hotel ? 0.6 + 0.4 * Math.min(1, k * 2) : 1) * 1.4);
      n.setAttribute('opacity', String(Math.min(1, k * 4)));
    }, {
      delay: delay || 0, ease: E.bounce,
      done: function () {
        self.dust(gx, gy);
        if (hotel) self.burst(gx, gy - 40, null, 12, 46);
        life(n, 500, 300);
      }
    });
  };
  Fx.prototype.dust = function (x, y) {
    var g = this.layer();
    if (!g || reduced()) return;
    [-1, 1, -0.5, 0.5].forEach(function (dir, i) {
      var d = el('circle', { class: 'ms-fx-dust', r: 5 }, g);
      tween(520, function (e, k) {
        at(d, x + dir * 26 * e, y - 4 - 6 * e, 1 + e);
        d.setAttribute('opacity', String(0.8 * (1 - k)));
      }, { delay: i * 30, ease: E.out, done: function () { d.remove(); } });
    });
  };

  /** Решётка опускается на клетку (тюрьма) или поднимается (свобода). */
  Fx.prototype.bars = function (pos, free, delay) {
    var c = this.cell(pos);
    var g = this.layer();
    if (!c || !g) return;
    var w = this.w();
    var n = el('g', { class: 'ms-fx-bars' }, g);
    for (var i = 0; i < 5; i++) el('rect', { x: -w / 2 + 8 + i * ((w - 22) / 4), y: -B.CELL / 2 + 4, width: 6, height: B.CELL - 8, rx: 3 }, n);
    el('rect', { x: -w / 2 + 4, y: -B.CELL / 2 + 16, width: w - 8, height: 6, rx: 3 }, n);
    if (reduced()) { at(n, c.x, c.y); life(n, 900); return; }
    var from = free ? 0 : -B.CELL, to = free ? -B.CELL : 0;
    at(n, c.x, c.y + from);
    tween(free ? 600 : 520, function (e) {
      at(n, c.x, c.y + from + (to - from) * e);
      if (free) n.setAttribute('opacity', String(1 - e));
    }, { delay: delay || 0, ease: free ? E.inq : E.bounce, done: function () { if (free) n.remove(); else life(n, 900); } });
  };

  /** Карточка «Сюрприза»/«Фонда» переворачивается над клеткой. */
  Fx.prototype.card = function (pos, deck, delay) {
    var c = this.cell(pos);
    var g = this.layer();
    if (!c || !g) return;
    var n = el('g', { class: 'ms-fx-card' + (deck === 'chest' ? ' is-chest' : '') }, g);
    el('rect', { x: -20, y: -28, width: 40, height: 56, rx: 6 }, n);
    txt(n, 0, 10, deck === 'chest' ? '★' : '?', '', 28);
    if (reduced()) { at(n, c.x, c.y - 30); life(n, 1100); return; }
    n.setAttribute('opacity', '0');
    tween(800, function (e, k) {
      var flip = Math.abs(Math.cos(Math.PI * 2 * e));
      n.setAttribute('transform', 'translate(' + c.x + ',' + (c.y - 50 * e) + ') scale(' + Math.max(0.05, flip).toFixed(3) + ',1)');
      n.setAttribute('opacity', String(Math.min(1, k * 4)));
    }, { delay: delay || 0, ease: E.out, done: function () { life(n, 700); } });
  };

  /** Значок с покачиванием: молоток аукциона, замок залога, рукопожатие, корона. */
  Fx.prototype.icon = function (x, y, glyph, opts) {
    var g = this.layer();
    if (!g) return;
    opts = opts || {};
    var n = el('g', { class: 'ms-fx-icon' }, g);
    txt(n, 0, 12, glyph, '', Math.round((opts.size || 34) * 1.25));
    if (reduced()) { at(n, x, y); life(n, opts.hold || 900); return; }
    n.setAttribute('opacity', '0');
    var swing = opts.swing || 0;
    tween(opts.dur || 700, function (e, k) {
      at(n, x, y - (opts.rise || 0) * e, 0.4 + 0.6 * Math.min(1, k * 2.5), swing ? Math.sin(k * Math.PI * 3) * swing * (1 - k) : 0);
      n.setAttribute('opacity', String(Math.min(1, k * 4)));
    }, { delay: opts.delay || 0, ease: E.out, done: function () { life(n, opts.hold || 500); } });
  };

  /** Фишка «разлетается»: кольцо осколков цвета игрока. */
  Fx.prototype.boom = function (x, y, color) {
    var g = this.layer();
    if (!g) return;
    this.icon(x, y - 6, '💥', { size: 40, hold: 300 });
    this.burst(x, y, color, 16, 60);
    if (reduced()) return;
    var ring = el('circle', { class: 'ms-fx-ring', r: 10 }, g);
    ring.style.stroke = color;
    at(ring, x, y);
    tween(600, function (e, k) { ring.setAttribute('r', String(10 + 50 * e)); ring.setAttribute('opacity', String(1 - k)); }, { ease: E.out, done: function () { ring.remove(); } });
  };

  /** Конфетти по всему полю — конец партии и праздничные происшествия. */
  Fx.prototype.confetti = function (n, cells) {
    var g = this.layer();
    if (!g || reduced()) return;
    var vb = this.board.svg.viewBox && this.board.svg.viewBox.baseVal;
    if (!vb) return;
    var colors = ['var(--ms-amber)', 'var(--ms-indigo)', 'var(--ms-ok)', 'var(--ms-error)', 'var(--ms-teal)', 'var(--ms-neon)'];
    var self = this;
    for (var i = 0; i < n; i++) {
      (function (i) {
        var src = cells && cells.length ? self.cell(cells[i % cells.length]) : null;
        var x0 = src ? src.x + (Math.random() - 0.5) * self.w() : vb.x + Math.random() * vb.width;
        var y0 = src ? src.y - 60 : vb.y - 10;
        var fall = src ? 110 : vb.height * (0.5 + Math.random() * 0.5);
        var p = el('rect', { class: 'ms-fx-spark', x: -4, y: -2, width: 8, height: 4, rx: 1 }, g);
        p.style.fill = colors[i % colors.length];
        var sway = 20 + Math.random() * 30;
        var spin = 200 + Math.random() * 400;
        tween(1800 + Math.random() * 900, function (e, k) {
          at(p, x0 + Math.sin(k * 8 + i) * sway, y0 + fall * k, 1, spin * k);
          p.setAttribute('opacity', String(k > 0.8 ? (1 - k) * 5 : 1));
        }, { delay: Math.random() * 700, done: function () { p.remove(); } });
      })(i);
    }
  };

  // ------------------------------------------------------------------ записи журнала → эффекты

  // Эти события происходят там, куда пришла фишка: ждём, пока она дойдёт.
  var AFTER_MOVE = { land: 1, buy: 1, pay: 1, card: 1, auction: 1, jail: 1 };

  Fx.prototype.play = function (entries, state) {
    this.state = state;
    if (!entries || !entries.length || document.hidden) return;
    var self = this;
    entries.forEach(function (l) { if (l && l.x) self.queue.push(l); });
    // Вернулись к вкладке после долгого перерыва — не проигрываем всё подряд.
    if (this.queue.length > 8) this.queue = this.queue.slice(-8);
    if (!this.running) this.next();
  };

  Fx.prototype.next = function () {
    var self = this;
    var l = this.queue.shift();
    if (!l) { this.running = false; return; }
    this.running = true;
    var x = l.x;
    var waited = 0;
    var go = function () {
      if (AFTER_MOVE[l.k] && x.pi !== undefined && x.pi !== null && self.board.isMoving(x.pi) && waited < 6000) {
        waited += 80;
        setTimeout(go, 80);
        return;
      }
      var gap = 0;
      try { gap = self.run(l); } catch (e) { gap = 0; }
      setTimeout(function () { self.next(); }, gap === undefined ? 240 : gap);
    };
    go();
  };

  /** Проиграть одну запись. Возвращает паузу до следующей (мс). */
  Fx.prototype.run = function (l) {
    var x = l.x;
    var self = this;
    var col = x.pi !== undefined && x.pi !== null ? this.color(x.pi) : null;
    var tok = this.token(x.pi, x.pos);
    var c = x.pos !== undefined ? this.cell(x.pos) : null;
    switch (l.k) {
      case 'dice':
        if (x.double && tok) this.float(tok.x, tok.y - 30, tr('Дубль!'), 'is-gold', 0, 22);
        return 80;
      case 'land':
        if (x.pos !== undefined) this.pulse(x.pos, col);
        return 160;
      case 'buy':
        if (!c) return 0;
        this.stamp(x.pos, tr('Куплено!'), 'is-ok');
        this.burst(c.x, c.y, col, 10, 50, 120);
        if (tok) this.money(tok.x, tok.y, x.n, 200);
        return 450;
      case 'auction':
        if (x.sold) {
          if (c) {
            this.icon(c.x + 18, c.y - 30, '🔨', { swing: 40, size: 30 });
            this.stamp(x.pos, tr('Продано!'), 'is-ok', 250);
            this.burst(c.x, c.y, col, 10, 50, 350);
          }
          if (tok) this.money(tok.x, tok.y, x.n, 400);
          return 500;
        }
        if (x.bid) {
          if (tok && c) this.float(c.x, c.y - 26, B.money(x.bid), 'is-bid', 0, 18);
          return 120;
        }
        if (c) {
          this.icon(c.x, c.y - 18, '🔨', { swing: 45, size: 38, hold: 700 });
          this.float(c.x, c.y - 52, tr('Аукцион!'), 'is-gold', 150, 18);
        }
        return 400;
      case 'pay':
        if (!x.n) {
          if (c) this.float(c.x, c.y - 20, tr('Налоговые каникулы'), 'is-gold', 0, 15);
          return 200;
        }
        var from = tok;
        var to = x.to !== null && x.to !== undefined ? this.token(x.to) : null;
        var bank = to || (c ? { x: c.x, y: c.y - 120 } : null);
        if (from) this.money(from.x, from.y, -x.n, 0);
        this.coins(from, bank, Math.ceil(Math.log(x.n + 1) * 1.2), 120, function () {
          if (to) self.money(to.x, to.y, x.n, 0);
          if (to) self.burst(to.x, to.y, 'var(--ms-amber)', 6, 26);
        });
        if (x.rent && c) this.pulse(x.pos, x.to !== null ? this.color(x.to) : null);
        return 520;
      case 'salary':
        if (c) {
          this.fountain(c.x, c.y, 7);
          this.money(c.x, c.y - 10, x.n, 100);
        }
        return 200;
      case 'loan':
        return 0;
      case 'build':
        if (x.sell) {
          if (c) {
            this.icon(c.x, c.y - 10, '🏚️', { rise: 30, size: 26, hold: 200 });
            this.fountain(c.x, c.y, 4, 200);
          }
          if (tok) this.money(tok.x, tok.y, x.n, 300);
          return 300;
        }
        this.house(x.pos, x.h === 5);
        if (tok) this.money(tok.x, tok.y, x.n, 400);
        return 450;
      case 'mortgage':
        if (c) {
          this.icon(c.x, c.y - 8, x.on ? '🔒' : '🔓', { size: 34, swing: x.on ? 0 : 25, hold: 700 });
          if (!x.on) this.burst(c.x, c.y, 'var(--ms-amber)', 8, 40, 200);
        }
        if (tok) this.money(tok.x, tok.y, x.n, 250);
        return 350;
      case 'jail':
        if (x.free) {
          if (x.pos !== undefined) this.bars(x.pos, true);
          if (tok) this.float(tok.x, tok.y - 30, tr('Свобода!'), 'is-ok', 100, 18);
        } else if (x.n) {
          if (tok) { this.icon(tok.x, tok.y - 30, '👮', { size: 28 }); this.money(tok.x, tok.y, x.n, 200); }
        } else if (x.pos !== undefined) {
          this.bars(x.pos, false);
          if (tok) this.icon(tok.x + 20, tok.y - 40, '🚨', { size: 24, swing: 20 });
        }
        return 400;
      case 'card':
        if (x.pos !== undefined) this.card(x.pos, x.deck);
        return 500;
      case 'trade':
        var a = this.token(x.pi);
        var b = this.token(x.to);
        if (a && b) this.icon((a.x + b.x) / 2, (a.y + b.y) / 2 - 20, '🤝', { size: 40, hold: 800 });
        (x.cells || []).forEach(function (pos, i) { self.pulse(pos, null, 150 + i * 90); });
        return 500;
      case 'out':
        if (tok) this.boom(tok.x, tok.y, col);
        return 600;
      case 'finish':
        this.confetti(70);
        if (x.pi !== null && x.pi !== undefined && tok) this.icon(tok.x, tok.y - 34, '👑', { size: 34, hold: 4000, rise: 6 });
        return 0;
      case 'incident':
        return this.incident(l);
    }
    return 0;
  };

  // ------------------------------------------------------------------ редкие происшествия: большое представление

  var SHOW = {
    ufo: { title: tr('Внезапно: НЛО!'), scene: ufoScene },
    quake: { title: tr('Землетрясение!'), scene: quakeScene },
    festival: { title: tr('Фестиваль!'), scene: festivalScene },
    fair: { title: tr('Ярмарка Мишки'), scene: fairScene },
    taxfree: { title: tr('Налоговые каникулы'), scene: taxScene },
    treasure: { title: tr('Мишка нашёл клад!'), scene: treasureScene },
    audit: { title: tr('Налоговая проверка'), scene: auditScene },
    blackout: { title: tr('Блэкаут!'), scene: blackoutScene },
    flood: { title: tr('Наводнение!'), scene: floodScene }
  };

  function treasureScene() {
    return '<div class="ms-show__fair"><img src="/assets/mascot/mishka-hello.svg" alt="" class="ms-show__mishka" width="90" height="90">' +
      '<span class="ms-show__chest" aria-hidden="true">🧰</span><span class="ms-show__rain ms-show__rain--up" aria-hidden="true">' +
      [0, 1, 2, 3, 4].map(function (i) { return '<i style="--i:' + i + '">💎</i>'; }).join('') + '</span></div>';
  }
  function auditScene() {
    return '<svg viewBox="0 0 240 120" class="ms-show__svg ms-show--audit">' +
      '<g class="ms-show__paper"><rect x="70" y="14" width="80" height="96" rx="6"/><path d="M84,36 h52 M84,50 h52 M84,64 h40 M84,78 h48"/></g>' +
      '<text class="ms-show__glass" x="160" y="80" text-anchor="middle" font-size="44">🔍</text>' +
      '<text class="ms-show__stampmark" x="110" y="100" text-anchor="middle" font-size="16">−10%</text></svg>';
  }
  function blackoutScene() {
    return '<svg viewBox="0 0 240 120" class="ms-show__svg ms-show--blackout">' +
      '<rect class="ms-show__night" x="0" y="0" width="240" height="120"/>' +
      '<g class="ms-show__city"><rect class="ms-show__bld" x="30" y="50" width="40" height="70"/><rect class="ms-show__bld" x="90" y="30" width="50" height="90"/><rect class="ms-show__bld" x="160" y="60" width="44" height="60"/></g>' +
      '<g class="ms-show__windows">' + [[40, 60], [55, 80], [100, 44], [120, 64], [105, 90], [170, 72], [186, 92]].map(function (w) { return '<rect x="' + w[0] + '" y="' + w[1] + '" width="8" height="8"/>'; }).join('') + '</g>' +
      '<text x="210" y="34" text-anchor="middle" font-size="26" class="ms-show__bolt">⚡</text></svg>';
  }
  function floodScene() {
    return '<svg viewBox="0 0 240 120" class="ms-show__svg ms-show--flood">' +
      '<text x="70" y="78" text-anchor="middle" font-size="40">🚉</text><text x="170" y="78" text-anchor="middle" font-size="40">⚓</text>' +
      '<path class="ms-show__water" d="M0,90 q15,-8 30,0 t30,0 t30,0 t30,0 t30,0 t30,0 t30,0 t30,0 V120 H0 Z"/>' +
      '<path class="ms-show__water ms-show__water--2" d="M-30,98 q15,-8 30,0 t30,0 t30,0 t30,0 t30,0 t30,0 t30,0 t30,0 t30,0 V120 H-30 Z"/></svg>';
  }

  function ufoScene() {
    return '<svg viewBox="0 0 240 120" class="ms-show__svg ms-show--ufo">' +
      '<g class="ms-show__stars"><circle cx="30" cy="20" r="1.5"/><circle cx="200" cy="14" r="1.2"/><circle cx="120" cy="10" r="1"/><circle cx="170" cy="40" r="1.3"/><circle cx="60" cy="44" r="1"/></g>' +
      '<rect class="ms-show__ground" x="0" y="100" width="240" height="20"/>' +
      '<polygon class="ms-show__beam" points="106,52 134,52 156,102 84,102"/>' +
      '<text class="ms-show__cow" x="120" y="100" text-anchor="middle" font-size="26">🐄</text>' +
      '<g class="ms-show__ufo"><ellipse class="ms-show__dome" cx="120" cy="38" rx="14" ry="12"/><ellipse class="ms-show__saucer" cx="120" cy="46" rx="34" ry="9"/>' +
      '<circle class="ms-show__light" cx="100" cy="47" r="2.5"/><circle class="ms-show__light" cx="120" cy="50" r="2.5"/><circle class="ms-show__light" cx="140" cy="47" r="2.5"/></g></svg>';
  }
  function quakeScene() {
    return '<svg viewBox="0 0 240 120" class="ms-show__svg ms-show--quake">' +
      '<rect class="ms-show__ground" x="0" y="100" width="240" height="20"/>' +
      '<path class="ms-show__crack" d="M70,100 l10,8 l-6,6 l12,6 M160,100 l-8,7 l8,5 l-4,8"/>' +
      '<g class="ms-show__city"><rect class="ms-show__bld" x="44" y="58" width="30" height="42"/><rect class="ms-show__bld ms-show__bld--top" x="44" y="34" width="30" height="24"/>' +
      '<rect class="ms-show__bld" x="104" y="50" width="34" height="50"/><rect class="ms-show__bld ms-show__bld--top" x="104" y="22" width="34" height="28"/>' +
      '<rect class="ms-show__bld" x="166" y="62" width="28" height="38"/><rect class="ms-show__bld ms-show__bld--top" x="166" y="40" width="28" height="22"/></g>' +
      '<g class="ms-show__shield"><path d="M200,16 l18,6 v14 c0,12 -9,18 -18,22 c-9,-4 -18,-10 -18,-22 v-14 z"/><text x="200" y="42" text-anchor="middle" font-size="16">✓</text></g></svg>';
  }
  function festivalScene() {
    return '<svg viewBox="0 0 240 120" class="ms-show__svg ms-show--festival">' +
      '<path class="ms-show__garland" d="M0,18 Q60,48 120,18 T240,18"/>' +
      ['var(--ms-amber)', 'var(--ms-error)', 'var(--ms-ok)', 'var(--ms-indigo)', 'var(--ms-teal)', 'var(--ms-neon)', 'var(--ms-amber)'].map(function (c, i) {
        var x = 20 + i * 33; var y = 18 + 14 * Math.sin((x / 240) * Math.PI * 2 + Math.PI / 2) * -1 + 12;
        return '<circle class="ms-show__lamp" style="fill:' + c + ';animation-delay:' + (i * 0.12) + 's" cx="' + x + '" cy="' + y.toFixed(0) + '" r="6"/>';
      }).join('') +
      '<g class="ms-show__fw" style="--d:0s"><text x="60" y="80" text-anchor="middle" font-size="34">🎆</text></g>' +
      '<g class="ms-show__fw" style="--d:.5s"><text x="180" y="74" text-anchor="middle" font-size="34">🎇</text></g>' +
      '<g class="ms-show__fw" style="--d:.25s"><text x="120" y="104" text-anchor="middle" font-size="34">🎉</text></g></svg>';
  }
  function fairScene() {
    return '<div class="ms-show__fair"><img src="/assets/mascot/mishka-win.svg" alt="" class="ms-show__mishka" width="96" height="96">' +
      '<span class="ms-show__rain" aria-hidden="true">' + [0, 1, 2, 3, 4, 5].map(function (i) { return '<i style="--i:' + i + '">🪙</i>'; }).join('') + '</span></div>';
  }
  function taxScene() {
    return '<svg viewBox="0 0 240 120" class="ms-show__svg ms-show--tax">' +
      '<circle class="ms-show__sun" cx="190" cy="34" r="18"/>' +
      '<rect class="ms-show__sand" x="0" y="96" width="240" height="24"/>' +
      '<text x="60" y="100" text-anchor="middle" font-size="46" class="ms-show__palm">🌴</text>' +
      '<g class="ms-show__zero"><circle cx="128" cy="62" r="26"/><text x="128" y="72" text-anchor="middle" font-size="26">0%</text></g></svg>';
  }

  Fx.prototype.incident = function (l) {
    var x = l.x;
    var show = SHOW[x.code];
    if (!show) return 0;
    var wrap = this.opts.stage;
    var self = this;
    if (wrap) {
      var old = wrap.querySelector('.ms-show');
      if (old) old.remove();
      var box = document.createElement('div');
      box.className = 'ms-show ms-show--' + x.code;
      // Карточка — в той половине поля, где ничего не происходит, чтобы не закрывать эффект на клетках.
      var spots = (x.cells || []).concat(x.pos !== undefined ? [x.pos] : []).map(function (p) { return self.cell(p); }).filter(Boolean);
      if (x.pi !== undefined && x.pi !== null && this.token(x.pi)) spots.push(this.token(x.pi));
      var vbox = this.board.svg.viewBox && this.board.svg.viewBox.baseVal;
      if (spots.length && vbox) {
        var avg = spots.reduce(function (a, p) { return a + p.y; }, 0) / spots.length;
        if (avg < vbox.y + vbox.height / 2) box.classList.add('is-low');
      }
      box.setAttribute('role', 'status');
      box.innerHTML = '<div class="ms-show__card"><div class="ms-show__kicker">' + esc(tr('Происшествие')) + '</div>' +
        '<div class="ms-show__title">' + esc(show.title) + '</div><div class="ms-show__scene">' + show.scene() + '</div>' +
        '<p class="ms-show__text">' + esc(this.opts.text ? this.opts.text(l) : l.m) + '</p>' +
        '<button type="button" class="ms-btn ms-btn--sm" data-show-close>' + esc(tr('Понятно')) + '</button></div>';
      wrap.appendChild(box);
      var close = function () { if (!box.parentNode) return; box.classList.add('is-gone'); setTimeout(function () { box.remove(); }, 300); };
      box.addEventListener('click', close);
      setTimeout(close, 6500);
    }
    // На самом поле — свой эффект.
    var cells = x.cells || [];
    switch (x.code) {
      case 'ufo':
        var c = this.cell(x.pos);
        if (c) {
          this.ufo(c);
          if (x.pi !== undefined && x.pi !== null) {
            var tk = this.token(x.pi);
            if (tk) setTimeout(function () { self.money(tk.x, tk.y, x.n, 0); self.burst(tk.x, tk.y, 'var(--ms-amber)', 8, 30); }, 2600);
          }
        }
        break;
      case 'quake':
        var svg = this.board.svg;
        if (!reduced()) {
          svg.classList.remove('is-quake');
          void svg.getBoundingClientRect();
          svg.classList.add('is-quake');
          setTimeout(function () { svg.classList.remove('is-quake'); }, 1600);
        }
        cells.forEach(function (pos, i) {
          var p = self.cell(pos);
          if (!p) return;
          setTimeout(function () {
            self.dust(p.x, p.y - 30);
            self.icon(p.x, p.y - 20, '🏚️', { size: 30, hold: 600 });
            self.icon(p.x + 24, p.y - 40, '🛡️', { size: 24, delay: 900, hold: 1200 });
          }, 500 + i * 200);
        });
        break;
      case 'festival':
        cells.forEach(function (pos, i) {
          self.pulse(pos, 'var(--ms-amber)', i * 150);
          var p = self.cell(pos);
          if (p) self.icon(p.x, p.y - 26, '🎉', { size: 30, delay: 200 + i * 150, hold: 1600, swing: 20 });
        });
        this.confetti(40, cells);
        break;
      case 'fair':
        (this.state && this.state.players || []).forEach(function (p, i) {
          if (p.out) return;
          var t = self.token(i);
          if (!t) return;
          self.coins({ x: t.x, y: t.y - 160 }, t, 4, 600 + i * 150, function () { self.money(t.x, t.y, x.n, 0); });
        });
        break;
      case 'treasure':
      case 'audit':
        var t0 = this.token(x.pi);
        if (t0) {
          this.icon(t0.x, t0.y - 40, x.code === 'treasure' ? '💎' : '🔍', { size: 34, delay: 600, hold: 1600, swing: 20 });
          if (x.code === 'treasure') this.fountain(t0.x, t0.y, 8, 900);
          else this.coins(t0, { x: t0.x, y: t0.y - 150 }, 4, 900);
          setTimeout(function () { self.money(t0.x, t0.y, x.n, 0); }, 1100);
        }
        break;
      case 'blackout':
      case 'flood':
        cells.forEach(function (pos, i) {
          var p = self.cell(pos);
          if (!p) return;
          self.pulse(pos, x.code === 'flood' ? 'var(--ms-harbor)' : 'var(--ms-text)', 300 + i * 150);
          self.icon(p.x, p.y - 22, x.code === 'flood' ? '🌊' : '🔌', { size: 32, delay: 400 + i * 150, hold: 2000, swing: 15 });
        });
        break;
      case 'taxfree':
        cells.forEach(function (pos, i) {
          var p = self.cell(pos);
          if (!p) return;
          self.icon(p.x, p.y - 20, '🏖️', { size: 34, delay: 400 + i * 200, hold: 2000 });
          self.stamp(pos, '0', 'is-gold', 700 + i * 200);
        });
        break;
    }
    return 1200;
  };

  /** НЛО на поле: прилетает к клетке, луч, корова поднимается, улетает. */
  Fx.prototype.ufo = function (c) {
    var g = this.layer();
    if (!g) return;
    var vb = this.board.svg.viewBox.baseVal;
    var n = el('g', { class: 'ms-fx-ufo' }, g);
    var beam = el('polygon', { class: 'ms-fx-beam', points: '-14,8 14,8 34,96 -34,96' }, n);
    el('ellipse', { class: 'ms-fx-ufo__dome', cx: 0, cy: -6, rx: 15, ry: 13 }, n);
    el('ellipse', { class: 'ms-fx-ufo__saucer', cx: 0, cy: 4, rx: 38, ry: 10 }, n);
    [-20, 0, 20].forEach(function (lx) { el('circle', { class: 'ms-fx-ufo__light', cx: lx, cy: 5, r: 3 }, n); });
    var cow = el('g', { class: 'ms-fx-cow' }, g);
    txt(cow, 0, 10, '🐄', '', 30);
    var hx = c.x, hy = c.y - 96;
    at(cow, c.x, c.y + 6);
    if (reduced()) {
      beam.setAttribute('opacity', '0.6');
      at(n, hx, hy);
      life(n, 2200); life(cow, 1600);
      return;
    }
    beam.setAttribute('opacity', '0');
    var sx = vb.x - 60, sy = vb.y + 20;
    tween(900, function (e) { at(n, sx + (hx - sx) * e, sy + (hy - sy) * e + Math.sin(e * Math.PI) * -30); }, { ease: E.out });
    tween(300, function (e) { beam.setAttribute('opacity', String(0.7 * e)); }, { delay: 1000 });
    tween(1100, function (e, k) {
      at(cow, c.x + Math.sin(k * 12) * 4, c.y + 6 - 90 * e, 1 - 0.6 * e, Math.sin(k * 10) * 15);
      if (k > 0.85) cow.setAttribute('opacity', String((1 - k) / 0.15));
    }, { delay: 1300, ease: E.inq, done: function () { cow.remove(); } });
    tween(250, function (e) { beam.setAttribute('opacity', String(0.7 * (1 - e))); }, { delay: 2450 });
    var ex = vb.x + vb.width + 80, ey = vb.y - 40;
    tween(800, function (e) { at(n, hx + (ex - hx) * e, hy + (ey - hy) * e, 1 - 0.4 * e); }, { delay: 2700, ease: E.inq, done: function () { n.remove(); } });
  };

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (ch) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
    });
  }

  window.MSFx = { create: function (board, opts) { return new Fx(board, opts); } };
})();
