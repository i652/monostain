<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/404';
ob_start();
?>
<section class="not-found">
  <img class="ms-mascot ms-mascot--404" style="display:block;margin:0 auto 12px;max-width:60vw;height:auto" src="/assets/mascot/mishka-lost.svg" alt="<?= __h('Мишка держит карту вверх ногами') ?>" width="220" height="240">
  <h1>404</h1>
  <p><?= __h('Запрошенная страница не найдена.') ?></p>
  <p><a href="/"><?= __h('Вернуться на главную') ?></a></p>
</section>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
