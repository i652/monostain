<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/panel/analytics';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/analytics.js'];
$anJson = json_encode($analytics, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms" id="ms-an-root">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title">Аналитика</h1>
      <nav class="ms-an-periods" aria-label="Период">
        <?php foreach ($analytics['periods'] as $p): ?>
          <a class="ms-btn ms-btn--sm<?= $p === $analytics['days'] ? ' ms-btn--primary' : ' ms-btn--ghost' ?>" href="/panel/analytics?days=<?= (int) $p ?>"<?= $p === $analytics['days'] ? ' aria-current="page"' : '' ?>><?= (int) $p ?> дней</a>
        <?php endforeach; ?>
      </nav>
      <a class="small" href="/panel/payments">Платежи</a>
      <a class="small" href="/panel/status">Состояние сервиса</a>
    </div>
    <div id="ms-an-app"></div>
  </div>
  <script type="application/json" id="ms-an-data"><?= $anJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
