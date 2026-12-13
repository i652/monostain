/* Моностейн: копирование личной ссылки-приглашения в профиле. */
(function () {
  var b = document.getElementById('ms-invite-copy'), i = document.getElementById('ms-invite-url');
  if (!b || !i) return;
  b.addEventListener('click', function () {
    var url = i.value;
    if (navigator.share && matchMedia('(pointer: coarse)').matches) { navigator.share({ title: 'Моностейн', text: 'Сыграем в Моностейн?', url: url }).catch(function () {}); return; }
    (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(function () { b.textContent = 'Скопировано'; }, function () { i.select(); });
  });
})();
