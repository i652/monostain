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
    <div class="ms-topbar">
      <h1 class="ms-topbar__title"><?= __h('Магазин') ?></h1>
      <span class="muted small"><?= __h('Только оформление: покупки не влияют на исход партии.') ?></span>
      <a class="ms-btn ms-btn--sm ms-btn--ghost" href="/trades"><?= __h('Обмен с друзьями') ?></a>
    </div>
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
