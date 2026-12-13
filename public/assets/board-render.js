/* Моностейн: отрисовка поля-графа в SVG. Общая для комнаты, лобби и редактора. */
(function () {
  'use strict';

  var NS = 'http://www.w3.org/2000/svg';
  var S = 100; // размер клетки в единицах viewBox
  var GAP = 4;
  var TOKEN_DY = 14; // сдвиг фишек вниз от центра клетки
  var GROUP_COLORS = ['#8B5E3C', '#7CC4E8', '#C2409A', '#F08A24', '#D93A3A', '#E8C61A', '#2E9E5B', '#2B57C7', '#159A9C', '#5B6270', '#8A5A00', '#272AA8'];
  var TOKEN_COLORS = ['#3B3FD8', '#F2A900', '#2E8A52', '#C23B3B', '#159A9C', '#C2409A', '#8B5E3C', '#14171F'];
  var TYPE_FILL = {
    go: '#FFF1C7', jail: '#EEF0F3', go_to_jail: '#FBE9E9', free: '#E8F6F6',
    chance: '#E8F6F6', chest: '#E8F6F6', tax: '#F7F8FA', railroad: '#FFFFFF', utility: '#FFFFFF', property: '#FFFFFF'
  };
  // Иконки клеток — символы cell-* из спрайта (public/assets/icons/sprite.svg).
  var TYPE_ICON = { go: 1, jail: 1, go_to_jail: 1, free: 1, chance: 1, chest: 1, tax: 1, railroad: 1, utility: 1 };
  function spriteUrl() {
    var m = document.querySelector('meta[name="ms-sprite"]');
    return (m && m.content) || '/assets/icons/sprite.svg';
  }

  function el(name, attrs, parent) {
    var n = document.createElementNS(NS, name);
    if (attrs) {
      for (var k in attrs) {
        if (Object.prototype.hasOwnProperty.call(attrs, k) && attrs[k] !== null && attrs[k] !== undefined) {
          n.setAttribute(k, attrs[k]);
        }
      }
    }
    if (parent) parent.appendChild(n);
    return n;
  }

  function entries(obj) {
    if (!obj) return [];
    if (Array.isArray(obj)) {
      var out = [];
      obj.forEach(function (v, i) { if (v !== null && v !== undefined) out.push([i, v]); });
      return out;
    }
    return Object.keys(obj).map(function (k) { return [Number(k), obj[k]]; });
  }

  function bounds(cells) {
    var b = { minX: Infinity, minY: Infinity, maxX: -Infinity, maxY: -Infinity };
    cells.forEach(function (c) {
      b.minX = Math.min(b.minX, c.x); b.minY = Math.min(b.minY, c.y);
      b.maxX = Math.max(b.maxX, c.x); b.maxY = Math.max(b.maxY, c.y);
    });
    if (!isFinite(b.minX)) { b = { minX: 0, minY: 0, maxX: 10, maxY: 10 }; }
    return b;
  }

  var VOWELS = /[аеёиоуыэюяaeiouy]/i;
  var LETTER = /[а-яёa-z]/i;
  /** Длинное слово режем по слогу («Универси-тетский», «Театраль-ная», «Восточ-ный»), иначе — по длине. */
  function hyphenate(word, max) {
    // Сначала — после гласной или «ь/й», и только если таких мест нет — между согласными.
    for (var pass = 0; pass < 2; pass++) {
      for (var i = Math.min(max - 1, word.length - 2); i >= 3; i--) {
        var prev = word.charAt(i - 1), cur = word.charAt(i), next = word.charAt(i + 1);
        if (!LETTER.test(prev) || !LETTER.test(cur) || /[ьъй]/i.test(cur) || /[ьъ]/i.test(next)) continue;
        if (!VOWELS.test(word.slice(0, i)) || !VOWELS.test(word.slice(i))) continue;
        var good = pass === 0 ? ((VOWELS.test(prev) && !VOWELS.test(cur)) || /[ьй]/i.test(prev)) : (!VOWELS.test(prev) && !VOWELS.test(cur));
        if (good) return [word.slice(0, i) + '-', word.slice(i)];
      }
    }
    return [word.slice(0, max - 1) + '-', word.slice(max - 1)];
  }

  /** Перенос названия по словам в 1–3 строки; длинные слова — с переносом по слогам. */
  function wrap(text, max) {
    var words = String(text).split(/\s+/).filter(Boolean);
    var lines = [];
    var cur = '';
    while (words.length) {
      var w = words.shift();
      if ((cur + ' ' + w).trim().length <= max) {
        cur = (cur + ' ' + w).trim();
      } else if (w.length > max) {
        var parts = hyphenate(w, max);
        if (cur) lines.push(cur);
        cur = parts[0];
        words.unshift(parts[1]);
      } else {
        if (cur) lines.push(cur);
        cur = w;
      }
    }
    if (cur) lines.push(cur);
    if (lines.length > 3) {
      lines = lines.slice(0, 3);
      lines[2] = lines[2].replace(/-$/, '').slice(0, max - 1) + '…';
    }
    return lines;
  }

  function money(n) {
    return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  }

  function Board(svg, opts) {
    this.svg = svg;
    this.opts = opts || {};
    this.cellNodes = {};
    this.tokenNodes = {};
    this.shown = {}; // показанная позиция фишки игрока
    this.anim = {};
    this.hopping = {}; // фишка в прыжке: её положение задаёт animate(), а не placeTokens()
    this.board = null;
    this.sx = S; // ширина клетки: на широком экране клетки шире, чем выше (высота всегда S)
  }

  Board.prototype.center = function (pos) {
    var c = this.board.cells[pos];
    return { x: (c.x - this.b.minX) * (this.sx + GAP) + this.sx / 2, y: (c.y - this.b.minY) * (S + GAP) + S / 2 };
  };

  Board.prototype.setBoard = function (board) {
    var self = this;
    this.board = board;
    var svg = this.svg;
    while (svg.firstChild) svg.removeChild(svg.firstChild);
    this.cellNodes = {};
    this.tokenNodes = {};
    this.shown = {};
    var list = entries(board.cells).map(function (e) { return e[1]; });
    if (this.opts.grid) this.sx = S;
    var SX = this.sx;
    this.b = this.opts.grid ? { minX: 0, minY: 0, maxX: this.opts.grid.w - 1, maxY: this.opts.grid.h - 1 } : bounds(list);
    var w = (this.b.maxX - this.b.minX + 1) * (SX + GAP) - GAP;
    var h = (this.b.maxY - this.b.minY + 1) * (S + GAP) - GAP;
    svg.setAttribute('viewBox', '-6 -6 ' + (w + 12) + ' ' + (h + 12));
    svg.setAttribute('class', (svg.getAttribute('class') || '').replace(/\bms-board\b/, '') + ' ms-board');

    var defs = el('defs', null, svg);
    var marker = el('marker', { id: 'ms-arrow', viewBox: '0 0 10 10', refX: '8', refY: '5', markerWidth: '5', markerHeight: '5', orient: 'auto-start-reverse' }, defs);
    el('path', { d: 'M0,0 L10,5 L0,10 z', fill: '#3B3FD8' }, marker);
    var hatch = el('pattern', { id: 'ms-hatch', width: '8', height: '8', patternUnits: 'userSpaceOnUse', patternTransform: 'rotate(45)' }, defs);
    el('rect', { width: '8', height: '8', fill: 'rgba(255,255,255,0.0)' }, hatch);
    el('line', { x1: '0', y1: '0', x2: '0', y2: '8', stroke: 'rgba(20,23,31,0.18)', 'stroke-width': '4' }, hatch);

    if (this.opts.grid) {
      var gEmpty = el('g', { class: 'ms-empty' }, svg);
      for (var gy = 0; gy < this.opts.grid.h; gy++) {
        for (var gx = 0; gx < this.opts.grid.w; gx++) {
          el('rect', { class: 'g-empty', x: gx * (S + GAP), y: gy * (S + GAP), width: S, height: S, rx: 8, 'data-x': gx, 'data-y': gy }, gEmpty);
        }
      }
    }
    // Иллюстрация тематического поля. SVG разбирается на рисунки (группы верхнего уровня с transform),
    // и каждый рисунок встаёт в своё пустое место сетки — туда, где нет клеток и дорожек.
    // Растровая картинка (webp/png) по-прежнему лежит под клетками во внутренней области.
    // Поле без темы получает общий городской рисунок (opts.defaultArt), чтобы середина не пустовала.
    var artUrl = typeof board.art === 'string' ? board.art : this.opts.defaultArt;
    if (typeof artUrl === 'string' && /^\/assets\/boards\/[a-z0-9_-]+\.(svg|webp|png)$/.test(artUrl) && !this.opts.grid) {
      this.gArt = el('g', { class: 'ms-board-art-spots', 'aria-hidden': 'true' }, svg);
      if (/\.svg$/.test(artUrl)) {
        this.drawArt(board, list, artUrl);
      } else {
        var ix = SX + GAP, iy = S + GAP, iw = w - 2 * (SX + GAP), ih = h - 2 * (S + GAP);
        if (iw > 0 && ih > 0) {
          var art = el('image', { class: 'ms-board-art', x: ix, y: iy, width: iw, height: ih, preserveAspectRatio: 'xMidYMid slice' }, this.gArt);
          art.setAttribute('href', artUrl);
        }
      }
    }
    this.gLinks = el('g', { class: 'ms-links' }, svg);
    this.gCells = el('g', { class: 'ms-cells' }, svg);
    this.gMarks = el('g', { class: 'ms-marks' }, svg);
    this.gTokens = el('g', { class: 'ms-tokens' }, svg);
    // Слой анимаций событий (board-fx.js): поверх фишек, клики проходят насквозь.
    this.gFx = el('g', { class: 'ms-fx', 'aria-hidden': 'true' }, svg);

    // входящие связи — чтобы показать слияния
    var incoming = {};
    entries(board.links).forEach(function (e) {
      (e[1] || []).forEach(function (to) { incoming[to] = (incoming[to] || 0) + 1; });
    });

    entries(board.cells).forEach(function (e) {
      self.drawCell(e[0], e[1]);
    });

    entries(board.links).forEach(function (e) {
      var from = e[0];
      var outs = e[1] || [];
      outs.forEach(function (to, i) {
        if (!board.cells[to] || !board.cells[from]) return;
        var a = board.cells[from];
        var c = board.cells[to];
        var far = Math.abs(a.x - c.x) + Math.abs(a.y - c.y) > 1;
        var fork = outs.length > 1;
        if (!far && !fork && !(incoming[to] > 1) && !self.opts.allLinks) return;
        var p1 = self.center(from);
        var p2 = self.center(to);
        var dx = p2.x - p1.x;
        var dy = p2.y - p1.y;
        var len = Math.sqrt(dx * dx + dy * dy) || 1;
        var ux = dx / len;
        var uy = dy / len;
        // Соседние клетки: короткая стрелка через зазор, не перекрывая текст.
        var half = Math.abs(ux) * SX / 2 + Math.abs(uy) * S / 2;
        var start = far ? half : half - 4;
        var end = far ? half + 4 : half - 8;
        el('line', {
          x1: p1.x + ux * start, y1: p1.y + uy * start,
          x2: p2.x - ux * end, y2: p2.y - uy * end,
          class: 'ms-link' + (fork && i > 0 ? ' ms-link--alt' : '') + (far ? ' ms-link--far' : ''),
          'marker-end': 'url(#ms-arrow)'
        }, far ? self.gLinks : self.gMarks);
      });
      if (outs.length > 1) {
        var p = self.center(from);
        var g = el('g', { class: 'ms-fork', transform: 'translate(' + (p.x + SX / 2 - 14) + ',' + (p.y - S / 2 + 14) + ')' }, self.gMarks);
        el('circle', { r: '11' }, g);
        var t = el('text', { 'text-anchor': 'middle', y: '5' }, g);
        t.textContent = '⑂';
      }
    });
  };

  /**
   * Пустые места для рисунков: прямоугольники сетки без клеток, от крупных к мелким, без пересечений.
   * Оценка — сторона квадрата, который в них помещается (рисунки близки к квадрату), затем площадь.
   * Возвращает [{x, y, w, h}] в клетках сетки относительно minX/minY.
   */
  function artSpots(cells, b, limit) {
    var W = b.maxX - b.minX + 1, H = b.maxY - b.minY + 1;
    var busy = [];
    for (var y = 0; y < H; y++) { busy.push([]); for (var x = 0; x < W; x++) busy[y].push(false); }
    cells.forEach(function (c) { busy[c.y - b.minY][c.x - b.minX] = true; });
    var spots = [];
    while (spots.length < limit) {
      // префиксные суммы занятых клеток
      var P = [];
      for (y = 0; y <= H; y++) { P.push([]); for (x = 0; x <= W; x++) P[y].push(0); }
      for (y = 0; y < H; y++) for (x = 0; x < W; x++) P[y + 1][x + 1] = P[y][x + 1] + P[y + 1][x] - P[y][x] + (busy[y][x] ? 1 : 0);
      var best = null, bestScore = 0;
      for (var y0 = 0; y0 < H; y0++) for (var x0 = 0; x0 < W; x0++) {
        if (busy[y0][x0]) continue;
        for (var y1 = y0; y1 < H; y1++) {
          if (busy[y1][x0]) break;
          for (var x1 = x0; x1 < W; x1++) {
            if (P[y1 + 1][x1 + 1] - P[y0][x1 + 1] - P[y1 + 1][x0] + P[y0][x0] > 0) break;
            var rw = x1 - x0 + 1, rh = y1 - y0 + 1, side = Math.min(rw, rh);
            if (side < 2) continue;
            var score = side * 1000 + rw * rh;
            if (score > bestScore) { bestScore = score; best = { x: x0, y: y0, w: rw, h: rh }; }
          }
        }
      }
      if (!best) break;
      spots.push(best);
      for (y = best.y; y < best.y + best.h; y++) for (x = best.x; x < best.x + best.w; x++) busy[y][x] = true;
    }
    // Одна большая пустота (середина кольца) — делим на части, чтобы рисунков было несколько, а не один огромный.
    var split = true;
    while (split && spots.length < limit) {
      split = false;
      spots.sort(function (a, c) { return c.w * c.h - a.w * a.h; });
      for (var k = 0; k < spots.length; k++) {
        var sp = spots[k];
        if (Math.max(sp.w, sp.h) >= 6 && Math.min(sp.w, sp.h) >= 4) {
          var halves = sp.w >= sp.h
            ? [{ x: sp.x, y: sp.y, w: Math.floor(sp.w / 2), h: sp.h }, { x: sp.x + Math.floor(sp.w / 2), y: sp.y, w: sp.w - Math.floor(sp.w / 2), h: sp.h }]
            : [{ x: sp.x, y: sp.y, w: sp.w, h: Math.floor(sp.h / 2) }, { x: sp.x, y: sp.y + Math.floor(sp.h / 2), w: sp.w, h: sp.h - Math.floor(sp.h / 2) }];
          spots.splice(k, 1, halves[0], halves[1]);
          split = true;
          break;
        }
      }
    }
    return spots.slice(0, limit);
  }

  var artCache = {};
  function loadArt(url) {
    if (!artCache[url]) {
      artCache[url] = fetch(url, { credentials: 'same-origin' }).then(function (r) {
        if (!r.ok) throw new Error('art ' + r.status);
        return r.text();
      }).then(function (text) {
        var doc = new DOMParser().parseFromString(text, 'image/svg+xml');
        var root = doc.documentElement;
        if (!root || root.nodeName !== 'svg') throw new Error('art: not svg');
        // Чистим на всякий случай: без скриптов, внешних объектов и обработчиков событий.
        Array.prototype.slice.call(root.querySelectorAll('script, foreignObject')).forEach(function (n) { n.parentNode.removeChild(n); });
        Array.prototype.slice.call(root.querySelectorAll('*')).forEach(function (n) {
          Array.prototype.slice.call(n.attributes).forEach(function (a) { if (/^on/i.test(a.name)) n.removeAttribute(a.name); });
        });
        var bgNode = root.querySelector('rect');
        return {
          bg: bgNode ? bgNode.getAttribute('fill') : null,
          motifs: Array.prototype.filter.call(root.children, function (n) { return n.nodeName === 'g' && n.hasAttribute('transform'); })
        };
      });
    }
    return artCache[url];
  }

  Board.prototype.drawArt = function (board, list, url) {
    var self = this;
    var gArt = this.gArt;
    loadArt(url).then(function (art) {
      if (self.board !== board || !gArt.parentNode || !art.motifs.length) return;
      var spots = artSpots(list, self.b, art.motifs.length);
      // Сначала меряем рисунки, затем крупные рисунки — в крупные места.
      var probe = el('svg', { width: 0, height: 0, viewBox: '0 0 900 900', overflow: 'hidden' }, gArt);
      var items = art.motifs.map(function (m) {
        var wrap = el('g', null, probe);
        wrap.appendChild(document.importNode(m, true));
        var bb;
        try { bb = wrap.getBBox(); } catch (e) { bb = null; }
        return { node: wrap, bb: bb };
      }).filter(function (it) { return it.bb && it.bb.width > 0 && it.bb.height > 0; });
      items.sort(function (a, b) { return b.bb.width * b.bb.height - a.bb.width * a.bb.height; });
      var stepX = self.sx + GAP, step = S + GAP, pad = 10; // клетки бывают шире, чем выше
      spots.forEach(function (sp, i) {
        var it = items[i];
        if (!it) return;
        var x = sp.x * stepX + pad, y = sp.y * step + pad;
        var w = sp.w * stepX - GAP - 2 * pad, h = sp.h * step - GAP - 2 * pad;
        var g = el('g', { class: 'ms-board-spot' }, gArt);
        if (art.bg) el('rect', { class: 'ms-board-spot__bg', x: x, y: y, width: w, height: h, rx: 18, fill: art.bg }, g);
        var m = 14, bb = it.bb;
        var holder = el('svg', {
          class: 'ms-board-spot__art', x: x + m, y: y + m, width: w - 2 * m, height: h - 2 * m,
          viewBox: bb.x + ' ' + bb.y + ' ' + bb.width + ' ' + bb.height, preserveAspectRatio: 'xMidYMid meet', overflow: 'visible'
        }, g);
        holder.appendChild(it.node);
      });
      gArt.removeChild(probe);
    }).catch(function () { /* без иллюстрации поле работает как обычно */ });
  };

  Board.prototype.drawCell = function (pos, c) {
    var self = this;
    var SX = this.sx;
    var x = (c.x - this.b.minX) * (SX + GAP);
    var y = (c.y - this.b.minY) * (S + GAP);
    var g = el('g', { class: 'ms-cell ms-cell--' + c.type, transform: 'translate(' + x + ',' + y + ')', 'data-pos': pos }, this.gCells);
    el('rect', { class: 'ms-cell__bg', width: SX, height: S, rx: 8, fill: TYPE_FILL[c.type] || '#fff' }, g);
    var top = 8;
    if (c.type === 'property') {
      var col = GROUP_COLORS[(c.group || 0) % GROUP_COLORS.length];
      el('path', { d: 'M0,8 a8,8 0 0 1 8,-8 h' + (SX - 16) + ' a8,8 0 0 1 8,8 v12 h-' + SX + ' z', fill: col }, g);
      top = 20;
    } else {
      if (TYPE_ICON[c.type]) {
        var ig = el('g', { class: 'ms-cell__icon' }, g);
        el('use', { href: spriteUrl() + '#cell-' + c.type, x: SX / 2 - 11, y: 6, width: 22, height: 22, 'aria-hidden': 'true' }, ig);
      }
      top = 28;
    }
    // Крупный шрифт: 16 единиц на клетку в 100 — на ноутбуке это 10–11 px, на большом экране 13–14 px.
    var sub = '';
    if (c.price > 0) sub = money(c.price);
    else if (c.type === 'tax') sub = '−' + money(c.tax);
    // Широкая клетка — крупнее шрифт и больше букв в строке.
    var wide = SX >= 125;
    var per = Math.floor((wide ? 8.2 : 10) * SX / S);
    var lines = wrap(c.name || '', per);
    if (sub && lines.length > (top > 20 || wide ? 2 : 3)) lines = wrap(c.name || '', Math.floor(per * 1.3)); // не налезаем на цену
    var tight = lines.some(function (ln) { return ln.length > per; });
    var lh = tight ? 15 : (wide ? 19 : 17);
    var name = el('text', { class: 'ms-cell__name' + (tight ? ' ms-cell__name--tight' : (wide ? ' ms-cell__name--wide' : '')), x: SX / 2, y: top + 17, 'text-anchor': 'middle' }, g);
    lines.forEach(function (ln, i) {
      var ts = el('tspan', { x: SX / 2, dy: i === 0 ? 0 : lh }, name);
      ts.textContent = ln;
    });
    if (sub) {
      var pt = el('text', { class: 'ms-cell__price', x: SX / 2, y: S - 11, 'text-anchor': 'middle' }, g);
      pt.textContent = sub;
    }
    var owner = el('rect', { class: 'ms-cell__owner', x: 0, y: S - 6, width: SX, height: 6, rx: 3, fill: 'transparent' }, g);
    var mort = el('rect', { class: 'ms-cell__mort', width: SX, height: S, rx: 8, fill: 'url(#ms-hatch)', visibility: 'hidden' }, g);
    var houses = el('g', { class: 'ms-cell__houses' }, g);
    var hl = el('rect', { class: 'ms-cell__hl', x: -3, y: -3, width: SX + 6, height: S + 6, rx: 10 }, g);
    var badge = el('g', { class: 'ms-cell__badge', visibility: 'hidden' }, g);
    el('circle', { cx: 16, cy: S - 22, r: 13 }, badge);
    var bt = el('text', { x: 16, y: S - 17.5, 'text-anchor': 'middle' }, badge);
    g.addEventListener('click', function () {
      if (self.opts.onCellClick) self.opts.onCellClick(pos, c);
    });
    if (this.opts.onCellHover) {
      g.addEventListener('mouseenter', function (ev) { self.opts.onCellHover(pos, ev); });
      g.addEventListener('mouseleave', function () { self.opts.onCellHover(null); });
    }
    var title = el('title', null, g);
    title.textContent = c.name + (c.price ? ' — ' + money(c.price) : '');
    this.cellNodes[pos] = { g: g, owner: owner, mort: mort, houses: houses, hl: hl, badge: badge, badgeText: bt };
  };

  /** Ширина клетки под форму контейнера: перерисовывает поле, если ширина заметно изменилась. */
  Board.prototype.setCellWidth = function (sx) {
    sx = Math.max(S, Math.min(170, Math.round(sx)));
    if (!this.board || Math.abs(sx - this.sx) < 4) return false;
    this.sx = sx;
    this.setBoard(this.board);
    if (this.lastState) this.update(this.lastState);
    return true;
  };

  /** Обновляет владельцев, постройки и фишки. */
  Board.prototype.update = function (state) {
    var self = this;
    this.lastState = state;
    var props = state.props || {};
    Object.keys(this.cellNodes).forEach(function (pos) {
      var n = self.cellNodes[pos];
      var pr = props[pos];
      if (pr) {
        var color = TOKEN_COLORS[(state.players[pr.owner] || {}).color % 8] || '#5B6270';
        n.owner.setAttribute('fill', color);
        n.mort.setAttribute('visibility', pr.mortgaged ? 'visible' : 'hidden');
        n.g.classList.toggle('is-owned', true);
      } else {
        n.owner.setAttribute('fill', 'transparent');
        n.mort.setAttribute('visibility', 'hidden');
        n.g.classList.toggle('is-owned', false);
      }
      while (n.houses.firstChild) n.houses.removeChild(n.houses.firstChild);
      var h = pr ? pr.houses : 0;
      if (h === 5) {
        el('rect', { x: self.sx / 2 - 16, y: 4, width: 32, height: 14, rx: 3, fill: '#C23B3B', stroke: '#fff', 'stroke-width': 1.5 }, n.houses);
      } else {
        for (var i = 0; i < h; i++) {
          el('rect', { x: 10 + i * 21, y: 5, width: 16, height: 12, rx: 2, fill: '#2E8A52', stroke: '#fff', 'stroke-width': 1.5 }, n.houses);
        }
      }
    });
    this.updateTokens(state);
  };

  Board.prototype.slotOffset = function (k, n) {
    if (n <= 1) return { x: 0, y: 6 };
    var cols = n <= 4 ? 2 : 3;
    var col = k % cols;
    var row = Math.floor(k / cols);
    var rows = Math.ceil(n / cols);
    return { x: (col - (cols - 1) / 2) * 24, y: (row - (rows - 1) / 2) * 22 + 8 };
  };

  Board.prototype.placeTokens = function (state) {
    var self = this;
    var byCell = {};
    state.players.forEach(function (p, i) {
      if (p.out) return;
      var pos = self.shown[i];
      (byCell[pos] = byCell[pos] || []).push(i);
    });
    Object.keys(byCell).forEach(function (pos) {
      var list = byCell[pos];
      list.forEach(function (i, k) {
        var c = self.center(Number(pos));
        var o = self.slotOffset(k, list.length);
        var node = self.tokenNodes[i];
        // Фишки — в нижней половине клетки, чтобы не закрывать название.
        if (node && !self.hopping[i]) node.setAttribute('transform', 'translate(' + (c.x + o.x) + ',' + (c.y + o.y + TOKEN_DY) + ')');
      });
    });
  };

  /** Где сейчас нарисована фишка игрока i (центр кружка) — для анимаций событий. */
  Board.prototype.tokenXY = function (i) {
    var pos = this.shown[i];
    if (pos === undefined || !this.board || !this.board.cells[pos]) return null;
    var c = this.center(Number(pos));
    return { x: c.x, y: c.y + TOKEN_DY };
  };

  /** Фишка ещё идёт по клеткам. */
  Board.prototype.isMoving = function (i) { return !!this.anim[i]; };

  /** Кратчайший путь по связям (для анимации), не длиннее limit шагов. */
  Board.prototype.path = function (from, to, limit) {
    if (from === to) return [];
    var links = this.board.links;
    var prev = {};
    prev[from] = null;
    var queue = [[from, 0]];
    while (queue.length) {
      var cur = queue.shift();
      if (cur[1] >= limit) continue;
      var outs = links[cur[0]] || [];
      for (var i = 0; i < outs.length; i++) {
        var nx = outs[i];
        if (Object.prototype.hasOwnProperty.call(prev, nx)) continue;
        prev[nx] = cur[0];
        if (nx === to) {
          var path = [to];
          var p = cur[0];
          while (p !== from) { path.unshift(p); p = prev[p]; }
          return path;
        }
        queue.push([nx, cur[1] + 1]);
      }
    }
    return null;
  };

  Board.prototype.updateTokens = function (state) {
    var self = this;
    state.players.forEach(function (p, i) {
      var node = self.tokenNodes[i];
      if (p.out) {
        if (node) { node.remove(); delete self.tokenNodes[i]; }
        return;
      }
      if (!node) {
        node = el('g', { class: 'ms-token', 'data-player': i }, self.gTokens);
        el('circle', { r: 14, fill: TOKEN_COLORS[p.color % 8] }, node);
        var t = el('text', { 'text-anchor': 'middle', y: 5 }, node);
        t.textContent = p.skin && p.skin.glyph ? p.skin.glyph : (p.name || '?').trim().charAt(0).toUpperCase();
        self.tokenNodes[i] = node;
        self.shown[i] = p.pos;
      }
      node.classList.toggle('is-turn', state.turn === i && state.phase !== 'finished');
      if (self.shown[i] !== p.pos && !self.anim[i]) {
        var path = self.path(self.shown[i], p.pos, 14);
        if (!path || self.opts.noAnim) {
          self.shown[i] = p.pos;
        } else {
          self.animate(i, path, state);
          return;
        }
      }
    });
    this.placeTokens(state);
  };

  /** Шаг фишки по клетке (мс) и высота прыжка. Плавно, клетка за клеткой. */
  var HOP_MS = 300;
  var HOP_H = 18;
  var reduceMotion = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;

  Board.prototype.animate = function (i, path, state) {
    var self = this;
    self.anim[i] = true;
    var node = self.tokenNodes[i];
    var still = reduceMotion && reduceMotion.matches;
    if (node) node.classList.add('is-hop');
    self.hopping[i] = !still;
    var finish = function () {
      self.anim[i] = false;
      self.hopping[i] = false;
      if (node) node.classList.remove('is-hop');
      self.updateTokens(self.lastState || state);
    };
    var step = function () {
      if (!path.length || self.tokenNodes[i] !== node || !self.board.cells[self.shown[i]]) { finish(); return; }
      var fromPos = self.shown[i];
      var to = path.shift();
      if (still || !node || typeof requestAnimationFrame !== 'function') {
        self.shown[i] = to;
        self.placeTokens(self.lastState || state);
        setTimeout(step, 150);
        return;
      }
      var a = self.center(Number(fromPos));
      var b = self.center(Number(to));
      var t0 = null;
      var frame = function (now) {
        if (t0 === null) t0 = now;
        var k = Math.min(1, (now - t0) / HOP_MS);
        var e = k < 0.5 ? 2 * k * k : 1 - Math.pow(-2 * k + 2, 2) / 2; // плавный разгон и торможение
        var x = a.x + (b.x - a.x) * e;
        var y = a.y + (b.y - a.y) * e - Math.sin(Math.PI * k) * HOP_H + 6 + TOKEN_DY;
        node.setAttribute('transform', 'translate(' + x.toFixed(1) + ',' + y.toFixed(1) + ')');
        if (k < 1) { requestAnimationFrame(frame); return; }
        self.shown[i] = to;
        step();
      };
      requestAnimationFrame(frame);
    };
    step();
  };

  /** Подсветка клеток: [{pos, label, cls}] */
  Board.prototype.highlight = function (list) {
    var self = this;
    Object.keys(this.cellNodes).forEach(function (pos) {
      var n = self.cellNodes[pos];
      n.g.classList.remove('is-hl', 'is-hl-alt', 'is-target', 'is-selected');
      n.badge.setAttribute('visibility', 'hidden');
    });
    (list || []).forEach(function (h) {
      var n = self.cellNodes[h.pos];
      if (!n) return;
      n.g.classList.add(h.cls || 'is-hl');
      if (h.label !== undefined && h.label !== null) {
        n.badge.setAttribute('visibility', 'visible');
        n.badgeText.textContent = String(h.label);
      }
    });
  };

  /** Маленькое превью поля для лобби: cells = [[x,y,type,group], ...] */
  function mini(cells) {
    var svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('class', 'ms-mini');
    var b = { minX: Infinity, minY: Infinity, maxX: -Infinity, maxY: -Infinity };
    cells.forEach(function (c) {
      b.minX = Math.min(b.minX, c[0]); b.minY = Math.min(b.minY, c[1]);
      b.maxX = Math.max(b.maxX, c[0]); b.maxY = Math.max(b.maxY, c[1]);
    });
    if (!isFinite(b.minX)) b = { minX: 0, minY: 0, maxX: 10, maxY: 10 };
    svg.setAttribute('viewBox', '0 0 ' + (b.maxX - b.minX + 1) * 10 + ' ' + (b.maxY - b.minY + 1) * 10);
    cells.forEach(function (c) {
      var fill = c[2] === 'property' ? GROUP_COLORS[(c[3] || 0) % GROUP_COLORS.length] : (c[2] === 'go' ? '#F2A900' : '#C9CED6');
      el('rect', { x: (c[0] - b.minX) * 10 + 1, y: (c[1] - b.minY) * 10 + 1, width: 8, height: 8, rx: 1.5, fill: fill }, svg);
    });
    return svg;
  }

  window.MSBoard = {
    create: function (svg, opts) { return new Board(svg, opts); },
    mini: mini,
    entries: entries,
    money: money,
    GROUP_COLORS: GROUP_COLORS,
    TOKEN_COLORS: TOKEN_COLORS,
    CELL: S,
    GAP: GAP,
    TYPE_LABEL: {
      go: T('Старт'), property: T('Улица'), railroad: T('Вокзал'), utility: T('Компания'), chance: T('Сюрприз'), chest: T('Фонд'),
      tax: T('Налог'), jail: T('Тюрьма'), go_to_jail: T('В тюрьму'), free: T('Свободная клетка')
    }
  };
})();
