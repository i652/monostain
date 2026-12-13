/* Моностейн: Web Push — включить/выключить уведомления «ваш ход» и «друг зовёт». */
(function () {
  'use strict';

  var meta = document.querySelector('meta[name="ms-push-key"]');
  var key = meta ? meta.getAttribute('content') : '';
  var supported = !!(key && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window);

  function keyBytes(b64) {
    var s = b64.replace(/-/g, '+').replace(/_/g, '/');
    s += '===='.slice(0, (4 - s.length % 4) % 4);
    var raw = atob(s);
    var out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }

  function post(url, body) {
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || T('Ошибка')); return d; }); });
  }

  function current() {
    return navigator.serviceWorker.ready.then(function (reg) { return reg.pushManager.getSubscription().then(function (sub) { return { reg: reg, sub: sub }; }); });
  }

  function enable() {
    return Notification.requestPermission().then(function (perm) {
      if (perm !== 'granted') throw new Error(T('Уведомления запрещены в настройках браузера'));
      return current();
    }).then(function (c) {
      return c.sub || c.reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(key) });
    }).then(function (sub) { return post('/api/v1/push/subscribe', sub.toJSON()); });
  }

  function disable() {
    return current().then(function (c) {
      if (!c.sub) return null;
      var endpoint = c.sub.endpoint;
      return c.sub.unsubscribe().then(function () { return post('/api/v1/push/unsubscribe', { endpoint: endpoint }); });
    });
  }

  function mount(el) {
    if (!el) return;
    var box = document.createElement('div');
    box.className = 'ms-push';
    el.appendChild(box);
    if (!supported) {
      var ios = /iphone|ipad|ipod/i.test(navigator.userAgent);
      box.innerHTML = key && ios ? ('<p class="small muted">' + T('Уведомления на iPhone работают в установленном приложении: «Поделиться» → «На экран „Домой“».') + '</p>') : '';
      return;
    }
    function draw() {
      current().then(function (c) {
        var on = !!c.sub && Notification.permission === 'granted';
        box.innerHTML = '<p class="small muted">' + (on ? T('Уведомления включены на этом устройстве: придут, если вы ушли с сайта, а ход за вами.')
          : T('Уведомление «ваш ход» придёт, даже когда сайт закрыт.')) + '</p>' +
          '<button type="button" class="ms-btn ms-btn--sm' + (on ? '' : ' ms-btn--primary') + '">' + (on ? T('Выключить уведомления') : T('Включить уведомления')) + '</button>';
        box.querySelector('button').onclick = function (ev) {
          ev.target.disabled = true;
          (on ? disable() : enable()).then(draw).catch(function (e) { box.querySelector('p').textContent = e.message; ev.target.disabled = false; });
        };
      });
    }
    draw();
  }

  // Подписка привязана к вошедшему: раз за сессию напоминаем серверу, чей это браузер.
  if (supported && Notification.permission === 'granted') {
    try {
      if (!sessionStorage.getItem('ms_push_sync')) {
        current().then(function (c) {
          if (c.sub) post('/api/v1/push/subscribe', c.sub.toJSON()).then(function () { sessionStorage.setItem('ms_push_sync', '1'); }).catch(function () {});
        });
      }
    } catch (e) { /* приватный режим */ }
  }

  window.MSPush = { mount: mount, supported: supported };
})();
