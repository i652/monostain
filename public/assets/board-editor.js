/* Моностейн: редактор поля-графа. Рисование пути по сетке, развилки, свойства клеток, живая проверка. */
(function () {
  'use strict';

  var root = document.getElementById('ms-editor-root');
  if (!root || !window.MSBoard) return;
  var B = window.MSBoard;
  var data = JSON.parse(document.getElementById('ed-data').textContent || '{}');

  var OWNABLE = ['property', 'railroad', 'utility'];
  var E = {
    id: data.id,
    name: data.name || '',
    published: !!data.published,
    base: data.base || '/panel/game-boards',
    cells: {},
    links: {},
    w: 11,
    h: 11,
    tool: 'path',
    pen: null,
    selected: null,
    linking: null,
    undo: [],
    heat: null,
    savedJson: ''
  };

  var $ = function (id) { return document.getElementById(id); };
  var svg = $('ed-svg');
  var board = null;

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // ------------------------------------------------------------------ модель

  function rentTable(price) {
    var b = Math.max(2, Math.round(price / 12));
    return [b, b * 5, b * 15, b * 40, b * 50, b * 60];
  }
  function houseCost(price) {
    return price <= 120 ? 50 : (price <= 200 ? 100 : (price <= 280 ? 150 : 200));
  }

  function normalize(c) {
    var type = B.TYPE_LABEL[c.type] ? c.type : 'free';
    var price = Math.max(0, parseInt(c.price, 10) || 0);
    if (OWNABLE.indexOf(type) >= 0 && price <= 0) price = type === 'property' ? 100 : (type === 'railroad' ? 200 : 150);
    var rent = [];
    if (type === 'property') rent = Array.isArray(c.rent) && c.rent.length === 6 ? c.rent.map(function (v) { return Math.max(0, parseInt(v, 10) || 0); }) : rentTable(price);
    else if (type === 'railroad') rent = [25, 50, 100, 200];
    else if (type === 'utility') rent = [4, 10];
    return {
      type: type,
      name: String(c.name || '').trim().slice(0, 60) || B.TYPE_LABEL[type],
      price: OWNABLE.indexOf(type) >= 0 ? price : 0,
      rent: rent,
      group: type === 'property' ? Math.max(0, parseInt(c.group, 10) || 0) : null,
      house: type === 'property' ? Math.max(10, parseInt(c.house, 10) || houseCost(price)) : 0,
      tax: type === 'tax' ? Math.max(1, parseInt(c.tax, 10) || 100) : 0,
      x: parseInt(c.x, 10) || 0,
      y: parseInt(c.y, 10) || 0
    };
  }

  function load(boardData) {
    E.cells = {};
    E.links = {};
    B.entries(boardData.cells).forEach(function (e) { E.cells[e[0]] = normalize(e[1]); });
    B.entries(boardData.links).forEach(function (e) {
      if (E.cells[e[0]]) E.links[e[0]] = (e[1] || []).map(Number).filter(function (to) { return E.cells[to] !== undefined; });
    });
    var maxX = 0;
    var maxY = 0;
    Object.keys(E.cells).forEach(function (p) { maxX = Math.max(maxX, E.cells[p].x); maxY = Math.max(maxY, E.cells[p].y); });
    E.w = Math.max(E.w, maxX + 1);
    E.h = Math.max(E.h, maxY + 1);
  }

  function boardJson() {
    return JSON.stringify({ cells: E.cells, links: E.links });
  }

  function snapshot() {
    E.undo.push(boardJson());
    if (E.undo.length > 60) E.undo.shift();
  }

  function undo() {
    var prev = E.undo.pop();
    if (!prev) return;
    load(JSON.parse(prev));
    if (E.selected !== null && !E.cells[E.selected]) E.selected = null;
    if (E.pen !== null && !E.cells[E.pen]) E.pen = null;
    changed();
  }

  function nextPos() {
    var max = -1;
    Object.keys(E.cells).forEach(function (p) { max = Math.max(max, Number(p)); });
    return max + 1;
  }

  function cellAt(x, y) {
    var found = null;
    Object.keys(E.cells).forEach(function (p) { if (E.cells[p].x === x && E.cells[p].y === y) found = Number(p); });
    return found;
  }

  function hasType(type) {
    return Object.keys(E.cells).some(function (p) { return E.cells[p].type === type; });
  }

  function addLink(from, to) {
    if (from === to || !E.cells[from] || !E.cells[to]) return false;
    var outs = E.links[from] || (E.links[from] = []);
    if (outs.indexOf(to) >= 0) return false;
    // Обратная связь на соседнюю клетку почти всегда случайна при рисовании — заменяем направление.
    var back = E.links[to] || [];
    if (back.indexOf(from) >= 0 && back.length === 1 && outs.length === 0 && isAdjacent(from, to)) {
      return false;
    }
    outs.push(to);
    return true;
  }

  function isAdjacent(a, b) {
    var ca = E.cells[a];
    var cb = E.cells[b];
    return Math.abs(ca.x - cb.x) + Math.abs(ca.y - cb.y) === 1;
  }

  function createCell(x, y) {
    var type = $('ed-newtype').value;
    if (type === 'go' && hasType('go')) type = 'property';
    var pos = nextPos();
    var groupGuess = 0;
    if (type === 'property' && E.pen !== null && E.cells[E.pen] && E.cells[E.pen].type === 'property') groupGuess = E.cells[E.pen].group;
    E.cells[pos] = normalize({ type: type, x: x, y: y, group: groupGuess, price: E.pen !== null && E.cells[E.pen] ? E.cells[E.pen].price || 100 : 100 });
    if (type === 'property') E.cells[pos].name = 'Улица ' + pos;
    return pos;
  }

  function removeCell(pos) {
    delete E.cells[pos];
    delete E.links[pos];
    Object.keys(E.links).forEach(function (from) {
      E.links[from] = E.links[from].filter(function (to) { return to !== pos; });
    });
    if (E.selected === pos) E.selected = null;
    if (E.pen === pos) E.pen = null;
    if (E.linking === pos) E.linking = null;
  }

  // ------------------------------------------------------------------ проверка (повторяет Board::validate)

  function validate() {
    var errors = [];
    var warnings = [];
    var cells = E.cells;
    var links = E.links;
    var keys = Object.keys(cells).map(Number);
    if (keys.length < 8) errors.push('На поле должно быть не меньше 8 клеток (сейчас ' + keys.length + ')');
    var gos = keys.filter(function (p) { return cells[p].type === 'go'; });
    if (gos.length !== 1) errors.push('Нужна ровно одна клетка «Старт» (сейчас ' + gos.length + ')');
    if (hasType('go_to_jail') && !hasType('jail')) errors.push('Есть «В тюрьму», но нет «Тюрьмы»');
    var seen = {};
    keys.forEach(function (p) {
      var k = cells[p].x + ':' + cells[p].y;
      if (seen[k]) errors.push('Две клетки в одной точке (' + k + ')');
      seen[k] = true;
      if (!(links[p] || []).length) errors.push('Тупик: из «' + cells[p].name + '» нет выхода');
    });
    if (!errors.length && gos.length === 1) {
      var start = gos[0];
      var reach = walk(links, start);
      var rev = {};
      Object.keys(links).forEach(function (f) { links[f].forEach(function (t) { (rev[t] = rev[t] || []).push(Number(f)); }); });
      var back = walk(rev, start);
      keys.forEach(function (p) {
        if (!reach[p]) errors.push('«' + cells[p].name + '» недостижима от старта');
        else if (!back[p]) errors.push('С «' + cells[p].name + '» нельзя вернуться к старту');
      });
      if (!errors.length) routeErrors(cells, links, start, keys).forEach(function (e) { errors.push(e); });
    }
    // Подсказки по балансу (не мешают публикации).
    var groups = {};
    keys.forEach(function (p) { if (cells[p].type === 'property') groups[cells[p].group] = (groups[cells[p].group] || 0) + 1; });
    Object.keys(groups).forEach(function (g) { if (groups[g] === 1) warnings.push('В группе ' + (Number(g) + 1) + ' одна улица — её сразу «соберут»'); });
    if (!hasType('chance') && !hasType('chest')) warnings.push('Нет клеток «Сюрприз» или «Фонд» — меньше неожиданностей');
    var forks = keys.filter(function (p) { return (links[p] || []).length > 1; }).length;
    return { errors: errors.slice(0, 12), warnings: warnings, forks: forks, count: keys.length };
  }

  // Правила маршрута (повторяют Board::routeErrors): по часовой, без петель в обход старта, без слишком короткого круга.
  function routeErrors(cells, links, start, keys) {
    var state = {}, loop = null;
    function dfs(v) {
      state[v] = 1;
      (links[v] || []).forEach(function (to) {
        to = Number(to);
        if (loop !== null || to === start) return;
        if (state[to] === 1) { loop = to; return; }
        if (!state[to]) dfs(to);
      });
      if (loop === null) state[v] = 2;
    }
    keys.forEach(function (p) { if (p !== start && !state[p] && loop === null) dfs(p); });
    if (loop !== null) return ['Петля в обход «Старта» через «' + cells[loop].name + '»: по ней можно ходить кругами. Каждый круг должен проходить через «Старт»'];
    var errors = [], path = [], p = start;
    do { path.push(p); p = Number(links[p][0]); } while (p !== start && path.length <= keys.length);
    var area = 0, n = path.length;
    for (var i = 0; i < n; i++) {
      var a = cells[path[i]], b = cells[path[(i + 1) % n]];
      area += a.x * b.y - b.x * a.y;
    }
    if (area < 0) errors.push('Основной путь идёт против часовой стрелки — разверните связи, ход только по часовой');
    var dist = {}, queue = [start], lap = Infinity;
    dist[start] = 0;
    while (queue.length && lap === Infinity) {
      var v = queue.shift();
      (links[v] || []).forEach(function (to) {
        to = Number(to);
        if (to === start) { lap = Math.min(lap, dist[v] + 1); return; }
        if (dist[to] === undefined) { dist[to] = dist[v] + 1; queue.push(to); }
      });
    }
    if (lap * 2 < n) errors.push('Самый короткий круг через «Старт» — ' + lap + ' клеток, а основной — ' + n + ': короткий путь должен быть не меньше половины основного');
    return errors;
  }

  function walk(links, from) {
    var seen = {};
    seen[from] = true;
    var stack = [from];
    while (stack.length) {
      var p = stack.pop();
      (links[p] || []).forEach(function (n) { if (!seen[n]) { seen[n] = true; stack.push(n); } });
    }
    return seen;
  }

  // ------------------------------------------------------------------ отрисовка

  function render() {
    board = B.create(svg, { grid: { w: E.w, h: E.h }, allLinks: true });
    board.setBoard({ cells: E.cells, links: E.links });
    svg.style.width = (E.w * 74) + 'px';
    var hl = [];
    Object.keys(E.cells).forEach(function (p) {
      if (E.cells[p].type === 'go') hl.push({ pos: Number(p), cls: 'is-hl-alt', label: 'S' });
    });
    if (E.pen !== null && E.pen !== E.selected) hl.push({ pos: E.pen, cls: 'is-hl' });
    if (E.selected !== null) hl.push({ pos: E.selected, cls: 'is-selected' });
    if (E.linking !== null) hl.push({ pos: E.linking, cls: 'is-target' });
    board.highlight(hl);
    if (E.heat) drawHeat();
  }

  function drawHeat() {
    var max = 0;
    Object.keys(E.heat).forEach(function (p) { max = Math.max(max, E.heat[p]); });
    if (!max) return;
    var NS = 'http://www.w3.org/2000/svg';
    Object.keys(E.heat).forEach(function (p) {
      if (!E.cells[p]) return;
      var c = board.center(Number(p));
      var r = document.createElementNS(NS, 'rect');
      r.setAttribute('x', c.x - 50); r.setAttribute('y', c.y - 50);
      r.setAttribute('width', 100); r.setAttribute('height', 100); r.setAttribute('rx', 8);
      r.setAttribute('fill', '#F2A900');
      r.setAttribute('opacity', (0.08 + 0.55 * E.heat[p] / max).toFixed(2));
      r.setAttribute('pointer-events', 'none');
      board.gMarks.appendChild(r);
    });
  }

  function renderChecks() {
    var v = validate();
    var html = '';
    if (!v.errors.length) {
      html += '<div class="ms-ok">✓ Поле готово к игре: ' + v.count + ' клеток, развилок: ' + v.forks + '</div>';
    } else {
      html += '<ul>' + v.errors.map(function (e) { return '<li class="ms-error">✕ ' + esc(e) + '</li>'; }).join('') + '</ul>';
    }
    if (v.warnings.length) html += '<ul>' + v.warnings.map(function (w) { return '<li class="muted">• ' + esc(w) + '</li>'; }).join('') + '</ul>';
    $('ed-checks').innerHTML = html;
    return v;
  }

  function groupOptions(cur) {
    var out = '';
    for (var i = 0; i < B.GROUP_COLORS.length; i++) {
      out += '<option value="' + i + '"' + (i === cur ? ' selected' : '') + ' style="background:' + B.GROUP_COLORS[i] + ';color:#fff">Группа ' + (i + 1) + '</option>';
    }
    return out;
  }

  function renderProps() {
    var box = $('ed-props');
    var pos = E.selected;
    if (pos === null || !E.cells[pos]) {
      box.innerHTML = '<h3>Клетка</h3><p class="muted small">Выберите клетку на поле, чтобы изменить название, цену, ренту и выходы.</p>' +
        (E.linking !== null ? '<p class="small">Режим связи: щёлкните клетку, куда должна вести стрелка из «' + esc(E.cells[E.linking].name) + '». Esc — отмена.</p>' : '');
      return;
    }
    var c = E.cells[pos];
    var types = Object.keys(B.TYPE_LABEL).map(function (t) {
      return '<option value="' + t + '"' + (t === c.type ? ' selected' : '') + '>' + B.TYPE_LABEL[t] + '</option>';
    }).join('');
    var outs = E.links[pos] || [];
    var ins = Object.keys(E.links).filter(function (f) { return E.links[f].indexOf(pos) >= 0; }).length;
    var html = '<h3>Клетка №' + pos + ' · (' + c.x + ', ' + c.y + ')</h3><div class="ms-form" style="margin-top:8px">' +
      '<label class="ms-field">Тип<select data-f="type">' + types + '</select></label>' +
      '<label class="ms-field">Название<input type="text" data-f="name" maxlength="60" value="' + esc(c.name) + '"></label>';
    if (OWNABLE.indexOf(c.type) >= 0) {
      html += '<div class="ms-form__row"><label class="ms-field">Цена<input type="number" min="10" step="10" data-f="price" value="' + c.price + '"></label>';
      if (c.type === 'property') {
        html += '<label class="ms-field">Группа<select data-f="group">' + groupOptions(c.group) + '</select></label></div>' +
          '<label class="ms-field">Дом / отель стоит<input type="number" min="10" step="10" data-f="house" value="' + c.house + '"></label>' +
          '<div class="ms-field">Рента: без домов, 1–4 дома, отель<div class="ms-rent">' +
          c.rent.map(function (r, i) { return '<input type="number" min="0" data-rent="' + i + '" value="' + r + '">'; }).join('') + '</div>' +
          '<button type="button" class="ms-btn ms-btn--sm" data-act="rent-auto" style="margin-top:4px">Рассчитать по цене</button></div>';
      } else {
        html += '<div></div></div>';
      }
    }
    if (c.type === 'tax') {
      html += '<label class="ms-field">Сумма налога<input type="number" min="1" data-f="tax" value="' + c.tax + '"></label>';
    }
    html += '<div class="ms-field">Выходы' + (outs.length > 1 ? ' — <span class="ms-pill ms-pill--indigo">развилка</span>' : '') +
      '<div class="ms-outs">' + (outs.length ? outs.map(function (to, i) {
        return '<div class="ms-out"><span>' + (i === 0 ? '★' : '·') + ' → ' + esc(E.cells[to].name) + ' <span class="muted">№' + to + '</span></span>' +
          '<span style="margin-left:auto"></span>' +
          (i > 0 ? '<button type="button" class="ms-btn ms-btn--sm" data-act="out-main" data-to="' + to + '" title="Сделать путём по умолчанию">★</button>' : '') +
          '<button type="button" class="ms-btn ms-btn--sm ms-btn--danger" data-act="out-del" data-to="' + to + '" title="Убрать связь">✕</button></div>';
      }).join('') : '<span class="ms-error small">Нет выхода — тупик</span>') + '</div>' +
      (outs.length > 1 ? '<span class="muted small">★ — путь по умолчанию, если игрок не успел выбрать.</span>' : '') +
      '<button type="button" class="ms-btn ms-btn--sm" data-act="link" style="margin-top:4px">＋ Связь с любой клеткой</button></div>' +
      '<div class="muted small">Входов: ' + ins + '</div>' +
      '<button type="button" class="ms-btn ms-btn--sm ms-btn--danger" data-act="del">Удалить клетку</button></div>';
    box.innerHTML = html;
  }

  var draftTimer = null;
  function changed(skipProps) {
    render();
    renderChecks();
    if (!skipProps) renderProps();
    var dirty = boardJson() !== E.savedJson || $('ed-name').value !== E.name || $('ed-published').checked !== E.published;
    setStatus(dirty ? 'Есть несохранённые изменения' : 'Всё сохранено');
    clearTimeout(draftTimer);
    draftTimer = setTimeout(saveDraft, 600);
  }

  function setStatus(t) { $('ed-status').textContent = t; }

  // ------------------------------------------------------------------ черновик в браузере

  var draftKey = 'ms-board-draft-' + (E.id || 'new');
  function saveDraft() {
    try {
      if (boardJson() === E.savedJson && $('ed-name').value === E.name) {
        localStorage.removeItem(draftKey);
        return;
      }
      localStorage.setItem(draftKey, JSON.stringify({ name: $('ed-name').value, cells: E.cells, links: E.links, w: E.w, h: E.h, at: Date.now() }));
    } catch (e) { /* хранилище недоступно — не страшно */ }
  }

  function checkDraft() {
    var raw = null;
    try { raw = localStorage.getItem(draftKey); } catch (e) { return; }
    if (!raw) return;
    var d;
    try { d = JSON.parse(raw); } catch (e) { return; }
    if (JSON.stringify({ cells: d.cells, links: d.links }) === E.savedJson) return;
    $('ed-restore').classList.remove('hidden');
    $('ed-restore-yes').onclick = function () {
      snapshot();
      E.w = d.w || E.w; E.h = d.h || E.h;
      load({ cells: d.cells, links: d.links });
      if (d.name) $('ed-name').value = d.name;
      $('ed-restore').classList.add('hidden');
      syncGridInputs();
      changed();
    };
    $('ed-restore-no').onclick = function () {
      try { localStorage.removeItem(draftKey); } catch (e) { /* ignore */ }
      $('ed-restore').classList.add('hidden');
    };
  }

  // ------------------------------------------------------------------ ввод на сетке

  function targetAt(node) {
    if (!node || !node.closest) return null;
    var cell = node.closest('.ms-cell');
    if (cell && svg.contains(cell)) return { pos: Number(cell.getAttribute('data-pos')) };
    var empty = node.closest('.g-empty');
    if (empty) return { x: Number(empty.getAttribute('data-x')), y: Number(empty.getAttribute('data-y')) };
    return null;
  }

  function keyOf(t) { return t ? (t.pos !== undefined ? 'c' + t.pos : 'e' + t.x + ':' + t.y) : ''; }

  function act(t, dragging) {
    if (!t) return;
    if (E.linking !== null && t.pos !== undefined) {
      addLink(E.linking, t.pos);
      E.selected = E.linking;
      E.linking = null;
      return;
    }
    if (E.tool === 'erase') {
      if (t.pos !== undefined) removeCell(t.pos);
      return;
    }
    if (E.tool === 'select') {
      E.selected = t.pos !== undefined ? t.pos : null;
      E.pen = E.selected;
      return;
    }
    // Путь
    if (t.pos === undefined) {
      var pos = createCell(t.x, t.y);
      if (E.pen !== null && E.cells[E.pen] && (dragging || isAdjacent(E.pen, pos))) addLink(E.pen, pos);
      E.pen = pos;
      E.selected = pos;
    } else {
      if (E.pen !== null && E.pen !== t.pos && E.cells[E.pen] && dragging) {
        addLink(E.pen, t.pos);
      } else if (E.pen !== null && E.pen !== t.pos && E.cells[E.pen] && isAdjacent(E.pen, t.pos) && (E.links[E.pen] || []).length === 0) {
        // Клик по соседней клетке из «тупика» — продолжаем путь (так замыкается круг).
        addLink(E.pen, t.pos);
      }
      E.pen = t.pos;
      E.selected = t.pos;
    }
  }

  var down = false;
  var lastKey = '';
  svg.addEventListener('pointerdown', function (ev) {
    if (ev.button !== 0) return;
    var t = targetAt(ev.target);
    if (!t) return;
    ev.preventDefault();
    snapshot();
    down = true;
    lastKey = keyOf(t);
    act(t, false);
    changed();
  });
  svg.addEventListener('pointermove', function (ev) {
    if (!down || E.tool === 'select') return;
    var t = targetAt(document.elementFromPoint(ev.clientX, ev.clientY));
    var k = keyOf(t);
    if (!t || k === lastKey) return;
    lastKey = k;
    act(t, true);
    changed();
  });
  window.addEventListener('pointerup', function () { down = false; });

  // ------------------------------------------------------------------ панель свойств

  var props = $('ed-props');
  props.addEventListener('input', function (ev) {
    var t = ev.target;
    var c = E.cells[E.selected];
    if (!c) return;
    if (t.hasAttribute('data-rent')) {
      c.rent[Number(t.getAttribute('data-rent'))] = Math.max(0, parseInt(t.value, 10) || 0);
    } else if (t.getAttribute('data-f') === 'name') {
      c.name = t.value.slice(0, 60);
    } else {
      return;
    }
    changed(true);
  });
  props.addEventListener('change', function (ev) {
    var t = ev.target;
    var c = E.cells[E.selected];
    if (!c) return;
    var f = t.getAttribute('data-f');
    if (!f) return;
    snapshot();
    if (f === 'type') {
      var wasDefault = c.name === B.TYPE_LABEL[c.type] || /^Улица \d+$/.test(c.name);
      c.type = t.value;
      if (wasDefault) c.name = '';
      E.cells[E.selected] = normalize(c);
    } else if (f === 'price') {
      c.price = Math.max(10, parseInt(t.value, 10) || 10);
      if (c.type === 'property') { c.rent = rentTable(c.price); c.house = houseCost(c.price); }
    } else if (f === 'group' || f === 'house' || f === 'tax') {
      c[f] = parseInt(t.value, 10) || 0;
      E.cells[E.selected] = normalize(c);
    } else if (f === 'name') {
      E.cells[E.selected] = normalize(c);
    }
    changed();
  });
  props.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-act]');
    if (!b) return;
    var pos = E.selected;
    var a = b.getAttribute('data-act');
    var to = Number(b.getAttribute('data-to'));
    if (a === 'link') {
      E.linking = pos;
      E.selected = null;
      setStatus('Щёлкните клетку, куда ведёт новая стрелка');
      render();
      renderProps();
      return;
    }
    snapshot();
    if (a === 'out-del') E.links[pos] = E.links[pos].filter(function (x) { return x !== to; });
    if (a === 'out-main') E.links[pos] = [to].concat(E.links[pos].filter(function (x) { return x !== to; }));
    if (a === 'rent-auto') E.cells[pos].rent = rentTable(E.cells[pos].price);
    if (a === 'del') removeCell(pos);
    changed();
  });

  // ------------------------------------------------------------------ инструменты и сетка

  function setTool(tool) {
    E.tool = tool;
    root.querySelectorAll('[data-tool]').forEach(function (b) { b.classList.toggle('is-active', b.getAttribute('data-tool') === tool); });
  }
  root.querySelectorAll('[data-tool]').forEach(function (b) {
    b.addEventListener('click', function () { setTool(b.getAttribute('data-tool')); });
  });

  function syncGridInputs() { $('ed-w').value = E.w; $('ed-h').value = E.h; }
  function resizeGrid() {
    var w = Math.max(5, Math.min(31, parseInt($('ed-w').value, 10) || 11));
    var h = Math.max(5, Math.min(31, parseInt($('ed-h').value, 10) || 11));
    var outside = Object.keys(E.cells).filter(function (p) { return E.cells[p].x >= w || E.cells[p].y >= h; });
    if (outside.length && !window.confirm('Клетки за пределами новой сетки (' + outside.length + ') будут удалены. Продолжить?')) {
      syncGridInputs();
      return;
    }
    snapshot();
    outside.forEach(function (p) { removeCell(Number(p)); });
    E.w = w; E.h = h;
    syncGridInputs();
    changed();
  }
  $('ed-w').addEventListener('change', resizeGrid);
  $('ed-h').addEventListener('change', resizeGrid);

  $('ed-undo').addEventListener('click', undo);
  $('ed-clear').addEventListener('click', function () {
    if (!window.confirm('Удалить все клетки?')) return;
    snapshot();
    E.cells = {}; E.links = {}; E.pen = null; E.selected = null;
    changed();
  });

  /** Заготовка: кольцо по краю сетки (по часовой стрелке от правого нижнего угла влево, как в классике). */
  $('ed-ring').addEventListener('click', function () {
    if (Object.keys(E.cells).length && !window.confirm('Заменить текущее поле кольцом по краю?')) return;
    snapshot();
    var w = E.w;
    var h = E.h;
    var coords = [];
    var x;
    var y;
    for (x = w - 1; x >= 0; x--) coords.push([x, h - 1]);
    for (y = h - 2; y >= 0; y--) coords.push([0, y]);
    for (x = 1; x < w; x++) coords.push([x, 0]);
    for (y = 1; y < h - 1; y++) coords.push([w - 1, y]);
    var corners = {};
    corners[(w - 1) + ':' + (h - 1)] = 'go';
    corners['0:' + (h - 1)] = 'jail';
    corners['0:0'] = 'free';
    corners[(w - 1) + ':0'] = 'go_to_jail';
    E.cells = {};
    E.links = {};
    // Сначала типы клеток по сторонам, затем улицы каждой стороны делим на группы по 2–3.
    var side = -1;
    var idx = 0;
    var plan = [];
    coords.forEach(function (xy, i) {
      var key = xy[0] + ':' + xy[1];
      var c;
      if (corners[key]) {
        side++;
        idx = 0;
        c = { type: corners[key] };
      } else {
        var len = side % 2 === 0 ? w - 2 : h - 2;
        var mid = Math.floor(len / 2);
        if (idx === mid) c = { type: 'railroad', name: 'Вокзал ' + (side + 1) };
        else if (idx === 1 && len >= 5) c = { type: side % 2 === 0 ? 'chest' : 'chance' };
        else if (side === 0 && idx === len - 2 && len >= 7) c = { type: 'tax', tax: 200, name: 'Подоходный налог' };
        else if (side === 2 && idx === mid + 2 && len >= 7) c = { type: 'utility', name: 'Электростанция' };
        else c = { type: 'property', side: side, name: 'Улица ' + (i + 1) };
        idx++;
      }
      c.x = xy[0];
      c.y = xy[1];
      plan.push(c);
    });
    var group = 0;
    for (var sd = 0; sd < 4; sd++) {
      var list = plan.filter(function (c) { return c.type === 'property' && c.side === sd; });
      var n = list.length;
      var sizes = [];
      while (n > 0) {
        var take = n === 4 ? 2 : Math.min(3, n);
        sizes.push(take);
        n -= take;
      }
      var k = 0;
      sizes.forEach(function (size, gi) {
        for (var j = 0; j < size; j++) {
          list[k].group = group % B.GROUP_COLORS.length;
          list[k].price = 60 + group * 40 + (j === size - 1 ? 20 : 0);
          k++;
        }
        if (size === 1 && gi > 0) list[k - 1].group = (group - 1) % B.GROUP_COLORS.length;
        else group++;
      });
    }
    plan.forEach(function (c, i) {
      delete c.side;
      E.cells[i] = normalize(c);
      E.links[i] = [(i + 1) % plan.length];
    });
    E.pen = null;
    E.selected = null;
    E.heat = null;
    changed();
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.target.closest('input,textarea,select')) return;
    if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'z') { ev.preventDefault(); undo(); return; }
    var k = ev.key.toLowerCase();
    if (k === 'p' || k === 'з') setTool('path');
    else if (k === 'v' || k === 'м') setTool('select');
    else if (k === 'e' || k === 'у') setTool('erase');
    else if (ev.key === 'Escape') { E.pen = null; E.linking = null; render(); renderProps(); }
    else if ((ev.key === 'Delete' || ev.key === 'Backspace') && E.selected !== null) { snapshot(); removeCell(E.selected); changed(); }
  });

  // ------------------------------------------------------------------ сохранение и тест-прогон

  function api(url, body) {
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok) throw new Error(d.error || ('Ошибка ' + r.status));
        return d;
      });
    });
  }

  $('ed-name').addEventListener('input', function () { changed(true); });
  $('ed-published').addEventListener('change', function () { changed(true); });

  $('ed-save').addEventListener('click', function () {
    var name = $('ed-name').value.trim();
    if (!name) { setStatus('Укажите название поля'); $('ed-name').focus(); return; }
    var published = $('ed-published').checked;
    var v = validate();
    if (published && v.errors.length) {
      setStatus('Сначала исправьте ошибки проверки');
      return;
    }
    var btn = $('ed-save');
    btn.disabled = true;
    api('/api/v1/boards' + (E.id ? '/' + E.id : ''), { name: name, is_published: published, board: { cells: E.cells, links: E.links } })
      .then(function (r) {
        var oldKey = draftKey;
        E.id = r.id;
        E.name = name;
        E.published = published;
        E.savedJson = boardJson();
        draftKey = 'ms-board-draft-' + E.id;
        try { localStorage.removeItem(oldKey); localStorage.removeItem(draftKey); } catch (e) { /* ignore */ }
        if (location.pathname.indexOf('/new') >= 0) history.replaceState(null, '', E.base + '/' + E.id + '/edit');
        var t = new Date();
        setStatus('Сохранено в ' + t.toTimeString().slice(0, 5) + (r.errors && r.errors.length ? ' (черновик: есть ошибки проверки)' : '') +
          (r.review_status === 'pending' ? ' · отправлено на проверку' : (r.review_status === 'none' ? ' · черновик, в лобби видно только вам' : '')));
      })
      .catch(function (e) { setStatus(e.message); })
      .then(function () { btn.disabled = false; });
  });

  $('ed-sim').addEventListener('click', function () {
    var btn = $('ed-sim');
    var box = $('ed-simres');
    btn.disabled = true;
    box.classList.remove('hidden');
    box.innerHTML = '<p class="muted small">Боты играют три партии…</p>';
    api('/api/v1/boards/simulate', { board: { cells: E.cells, links: E.links }, games: 3, players: 4 })
      .then(function (r) {
        if (r.errors && r.errors.length) {
          box.innerHTML = '<h3>Тест-прогон</h3><p class="ms-error small">Поле не готово: ' + esc(r.errors[0]) + '</p>';
          return;
        }
        E.heat = r.landings || {};
        render();
        var top = Object.keys(E.heat).sort(function (a, b) { return E.heat[b] - E.heat[a]; }).slice(0, 5);
        var total = Object.keys(E.heat).reduce(function (s, p) { return s + E.heat[p]; }, 0) || 1;
        box.innerHTML = '<h3>Тест-прогон: 4 бота</h3><ul class="small" style="padding-left:16px">' + r.games.map(function (g, i) {
          return '<li>Партия ' + (i + 1) + ': ' + (g.finished ? 'победил ' + esc(g.winner) + ' за ' + g.rounds + ' раундов' : 'не закончилась за ' + g.rounds + ' раундов') + '</li>';
        }).join('') + '</ul><div class="small"><b>Чаще всего останавливаются:</b><br>' + top.map(function (p) {
          return E.cells[p] ? esc(E.cells[p].name) + ' — ' + Math.round(E.heat[p] * 100 / total) + '%' : '';
        }).join('<br>') + '</div><p class="muted small">Тёплый цвет на поле — посещаемость клеток.</p>' +
          '<button type="button" class="ms-btn ms-btn--sm" id="ed-heat-off">Скрыть карту посещений</button>';
        $('ed-heat-off').onclick = function () { E.heat = null; render(); };
      })
      .catch(function (e) { box.innerHTML = '<p class="ms-error small">' + esc(e.message) + '</p>'; })
      .then(function () { btn.disabled = false; });
  });

  // ------------------------------------------------------------------ старт

  load(data.board || { cells: {}, links: {} });
  E.savedJson = boardJson();
  $('ed-name').value = E.name;
  $('ed-published').checked = E.published;
  syncGridInputs();
  render();
  renderChecks();
  renderProps();
  setStatus(E.id ? 'Всё сохранено' : 'Новое поле');
  checkDraft();
})();
