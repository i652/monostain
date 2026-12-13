<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/clubs';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/clubs.js'];
$clubData['isAdmin'] = ($viewer['role'] ?? '') === 'admin';
$clubData['me'] = (int) ($viewer['sub'] ?? 0);
$clubData['appUrl'] = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/');
$clubJson = json_encode(\Stain\I18n::tree($clubData), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms" id="ms-clubs-root">
  <div class="ms-shop">
    <?php if ($clubData['view'] === 'list'): ?>
      <section class="ms-promo ms-promo--fairytale ms-promo--wide ms-promo--full ms-clubs-hero">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Клубы') ?></span>
          <h1 class="ms-promo__title"><?= __h('Соберите свою компанию') ?></h1>
          <span class="ms-promo__text"><?= __h('Клуб — это ваши друзья в одном месте: общий рейтинг, клубные столы, которые видят все участники, и тег клуба рядом с ником за игровым столом.') ?></span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/fairytale.svg" alt="" width="900" height="900">
      </section>
    <?php endif; ?>
    <div id="ms-clubs-app"></div>
  </div>
  <script type="application/json" id="ms-clubs-data"><?= $clubJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
