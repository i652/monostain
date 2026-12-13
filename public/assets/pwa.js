/* Моностейн: регистрация service worker и кнопка «Установить приложение». */
(function () {
  'use strict';

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('/sw.js').catch(function () { /* без SW сайт работает как обычно */ });
    });
  }

  var standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  var deferred = null;

  function buttons() { return document.querySelectorAll('[data-pwa-install]'); }

  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferred = e;
    Array.prototype.forEach.call(buttons(), function (b) { b.hidden = false; });
  });

  window.addEventListener('appinstalled', function () {
    deferred = null;
    Array.prototype.forEach.call(buttons(), function (b) { b.hidden = true; });
  });

  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-pwa-install]');
    if (!b || !deferred) return;
    deferred.prompt();
    deferred.userChoice.then(function () { deferred = null; b.hidden = true; });
  });

  // iPhone/iPad: установки по кнопке нет — подсказываем путь через «Поделиться».
  document.addEventListener('DOMContentLoaded', function () {
    var ios = /iphone|ipad|ipod/i.test(navigator.userAgent);
    Array.prototype.forEach.call(document.querySelectorAll('[data-pwa-ios]'), function (el) {
      el.hidden = !(ios && !standalone);
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-pwa-installed]'), function (el) {
      el.hidden = !standalone;
    });
  });
})();
