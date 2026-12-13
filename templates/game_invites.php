<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/game/invites';
$pageStyles = ['/assets/game.css'];
ob_start();
?>
<div class="ms ms-page">
  <?php $hero = ['theme' => 'resort', 'chip' => 'Друзья', 'title' => 'Приглашения', 'lead' => 'Сюда приходят приглашения в партии от друзей. Примите, и вы сразу за столом.', 'actions' => '<a class="ms-btn ms-btn--xl ms-btn--primary" href="/friends">' . __h('Позвать друзей') . '</a>', 'mascot' => 'mishka-hello']; require __DIR__ . '/partials/page_hero.php'; ?>
  <div class="ms-card">
    <?php if ($invites === []): ?>
      <div class="ms-empty">
        <img class="ms-mascot ms-mascot--empty" src="/assets/mascot/mishka-empty.svg" alt="" width="96" height="104">
        <p><b><?= __h('У вас нет активных приглашений.') ?></b></p>
        <p><?= __h('Создайте свою партию и позовите друзей по ссылке.') ?></p>
        <a class="ms-btn ms-btn--primary" href="/game/new"><?= __h('Новая партия') ?></a>
      </div>
    <?php else: ?>
      <div class="ms-tables">
      <?php foreach ($invites as $invite): ?>
        <?php $from = (string) ($invite['from_nickname'] ?? ''); ?>
        <div class="ms-table-row">
          <div><b><?= $from !== '' ? htmlspecialchars($from, ENT_QUOTES, 'UTF-8') : __h('Друг') ?></b> <?= __h('зовёт вас за стол') ?></div>
          <a class="ms-btn ms-btn--primary" href="/game/<?= htmlspecialchars((string) $invite['game_id'], ENT_QUOTES, 'UTF-8') ?>?invite=<?= rawurlencode((string) $invite['token']) ?>"><?= __h('Принять') ?></a>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
