/* Моностейн: блок настроек сигналов хода (комната партии, профиль). */
(function () {
  'use strict';
  if (!window.MSTurnSignal) return;
  ['ms-signal-panel', 'ms-signal-settings'].forEach(function (id) {
    var el = document.getElementById(id);
    window.MSTurnSignal.mountSettings(el);
    if (el && window.MSPush) window.MSPush.mount(el);
  });
})();
