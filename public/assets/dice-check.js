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
        }, Promise.resolve()).then(function () {
          return checkIncidents(key, data.incidents).then(function (inc) { return { hashOk: true, total: total, bad: bad, incidents: inc }; });
        });
      });
    });
  }
  /** Значение 1..sides для «броска» n, кубика k — как FairDice::die на сервере. */
  function dieOf(key, n, k, sides, attempt) {
    attempt = attempt || 0;
    var limit = Math.floor(0xFFFFFFFF / sides) * sides;
    return crypto.subtle.sign('HMAC', key, enc.encode(n + ':' + k + ':' + attempt)).then(function (sig) {
      var v = new DataView(sig).getUint32(0, false);
      return v < limit ? (v % sides) + 1 : dieOf(key, n, k, sides, attempt + 1);
    });
  }
  /**
   * Редкие происшествия: в начале каждого круга с from-го «бросок» 1 из chance (кубик 2), вид — кубик 3.
   * Ответ: null (данных нет) или { ok, count } — совпал ли список с тем, что было в партии.
   */
  function checkIncidents(key, inc) {
    if (!inc || !inc.codes) return Promise.resolve(null);
    var expected = [];
    var rounds = [];
    for (var r = inc.from; inc.on && r <= inc.rounds; r++) rounds.push(r);
    return rounds.reduce(function (p, r) {
      return p.then(function () {
        if (expected.length >= inc.max) return null;
        return dieOf(key, inc.base + r, 2, inc.chance).then(function (v) {
          if (v !== 1) return null;
          return dieOf(key, inc.base + r, 3, inc.codes.length).then(function (c) { expected.push({ round: r, code: inc.codes[c - 1] }); });
        });
      });
    }, Promise.resolve()).then(function () {
      var got = inc.list || [];
      var ok = got.length === expected.length && got.every(function (x, i) { return x.round === expected[i].round && x.code === expected[i].code; });
      return { ok: ok, count: got.length };
    });
  }

  window.MSDiceCheck = { verify: verify };
})();
