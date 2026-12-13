<?php
declare(strict_types=1);
/** Гость по ссылке-приглашению: что за стол и вход/регистрация с возвратом к столу. */
ob_start();
?>
<section class="auth-wrap invite-landing">
  <div class="invite-landing__head">
    <h1><?= __h('Вас зовут за стол') ?></h1>
    <p><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></p>
    <?php if ($preview['status'] !== 'waiting'): ?>
      <p class="small muted"><?= __h('Партия уже идёт: после входа вы сможете посмотреть её или начать свою.') ?></p>
    <?php else: ?>
      <p class="small muted"><?= __h('Войдите или зарегистрируйтесь — и сразу окажетесь за столом.') ?></p>
    <?php endif; ?>
  </div>
  <?php $authFormUid = 'page'; require __DIR__ . '/partials/auth_forms.php'; ?>
</section>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
