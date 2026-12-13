<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/friends';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/friends.js'];
$friendsJson = json_encode(\Stain\I18n::tree($friendsData), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms" id="ms-friends-root">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title"><?= __h('Друзья') ?></h1>
      <span class="muted small"><?= __h('Видно, кто сейчас на сайте и в какой партии. Пригласить за стол — одна кнопка.') ?></span>
    </div>
    <form class="ms-card ms-form" id="ms-friend-add" autocomplete="off">
      <label class="ms-field"><?= __h('Добавить по нику') ?>
        <input type="text" name="nickname" maxlength="64" required placeholder="<?= __h('Ник игрока') ?>">
      </label>
      <button type="submit" class="ms-btn ms-btn--primary"><?= __h('Отправить заявку') ?></button>
      <p class="small" id="ms-friend-msg" role="status"></p>
    </form>
    <div id="ms-friends-app"></div>
  </div>
  <script type="application/json" id="ms-friends-data"><?= $friendsJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
