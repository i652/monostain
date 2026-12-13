<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/clubs';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/clubs.js'];
$clubData['isAdmin'] = ($viewer['role'] ?? '') === 'admin';
$clubData['me'] = (int) ($viewer['sub'] ?? 0);
$clubJson = json_encode(\Stain\I18n::tree($clubData), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms" id="ms-clubs-root">
  <div class="ms-shop">
    <?php if ($clubData['view'] === 'list'): ?>
      <div class="ms-topbar">
        <h1 class="ms-topbar__title"><?= __h('Клубы') ?></h1>
        <span class="muted small"><?= __h('Играйте командой: общий рейтинг, клубные столы и тег клуба за игровым столом.') ?></span>
      </div>
    <?php endif; ?>
    <div id="ms-clubs-app"></div>
  </div>
  <script type="application/json" id="ms-clubs-data"><?= $clubJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
