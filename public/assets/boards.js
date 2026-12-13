/* Моностейн: проверка полей игроков модератором. */
(function () {
  'use strict';
  var msg = document.getElementById('ms-review-msg');
  document.addEventListener('submit', function (ev) {
    var f = ev.target.closest('[data-review]');
    if (!f) return;
    ev.preventDefault();
    var approve = ev.submitter ? ev.submitter.getAttribute('data-approve') === '1' : false;
    fetch('/api/v1/boards/' + f.getAttribute('data-review') + '/review', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ approve: approve, note: f.note.value })
    }).then(function (r) {
      return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || 'Ошибка'); return d; });
    }).then(function () { location.reload(); }).catch(function (e) { if (msg) { msg.textContent = e.message; msg.className = 'small ms-error-text'; } });
  });
})();
