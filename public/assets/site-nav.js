/* Моностейн: шапка сайта — выпадающие меню (<details>) и бургер на телефоне. */
(() => {
  'use strict';
  const menus = Array.from(document.querySelectorAll('.site-menu'));
  const closeAll = (except) => menus.forEach((m) => { if (m !== except) m.open = false; });

  menus.forEach((m) => {
    m.addEventListener('toggle', () => { if (m.open) closeAll(m); });
  });
  document.addEventListener('click', (e) => {
    if (!e.target.closest('.site-menu')) closeAll(null);
  });
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    const open = menus.find((m) => m.open);
    if (open) { open.open = false; open.querySelector('summary')?.focus(); }
  });

  const burger = document.getElementById('burger-btn');
  const nav = document.getElementById('top-nav');
  if (burger && nav) {
    burger.addEventListener('click', () => {
      const on = nav.classList.toggle('open');
      burger.setAttribute('aria-expanded', on ? 'true' : 'false');
      document.body.classList.toggle('is-nav-open', on);
    });
  }
})();
