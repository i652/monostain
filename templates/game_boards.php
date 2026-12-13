<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/panel/game-boards';
$pageStyles = ['/assets/game.css'];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
ob_start();
?>
<div class="ms" style="max-width:900px;margin:0 auto">
  <div class="ms-topbar" style="margin-bottom:12px">
    <h1 class="ms-topbar__title">Поля для игры</h1>
    <a class="ms-btn ms-btn--primary" href="/panel/game-boards/new">＋ Новое поле</a>
  </div>
  <div class="ms-tables">
    <?php foreach ($templates as $tpl): ?>
      <?php $published = in_array($tpl['is_published'] ?? false, [true, 't', '1', 1, 'true'], true); ?>
      <div class="ms-table-row">
        <div>
          <b><?= $e((string) ($tpl['name'] ?? '')) ?></b>
          <div class="small muted">№<?= (int) ($tpl['id'] ?? 0) ?></div>
        </div>
        <span class="ms-pill <?= $published ? 'ms-pill--indigo' : 'ms-pill--red' ?>"><?= $published ? 'опубликовано' : 'черновик' ?></span>
        <a class="ms-btn ms-btn--sm" href="/panel/game-boards/<?= (int) ($tpl['id'] ?? 0) ?>/edit">Редактировать</a>
      </div>
    <?php endforeach; ?>
    <?php if ($templates === []): ?>
      <p class="muted">Полей пока нет. Запустите <code>php bin/seed_admin.php</code> или создайте новое.</p>
    <?php endif; ?>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
