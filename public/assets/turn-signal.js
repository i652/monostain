/* Моностейн: сигналы хода — звук, мигающая вкладка, вибрация; настройки в localStorage. */
(function () {
  'use strict';

  var KEY = 'ms_signal';
  var DEFAULTS = { sound: true, volume: 0.6, title: true, vibrate: true };
  var ctx = null;
  var blinkTimer = null;
  var baseTitle = document.title;

  function settings() {
    try {
      var s = JSON.parse(localStorage.getItem(KEY) || '{}');
      return Object.assign({}, DEFAULTS, s);
    } catch (e) {
      return Object.assign({}, DEFAULTS);
    }
  }

  function save(patch) {
    var s = Object.assign(settings(), patch);
    try { localStorage.setItem(KEY, JSON.stringify(s)); } catch (e) { /* приватный режим */ }
    return s;
  }

  // Браузер разрешает звук только после жеста пользователя: «будим» AudioContext на первом касании.
  function audio() {
    if (!ctx) {
      var AC = window.AudioContext || window.webkitAudioContext;
      if (!AC) return null;
      ctx = new AC();
    }
    if (ctx.state === 'suspended') ctx.resume();
    return ctx;
  }
  ['pointerdown', 'keydown'].forEach(function (t) {
    document.addEventListener(t, function unlock() {
      audio();
      document.removeEventListener(t, unlock, true);
    }, true);
  });

  // Короткие тоны без файлов: «ваш ход» — две ноты вверх, сделка — одна, приглашение — три.
  var TUNES = { turn: [660, 880], trade: [740], invite: [587, 740, 880], start: [523, 659, 784] };

  function play(kind, volume) {
    var a = audio();
    if (!a || a.state !== 'running') return;
    var notes = TUNES[kind] || TUNES.turn;
    var t = a.currentTime + 0.02;
    notes.forEach(function (f) {
      var o = a.createOscillator();
      var g = a.createGain();
      o.type = 'sine';
      o.frequency.value = f;
      g.gain.setValueAtTime(0.0001, t);
      g.gain.exponentialRampToValueAtTime(Math.max(0.0002, 0.35 * volume), t + 0.02);
      g.gain.exponentialRampToValueAtTime(0.0001, t + 0.22);
      o.connect(g);
      g.connect(a.destination);
      o.start(t);
      o.stop(t + 0.25);
      t += 0.16;
    });
  }

  // Мигаем, подменяя заголовок через раз; исходный берём заново перед каждой подменой —
  // страница (комната партии) может сама менять заголовок.
  var blinkOn = false;
  function stopBlink() {
    if (!blinkTimer) return;
    clearInterval(blinkTimer);
    blinkTimer = null;
    if (blinkOn) document.title = baseTitle;
    blinkOn = false;
  }

  function blink(text) {
    stopBlink();
    blinkTimer = setInterval(function () {
      if (!blinkOn) {
        baseTitle = document.title;
        document.title = '● ' + text;
      } else {
        document.title = baseTitle;
      }
      blinkOn = !blinkOn;
    }, 900);
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) stopBlink(); });
  window.addEventListener('focus', stopBlink);

  var TEXT = { turn: T('Ваш ход!'), trade: T('Предложение сделки'), invite: T('Вас зовут за стол'), start: T('Партия началась') };

  /** kind: turn | trade | invite | start */
  function notify(kind) {
    var s = settings();
    if (s.sound && s.volume > 0) play(kind, s.volume);
    if (s.title && (document.hidden || !document.hasFocus())) blink(TEXT[kind] || TEXT.turn);
    if (s.vibrate && document.hidden === false && navigator.vibrate && kind !== 'trade') {
      try { navigator.vibrate([120, 60, 120]); } catch (e) { /* не поддерживается */ }
    }
  }

  /** Блок настроек: чекбоксы и громкость; кнопка «Проверить». */
  function mountSettings(el) {
    if (!el) return;
    var s = settings();
    el.innerHTML =
      '<label class="ms-check"><input type="checkbox" data-k="sound"' + (s.sound ? ' checked' : '') + (T('> Звук, когда мой ход') + '</label>') +
      ('<label class="ms-field ms-signal__vol">' + T('Громкость <input type="range" min="0" max="1" step="0.1" data-k="volume" value="')) + s.volume + '"></label>' +
      '<label class="ms-check"><input type="checkbox" data-k="title"' + (s.title ? ' checked' : '') + (T('> Мигать вкладкой, если она в фоне') + '</label>') +
      '<label class="ms-check"><input type="checkbox" data-k="vibrate"' + (s.vibrate ? ' checked' : '') + (T('> Вибрация на телефоне') + '</label>') +
      ('<button type="button" class="ms-btn ms-btn--sm" data-test>' + T('Проверить звук') + '</button>');
    el.addEventListener('change', function (ev) {
      var k = ev.target.getAttribute('data-k');
      if (!k) return;
      var patch = {};
      patch[k] = ev.target.type === 'checkbox' ? ev.target.checked : parseFloat(ev.target.value);
      save(patch);
    });
    el.addEventListener('click', function (ev) {
      if (!ev.target.closest('[data-test]')) return;
      var st = settings();
      play('turn', st.volume || 0.6);
    });
  }

  window.MSTurnSignal = { notify: notify, settings: settings, save: save, mountSettings: mountSettings };
})();
