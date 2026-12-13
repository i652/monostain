<?php
declare(strict_types=1);
/* Подвал сайта: бренд с Мишкой, переключатели темы и языка, ссылки по разделам. */
$msLangBack = rawurlencode((string) ($_SERVER['REQUEST_URI'] ?? '/'));
?>
<footer class="footer site-footer">
  <div class="site-footer__inner">
    <div class="site-footer__brand">
      <a class="site-brand" href="/">
        <img class="site-brand__mark" src="/assets/mascot/mishka-avatar.svg" alt="" width="44" height="44">
        <span class="site-brand__name"><?= __h('Моностейн') ?></span>
      </a>
      <p class="site-footer__tagline"><?= __h('Экономическая настолка с перекрёстками. Покупайте улицы, стройте отели, выбирайте путь.') ?></p>
      <div class="site-footer__controls">
        <div class="site-toggle" role="group" aria-label="<?= __h('Режим темы') ?>">
          <button class="site-toggle__btn theme-toggle-btn" type="button" data-theme-mode="day" aria-label="<?= __h('Светлая тема') ?>" title="<?= __h('День') ?>">
            <svg viewBox="0 0 24 24" width="16" height="16" focusable="false" aria-hidden="true">
              <circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="1.8"/>
              <path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.2 2.2M16.9 16.9l2.2 2.2M19.1 4.9l-2.2 2.2M7.1 16.9l-2.2 2.2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
            </svg>
          </button>
          <button class="site-toggle__btn theme-toggle-btn" type="button" data-theme-mode="night" aria-label="<?= __h('Тёмная тема') ?>" title="<?= __h('Ночь') ?>">
            <svg viewBox="0 0 24 24" width="16" height="16" focusable="false" aria-hidden="true">
              <path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
            </svg>
          </button>
        </div>
        <div class="site-toggle" role="group" aria-label="<?= __h('Язык') ?>">
          <?php foreach (['ru' => 'RU', 'en' => 'EN'] as $code => $label): ?>
          <a class="site-toggle__btn<?= \Stain\I18n::lang() === $code ? ' is-active' : '' ?>" href="/lang/<?= $code ?>?back=<?= $msLangBack ?>" hreflang="<?= $code ?>" lang="<?= $code ?>"<?= \Stain\I18n::lang() === $code ? ' aria-current="true"' : '' ?>><?= $label ?></a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <nav class="site-footer__cols" aria-label="<?= __h('Разделы сайта') ?>">
      <div>
        <h2 class="site-footer__title"><?= __h('Игра') ?></h2>
        <ul>
          <li><a href="/game/new"><?= __h('Играть') ?></a></li>
          <li><a href="/watch"><?= __h('Смотреть партии') ?></a></li>
          <li><a href="/shop"><?= __h('Магазин') ?></a></li>
        </ul>
      </div>
      <div>
        <h2 class="site-footer__title"><?= __h('Сообщество') ?></h2>
        <ul>
          <li><a href="/rating"><?= __h('Рейтинг') ?></a></li>
          <li><a href="/tournaments"><?= __h('Турниры') ?></a></li>
          <li><a href="/clubs"><?= __h('Клубы') ?></a></li>
        </ul>
      </div>
      <div>
        <h2 class="site-footer__title"><?= __h('Информация') ?></h2>
        <ul>
          <li><a href="/"><?= __h('Об игре') ?></a></li>
          <li><a href="/feedback"><?= __h('Напишите нам') ?></a></li>
          <li><a href="/site-map"><?= __h('Карта сайта') ?></a></li>
          <?php if (\Stain\Legal::enabled()): ?>
          <li><a href="/offer"><?= __h('Оферта') ?></a></li>
          <li><a href="/refunds"><?= __h('Возврат') ?></a></li>
          <li><a href="/privacy"><?= __h('Персональные данные') ?></a></li>
          <?php endif; ?>
        </ul>
      </div>
    </nav>
  </div>

  <div class="site-footer__legal">
    <p><?= __h('© 2026 Моностейн. Все права защищены.') ?></p>
    <?php if (\Stain\Legal::enabled()): ?><p class="footer__requisites"><?= htmlspecialchars(\Stain\Legal::requisites(), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <p><?= __h('Сделано с') ?> <span class="site-footer__heart" aria-hidden="true">♥</span> <?= __h('в России') ?></p>
  </div>
</footer>
