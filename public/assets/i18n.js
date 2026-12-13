/* Моностейн: перевод интерфейса на клиенте. Ключ — русская строка, словарь встраивает сервер. */
(function () {
  'use strict';
  var D = {};
  try { D = JSON.parse((document.getElementById('ms-i18n') || {}).textContent || '{}'); } catch (e) { D = {}; }
  var lang = document.documentElement.lang === 'en' ? 'en' : 'ru';
  var has = Object.prototype.hasOwnProperty;
  function tr(s) { return typeof s === 'string' && has.call(D, s) ? D[s] : s; }
  // T('Ход {n}', { n: 3 }) — строковые параметры тоже ищутся в словаре (названия клеток, режимов).
  window.T = function (s, p) {
    var out = tr(s);
    if (p) out = String(out).replace(/\{(\w+)\}/g, function (m, k) { return has.call(p, k) && p[k] !== null && p[k] !== undefined ? String(tr(p[k])) : m; });
    return out;
  };
  // TP(n, 'партия', 'партии', 'партий'): в английском — форма для 1 и для остальных.
  window.TP = function (n, one, few, many) {
    var a = Math.abs(n);
    if (lang !== 'ru') return tr(a === 1 ? one : many);
    var m10 = a % 10, m100 = a % 100;
    if (m10 === 1 && m100 !== 11) return one;
    if (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) return few;
    return many;
  };
  window.MS_LANG = lang;
  window.MS_LOCALE = lang === 'en' ? 'en-US' : 'ru-RU';
})();
