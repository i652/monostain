<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/game/' . (string) $room['game']['id'];
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/board-render.js', '/assets/dice-check.js', '/assets/game.js', '/assets/signal-settings.js'];
$initialJson = json_encode(\Stain\I18n::tree($room['snapshot']), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$e = static fn(string $s): string => htmlspecialchars(__($s), ENT_QUOTES, 'UTF-8');
$isPlayer = $room['self'] !== null;
ob_start();
?>
<div class="ms">
  <?php if (!empty($roomNotice)): ?>
    <p class="ms-error" role="alert"><?= $e((string) $roomNotice) ?></p>
  <?php endif; ?>
  <div class="ms-room" id="ms-room" data-game="<?= $e((string) $room['game']['id']) ?>" data-board="<?= $e((string) $room['board_name']) ?>" data-newbie="<?= !empty($room['newbie']) ? '1' : '0' ?>">
    <aside class="ms-col ms-col--left">
      <div class="ms-players" id="ms-players" aria-label="<?= __h('Игроки') ?>"></div>
      <div class="ms-react" id="ms-react" role="group" aria-label="<?= __h('Быстрые реакции') ?>" hidden></div>
      <div class="ms-card ms-log" id="ms-log" aria-label="<?= __h('Журнал') ?>" aria-live="polite"></div>
    </aside>

    <section class="ms-col ms-col--center">
      <div class="ms-topbar">
        <span class="ms-topbar__title" id="ms-title"><?= $e((string) $room['board_name']) ?></span>
        <span id="ms-phase"></span>
        <span class="ms-dice" id="ms-dice" aria-label="<?= __h('Кубики') ?>"></span>
        <span class="ms-timer" id="ms-timer" aria-live="off"></span>
        <details class="ms-signal">
          <summary class="ms-btn ms-btn--sm ms-btn--ghost" title="<?= __h('Сигналы хода') ?>" aria-label="<?= __h('Сигналы хода') ?>">🔔</summary>
          <div class="ms-card ms-signal__panel" id="ms-signal-panel"></div>
        </details>
      </div>
      <div class="ms-boardwrap">
        <svg id="ms-svg" role="img" aria-label="<?= __h('Игровое поле') ?>"></svg>
        <div class="ms-overlay hidden" id="ms-overlay"></div>
      </div>
    </section>

    <aside class="ms-col ms-col--right">
      <div class="ms-card ms-action" id="ms-action"></div>
      <div class="ms-card hidden" id="ms-cellinfo"></div>
      <div class="ms-card ms-side">
        <nav class="ms-tabs" id="ms-tabs">
          <button type="button" data-tab="props"><?= __h('Имущество') ?></button>
          <button type="button" data-tab="trades"><?= __h('Сделки') ?></button>
          <button type="button" data-tab="chat"><?= __h('Чат') ?></button>
          <button type="button" data-tab="rules"><?= __h('Правила') ?></button>
        </nav>
        <div class="ms-tabpanel" id="ms-tabpanel"></div>
      </div>
      <?php if ($isPlayer): ?>
        <div class="ms-action__row">
          <span class="muted small ms-kbdhint"><?= __h('Пробел — главное действие, 1/2 — маршрут') ?></span>
          <button type="button" class="ms-btn ms-btn--sm ms-btn--ghost ms-btn--danger" id="ms-resign"><?= __h('Сдаться') ?></button>
        </div>
      <?php endif; ?>
    </aside>
  </div>
  <script type="application/json" id="ms-initial"><?= $initialJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
