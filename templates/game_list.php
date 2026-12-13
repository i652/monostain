<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/game';
ob_start();
$formatRuDate = static function (string $raw): string {
  try {
    $d = new DateTimeImmutable($raw);
  } catch (Throwable) {
    return $raw;
  }
  $now = new DateTimeImmutable('now');
  if (\Stain\I18n::lang() === 'en') {
    return $d->format($d->format('Y') === $now->format('Y') ? 'M j \\a\\t H:i' : 'M j, Y \\a\\t H:i');
  }
  $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
  $day = (int) $d->format('j');
  $month = $months[(int) $d->format('n')] ?? $d->format('m');
  $time = $d->format('H:i');
  if ($d->format('Y') === $now->format('Y')) {
    return $day . ' ' . $month . ' в ' . $time;
  }
  return $day . ' ' . $month . ' ' . $d->format('Y') . ' года в ' . $time;
};
?>
<section class="panel-grid">
  <h1><?= __h('Игры') ?></h1>
  <div class="panel-block">
    <?php if ($games === []): ?>
      <p><?= __h('Пока нет игр.') ?> <a href="/game/new"><?= __h('Создать первую') ?></a>.</p>
    <?php else: ?>
      <div class="panel-list">
      <?php foreach ($games as $game): ?>
        <div class="panel-list-item panel-list-item--row">
          <div class="panel-list-item__text">
            <strong><?= __h((string) (($game['board_template_name'] ?? '') ?: 'Без шаблона')) ?></strong>
            <div class="meta">
              <?= __h('Статус:') ?> <?= __h(['waiting' => 'ждёт игроков', 'active' => 'идёт', 'finished' => 'завершена', 'cancelled' => 'отменена'][(string) ($game['status'] ?? '')] ?? (string) ($game['status'] ?? '')) ?> <?= __h('· Игроков:') ?> <?= (int) ($game['players_count'] ?? 0) ?> <?= __h('· Финальные монеты:') ?> <?= (int) ($game['final_cash'] ?? 0) ?> ·
              <?= htmlspecialchars($formatRuDate((string) ($game['created_at'] ?? '')), ENT_QUOTES, 'UTF-8') ?>
            </div>
          </div>
          <a class="btn btn-outline" href="/game/<?= htmlspecialchars((string) ($game['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><?= __h('Открыть') ?></a>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
