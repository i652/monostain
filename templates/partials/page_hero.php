<?php
declare(strict_types=1);
/*
 * Шапка страницы-витрины: открытка поля (как промо-баннер на главной) с крупным заголовком.
 * $hero = ['theme' => 'neon', 'chip' => 'Сообщество', 'title' => 'Турниры', 'lead' => '…', 'actions' => '<a …>…</a>', 'mascot' => 'mishka-win'];
 * Тексты переводятся здесь (__h, подстановки lead — в lead_params), actions — готовый HTML.
 */
$heroTheme = preg_replace('~[^a-z]~', '', (string) ($hero['theme'] ?? 'world'));
?>
<section class="ms-promo ms-promo--<?= $heroTheme ?> ms-page-hero">
  <span class="ms-promo__body">
    <?php if (($hero['chip'] ?? '') !== ''): ?><span class="ms-promo__chip"><?= __h((string) $hero['chip']) ?></span><?php endif; ?>
    <h1 class="ms-promo__title"><?= ($hero['raw_title'] ?? false) ? htmlspecialchars((string) $hero['title'], ENT_QUOTES, 'UTF-8') : __h((string) $hero['title']) ?></h1>
    <?php if (($hero['lead'] ?? '') !== ''): ?><span class="ms-promo__text"><?= __h((string) $hero['lead'], (array) ($hero['lead_params'] ?? [])) ?></span><?php endif; ?>
    <?php if (($hero['actions'] ?? '') !== ''): ?><span class="ms-page-hero__actions"><?= $hero['actions'] ?></span><?php endif; ?>
  </span>
  <?php if (($hero['mascot'] ?? '') !== ''): ?>
    <img class="ms-mascot ms-page-hero__bear" src="/assets/mascot/<?= preg_replace('~[^a-z-]~', '', (string) $hero['mascot']) ?>.svg" alt="" width="200" height="216">
  <?php endif; ?>
  <img class="ms-promo__art" src="/assets/boards/<?= $heroTheme ?>.svg" alt="" width="900" height="900">
</section>
