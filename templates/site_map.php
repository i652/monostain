<?php
declare(strict_types=1);
use Stain\Services\PostService;

$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/site-map';
$pageStyles = ['/assets/game.css'];
ob_start();
?>
<div class="ms ms-page">
  <?php $hero = ['theme' => 'world', 'chip' => 'Навигация', 'title' => 'Карта сайта', 'lead' => 'Все страницы и публикации Моностейна на одной странице.']; require __DIR__ . '/partials/page_hero.php'; ?>
  <div class="ms-sitemap">
    <section class="ms-card">
      <h3><?= __h('Игра') ?></h3>
      <ul class="ms-sitemap__list">
        <li><a href="/game/new"><?= __h('Играть') ?></a></li>
        <li><a href="/rating"><?= __h('Рейтинг') ?></a></li>
        <li><a href="/tournaments"><?= __h('Турниры') ?></a></li>
        <li><a href="/clubs"><?= __h('Клубы') ?></a></li>
        <li><a href="/watch"><?= __h('Смотреть') ?></a></li>
        <li><a href="/shop"><?= __h('Магазин') ?></a></li>
      </ul>
    </section>
    <section class="ms-card">
      <h3><?= __h('Информация') ?></h3>
      <ul class="ms-sitemap__list">
        <?php foreach ($pages as $p): ?>
          <li><a href="<?= htmlspecialchars($p['url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($p['title'], ENT_QUOTES, 'UTF-8') ?></a></li>
        <?php endforeach; ?>
        <li><a href="/feedback"><?= __h('Напишите нам') ?></a></li>
      </ul>
    </section>
    <section class="ms-card ms-sitemap__posts">
      <h3><?= __h('Посты') ?></h3>
      <ul class="ms-sitemap__list ms-sitemap__list--cols">
        <?php foreach ($posts as $p): ?>
          <li><a href="<?= htmlspecialchars(PostService::postPublicPath($p), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($p['title'], ENT_QUOTES, 'UTF-8') ?></a></li>
        <?php endforeach; ?>
      </ul>
    </section>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
