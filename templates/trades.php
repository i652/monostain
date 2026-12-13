<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/trades';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/trades.js'];
$tradeJson = json_encode($tradeData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$r = $tradeData['rules'];
ob_start();
?>
<div class="ms" id="ms-trades-root">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title">Обмен</h1>
      <span class="muted small">Оформление на оформление с друзьями. Без денег, подарков и перепродажи.</span>
    </div>
    <div class="ms-card">
      <ul class="ms-mod-rules small">
        <li>Только вещь на вещь: с каждой стороны от 1 до <?= (int) $r['max_items'] ?> предметов.</li>
        <li>Только с друзьями и только купленное оформление (награды сезона и вещи «Плюс» не меняются).</li>
        <li>Вещь можно отдать через <?= (int) $r['hold_days'] ?> дней после покупки или обмена.</li>
        <li>Обмен открывается через <?= (int) $r['min_days'] ?> дней после регистрации и <?= (int) $r['min_games'] ?> партий; до <?= (int) $r['per_day'] ?> предложений в сутки.</li>
      </ul>
      <?php if ($tradeData['blocker'] !== null): ?>
        <p class="ms-banner" role="note"><?= htmlspecialchars((string) $tradeData['blocker'], ENT_QUOTES, 'UTF-8') ?></p>
      <?php endif; ?>
    </div>
    <div id="ms-trades-app"></div>
  </div>
  <script type="application/json" id="ms-trades-data"><?= $tradeJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
