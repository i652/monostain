<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/watch';
$pageStyles = ['/assets/game.css'];
$e = static fn(string $s): string => htmlspecialchars(__($s), ENT_QUOTES, 'UTF-8');
$names = static function (array $players) use ($e): string {
    return implode(', ', array_map(static fn(array $p): string => $e($p['name']) . ($p['bot'] ? ' <span class="ms-pill">' . __h('бот') . '</span>' : ''), $players));
};
ob_start();
?>
<div class="ms">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title"><?= __h('Смотреть') ?></h1>
      <span class="muted small"><?= __h('Открытые партии можно смотреть вживую.') ?></span>
    </div>
    <section class="ms-card">
      <h2><?= __h('Идут сейчас') ?></h2>
      <?php if ($watch['live'] === []): ?>
        <p class="muted"><?= __h('Сейчас открытых партий нет.') ?> <a href="/game/new"><?= __h('Начните свою') ?></a>.</p>
      <?php else: ?>
        <div class="ms-tables">
          <?php foreach ($watch['live'] as $g): ?>
            <div class="ms-table-row">
              <div><b><?= $e($g['mode']) ?></b> · <?= $e($g['board']) ?> <?= __h('· раунд') ?> <?= (int) $g['round'] ?>
                <div class="small muted"><?= $names($g['players']) ?></div></div>
              <a class="ms-btn ms-btn--sm" href="/game/<?= $e($g['id']) ?>"><?= __h('Смотреть') ?></a>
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
