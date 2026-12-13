<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/auth';
$hideAuthPopup = true;
$pageStyles = ['/assets/game.css'];
ob_start();
?>
<div class="ms ms-auth">
  <img class="ms-mascot ms-auth__bear" src="/assets/mascot/mishka-hello.svg" alt="" width="140" height="151">
  <h1 class="ms-auth__title"><?= __h('Садитесь за стол') ?></h1>
  <p class="ms-auth__lead"><?= __h('Войдите или зарегистрируйтесь за минуту: партии, рейтинг, клубы и друзья ждут.') ?></p>
  <section class="ms-card auth-wrap">
    <?php $authFormUid = 'page'; require __DIR__ . '/partials/auth_forms.php'; ?>
  </section>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
