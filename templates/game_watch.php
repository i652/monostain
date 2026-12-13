<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/watch';
$pageStyles = ['/assets/game.css'];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$names = static function (array $players) use ($e): string {
    return implode(', ', array_map(static fn(array $p): string => $e($p['name']) . ($p['bot'] ? ' <span class="ms-pill">бот</span>' : ''), $players));
};
ob_start();
?>
<div class="ms">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title">Смотреть</h1>
      <span class="muted small">Открытые партии можно смотреть вживую, законченные — в записи. После партии кубики можно проверить.</span>
    </div>
    <section class="ms-card">
      <h2>Идут сейчас</h2>
      <?php if ($watch['live'] === []): ?>
        <p class="muted">Сейчас открытых партий нет. <a href="/game/new">Начните свою</a>.</p>
      <?php else: ?>
        <div class="ms-tables">
          <?php foreach ($watch['live'] as $g): ?>
            <div class="ms-table-row">
              <div><b><?= $e($g['mode']) ?></b> · <?= $e($g['board']) ?> · раунд <?= (int) $g['round'] ?>
                <div class="small muted"><?= $names($g['players']) ?></div></div>
              <a class="ms-btn ms-btn--sm" href="/game/<?= $e($g['id']) ?>">Смотреть</a>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <section class="ms-card">
      <h2>Недавно закончились</h2>
      <?php if ($watch['finished'] === []): ?>
        <p class="muted">Пока пусто.</p>
      <?php else: ?>
        <div class="ms-tables">
          <?php foreach ($watch['finished'] as $g): ?>
            <div class="ms-table-row">
              <div><b><?= $e($g['mode']) ?></b> · <?= $e($g['board']) ?> · <?= (int) $g['round'] ?> раундов<?= $g['winner'] !== null ? ' · победитель ' . $e((string) $g['winner']) : '' ?>
                <div class="small muted"><?= $names($g['players']) ?></div></div>
              <?php if ($g['has_replay']): ?>
                <a class="ms-btn ms-btn--sm" href="/game/<?= $e($g['id']) ?>/replay">Запись</a>
              <?php else: ?>
                <span class="small muted">без записи</span>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
