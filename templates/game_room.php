<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/game/' . (string) $room['game']['id'];
$pageStyles = ['/assets/game.css', '/assets/fx.css'];
$pageScripts = ['/assets/board-render.js', '/assets/board-fx.js', '/assets/dice-check.js', '/assets/game.js', '/assets/signal-settings.js'];
$initialJson = json_encode(\Stain\I18n::tree($room['snapshot']), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$e = static fn(string $s): string => htmlspecialchars(__($s), ENT_QUOTES, 'UTF-8');
$isPlayer = $room['self'] !== null;
ob_start();
?>
<div class="ms">
  <?php if (!empty($roomNotice)): ?>
    <p class="ms-error" role="alert"><?= $e((string) $roomNotice) ?></p>
  <?php endif; ?>
  <div class="ms-room ms-room--solo" id="ms-room" data-game="<?= $e((string) $room['game']['id']) ?>" data-board="<?= $e((string) $room['board_name']) ?>" data-newbie="<?= !empty($room['newbie']) ? '1' : '0' ?>">
    <aside class="ms-col ms-col--left">
      <div class="ms-players" id="ms-players" aria-label="<?= __h('Игроки') ?>"></div>
      <div class="ms-react" id="ms-react" role="group" aria-label="<?= __h('Быстрые реакции') ?>" hidden></div>
      <div class="ms-card ms-log" id="ms-log" aria-label="<?= __h('Журнал') ?>" aria-live="polite"></div>
    </aside>

    <section class="ms-col ms-col--center">
      <div class="ms-topbar" id="ms-topbar">
        <div class="ms-topbar__head">
          <a class="ms-focus-home" href="/game" title="<?= __h('Мои игры') ?>" aria-label="<?= __h('Мои игры') ?>">‹ <?= __h('Моностейн') ?></a>
          <span class="ms-topbar__title" id="ms-title"><?= $e((string) $room['board_name']) ?></span>
          <span class="ms-timer" id="ms-timer" aria-live="off"></span>
        </div>
        <span class="ms-topbar__phase" id="ms-phase"></span>
        <span class="ms-dice" id="ms-dice" aria-label="<?= __h('Кубики') ?>"></span>
        <button type="button" class="ms-hudlink" data-tab="log"><?= __h('Журнал ходов') ?></button>
      </div>
      <div class="ms-boardwrap" id="ms-boardwrap">
        <svg id="ms-svg" role="img" aria-label="<?= __h('Игровое поле') ?>"></svg>
        <div class="ms-tip" id="ms-tip" role="tooltip" hidden></div>
        <div class="ms-overlay hidden" id="ms-overlay"></div>
      </div>
    </section>

    <aside class="ms-col ms-col--right">
      <div class="ms-card ms-action" id="ms-action"></div>
      <div class="ms-card hidden" id="ms-cellinfo"></div>
      <nav class="ms-dock" id="ms-tabs" aria-label="<?= __h('Панели партии') ?>">
        <?php if ($isPlayer): ?>
          <button type="button" class="ms-dock__btn" data-tab="props"><span class="ms-dock__ic" aria-hidden="true">🏠</span><?= __h('Имущество') ?></button>
        <?php endif; ?>
        <button type="button" class="ms-dock__btn" data-tab="trades"><span class="ms-dock__ic" aria-hidden="true">🤝</span><?= __h('Сделки') ?></button>
        <button type="button" class="ms-dock__btn" data-tab="chat"><span class="ms-dock__ic" aria-hidden="true">💬</span><?= __h('Чат') ?></button>
        <button type="button" class="ms-dock__btn" data-tab="rules"><span class="ms-dock__ic" aria-hidden="true">📖</span><?= __h('Правила') ?></button>
      </nav>
      <div class="ms-dock__extra">
        <details class="ms-signal">
          <summary class="ms-btn ms-btn--sm ms-btn--ghost" title="<?= __h('Сигналы хода') ?>" aria-label="<?= __h('Сигналы хода') ?>">🔔</summary>
          <div class="ms-card ms-signal__panel" id="ms-signal-panel"></div>
        </details>
        <?php if ($isPlayer): ?>
          <button type="button" class="ms-btn ms-btn--sm ms-btn--ghost ms-btn--danger" id="ms-resign"><?= __h('Сдаться') ?></button>
        <?php endif; ?>
      </div>
    </aside>
  </div>
  <script type="application/json" id="ms-initial"><?= $initialJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
