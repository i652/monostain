/* Моностейн: модерация — апелляции игрока, решения модератора. */
(function () {
  'use strict';

  var root = document.getElementById('ms-mod-root');
  if (!root) return;
  var msg = document.getElementById('ms-mod-msg');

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

  root.addEventListener('submit', function (ev) {
    var f = ev.target;
    var req = null;
    if (f.hasAttribute('data-decide')) {
      req = api('/api/v1/moderation/reports/' + f.getAttribute('data-decide'), { decision: f.decision.value, note: f.note.value });
    } else if (f.hasAttribute('data-appeal')) {
      req = api('/api/v1/moderation/sanctions/' + f.getAttribute('data-appeal') + '/appeal', { text: f.text.value });
    } else if (f.hasAttribute('data-appeal-decide')) {
      var accept = ev.submitter ? ev.submitter.getAttribute('data-accept') === '1' : false;
      req = api('/api/v1/moderation/sanctions/' + f.getAttribute('data-appeal-decide') + '/appeal-decision', { accept: accept, answer: f.answer.value });
    }
    if (!req) return;
    ev.preventDefault();
    Array.prototype.forEach.call(f.querySelectorAll('button'), function (b) { b.disabled = true; });
    req.then(function () { window.location.reload(); }).catch(function (e) {
      msg.textContent = e.message;
      msg.className = 'small ms-error-text';
      Array.prototype.forEach.call(f.querySelectorAll('button'), function (b) { b.disabled = false; });
    });
  });
})();
