<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/panel/status';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/status.js'];
$statusJson = json_encode($statusData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms" id="ms-status-root">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title">Состояние сервиса</h1>
      <span class="muted small" id="ms-status-time" role="status"></span>
    </div>
    <div id="ms-status-app"></div>
  </div>
  <script type="application/json" id="ms-status-data"><?= $statusJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
