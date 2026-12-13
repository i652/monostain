/* Моностейн: блок настроек сигналов хода (комната партии, профиль). */
(function () {
  'use strict';
  if (!window.MSTurnSignal) return;
  ['ms-signal-panel', 'ms-signal-settings'].forEach(function (id) {
    window.MSTurnSignal.mountSettings(document.getElementById(id));
  });
})();
