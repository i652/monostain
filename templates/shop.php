<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/shop';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/streak.js', '/assets/shop.js'];
$shopJson = json_encode(\Stain\I18n::tree($shop), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms" id="ms-shop-root">
  <div class="ms-shop">
    <?php $hero = ['theme' => 'ocean', 'chip' => 'Оформление', 'title' => 'Магазин', 'lead' => 'Только оформление: покупки не влияют на исход партии.', 'actions' => '<a class="ms-btn ms-btn--soft" href="/trades">' . __h('Обмен с друзьями') . '</a>']; require __DIR__ . '/partials/page_hero.php'; ?>
    <?php if (!empty($shop['test_mode'])): ?>
      <div class="ms-banner" role="note"><?= __h('Тестовый режим: оплата эмулируется, деньги не списываются.') ?></div>
    <?php endif; ?>
    <div class="ms-card ms-streak" id="ms-streak" hidden></div>
    <div id="ms-shop-app"></div>
  </div>
  <script type="application/json" id="ms-shop-data"><?= $shopJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
