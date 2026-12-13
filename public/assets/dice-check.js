/* Проверка честных кубиков после партии: те же формулы, что FairDice на сервере (commit–reveal). */
(function () {
  'use strict';
  var enc = new TextEncoder();
  function hex(buf) {
    return Array.prototype.map.call(new Uint8Array(buf), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }
  /**
   * data: { seed, seed_hash, rolls: [{rn, dice}] }.
   * Ответ: { hashOk, total, bad } — совпал ли отпечаток и сколько значений не совпало.
   */
  function verify(data) {
    if (!window.crypto || !crypto.subtle) return Promise.reject(new Error(T('Браузер не поддерживает проверку (нужен HTTPS)')));
    var limit = Math.floor(0xFFFFFFFF / 6) * 6;
    return crypto.subtle.digest('SHA-256', enc.encode(data.seed)).then(function (h) {
      if (hex(h) !== data.seed_hash) return { hashOk: false, total: 0, bad: 0 };
      return crypto.subtle.importKey('raw', enc.encode(data.seed), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']).then(function (key) {
        function die(n, attempt) {
          return crypto.subtle.sign('HMAC', key, enc.encode(n + ':0:' + attempt)).then(function (sig) {
            var v = new DataView(sig).getUint32(0, false);
            return v < limit ? (v % 6) + 1 : die(n, attempt + 1);
          });
        }
        var total = 0;
        var bad = 0;
        return data.rolls.reduce(function (p, r) {
          return p.then(function () {
            var from = r.rn - r.dice.length + 1;
            return Promise.all(r.dice.map(function (_, k) { return die(from + k, 0); })).then(function (vals) {
              vals.forEach(function (v, k) {
                total++;
                if ((k === 2 ? ((v - 1) % 3) + 1 : v) !== r.dice[k]) bad++; // третий кубик «Скорости» — 1..3
              });
            });
          });
        }, Promise.resolve()).then(function () { return { hashOk: true, total: total, bad: bad }; });
      });
    });
  }
  window.MSDiceCheck = { verify: verify };
})();
