<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/trades';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/trades.js'];
$tradeJson = json_encode(\Stain\I18n::tree($tradeData), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$r = $tradeData['rules'];
ob_start();
?>
<div class="ms" id="ms-trades-root">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title"><?= __h('Обмен') ?></h1>
      <span class="muted small"><?= __h('Оформление на оформление с друзьями. Без денег, подарков и перепродажи.') ?></span>
    </div>
    <div class="ms-card">
      <ul class="ms-mod-rules small">
        <li><?= __h('Только вещь на вещь: с каждой стороны от 1 до') ?> <?= (int) $r['max_items'] ?> <?= __h('предметов.') ?></li>
        <li><?= __h('Только с друзьями и только купленное оформление (награды сезона и вещи «Плюс» не меняются).') ?></li>
        <li><?= __h('Вещь можно отдать через') ?> <?= (int) $r['hold_days'] ?> <?= __h('дней после покупки или обмена.') ?></li>
        <li><?= __h('Обмен открывается через') ?> <?= (int) $r['min_days'] ?> <?= __h('дней после регистрации и') ?> <?= (int) $r['min_games'] ?> <?= __h('партий; до') ?> <?= (int) $r['per_day'] ?> <?= __h('предложений в сутки.') ?></li>
      </ul>
      <?php if ($tradeData['blocker'] !== null): ?>
        <p class="ms-banner" role="note"><?= __h((string) $tradeData['blocker']) ?></p>
      <?php endif; ?>
    </div>
    <div id="ms-trades-app"></div>
  </div>
  <script type="application/json" id="ms-trades-data"><?= $tradeJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
