<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/panel/game-boards';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/boards.js'];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
ob_start();
?>
<div class="ms" style="max-width:900px;margin:0 auto">
  <div class="ms-topbar" style="margin-bottom:12px">
    <h1 class="ms-topbar__title">Поля для игры</h1>
    <a class="ms-btn ms-btn--primary" href="/panel/game-boards/new">＋ Новое поле</a>
  </div>
  <?php if (!empty($review)): ?>
    <div class="ms-card" style="margin-bottom:14px">
      <h2 style="margin-bottom:8px">Поля игроков на проверке <span class="muted small"><?= count($review) ?></span></h2>
      <p class="small muted">Откройте поле, прогоните ботами, проверьте названия клеток. Опубликованное поле увидят все в лобби с подписью автора.</p>
      <div class="ms-mod-list">
        <?php foreach ($review as $b): ?>
          <form class="ms-mod-item ms-mod-form" data-review="<?= (int) $b['id'] ?>">
            <b><?= $e((string) $b['name']) ?></b>
            <span class="small muted">автор <?= $e((string) $b['author']) ?></span>
            <a class="ms-btn ms-btn--sm ms-btn--ghost" href="/panel/game-boards/<?= (int) $b['id'] ?>/edit" target="_blank" rel="noopener">Открыть</a>
            <input type="text" name="note" maxlength="500" placeholder="Замечание автору (обязательно при отказе)">
            <button type="submit" class="ms-btn ms-btn--sm ms-btn--primary" data-approve="1">Опубликовать</button>
            <button type="submit" class="ms-btn ms-btn--sm" data-approve="0">Вернуть автору</button>
          </form>
        <?php endforeach; ?>
      </div>
      <p class="small" id="ms-review-msg" role="status"></p>
    </div>
  <?php endif; ?>
  <div class="ms-tables">
    <?php foreach ($templates as $tpl): ?>
      <?php $published = in_array($tpl['is_published'] ?? false, [true, 't', '1', 1, 'true'], true); ?>
      <div class="ms-table-row">
        <div>
          <b><?= $e((string) ($tpl['name'] ?? '')) ?></b>
          <div class="small muted">№<?= (int) ($tpl['id'] ?? 0) ?><?= in_array($tpl['is_player_board'] ?? false, [true, 't', '1', 1, 'true'], true) ? ' · поле игрока' : '' ?></div>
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
