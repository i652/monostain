<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/';
$viewer = $viewer ?? null;
$hasMore = $hasMore ?? false;
$formatDate = static function (?string $raw): string {
    if ($raw === null || $raw === '') {
        return '';
    }
    $dt = new DateTimeImmutable($raw);
    return $dt->format('d.m.Y \в H:i');
};
$pageStyles = ['/assets/game.css'];
$playHref = $viewer !== null ? '/game/new' : '#auth-popup';
ob_start();
?>
<div class="ms ms-landing">
  <section class="ms-hero ms-landing__hero">
    <img class="ms-mascot ms-mascot--hero" src="/assets/mascot/tepa-hello.svg" alt="<?= __h('Медвежонок Тёпа машет лапой') ?>" width="190" height="207">
    <div>
      <h1><?= __h('Моностейн — экономическая игра онлайн') ?></h1>
      <p><?= __h('Покупайте улицы, стройте дома и отели, договаривайтесь с соперниками. А на перекрёстках выбирайте путь сами: короткий или выгодный.') ?></p>
    </div>
    <div class="ms-action__row">
      <a class="ms-btn ms-btn--amber ms-btn--big" href="<?= $playHref ?>"><?= __h('Играть бесплатно') ?></a>
      <?php if ($viewer !== null): ?>
        <a class="ms-btn ms-btn--ghost ms-btn--big" href="/rating"><?= __h('Рейтинговая') ?></a>
      <?php endif; ?>
    </div>
  </section>

  <section class="ms-landing__grid" aria-label="<?= __h('Чем хороша игра') ?>">
    <div class="ms-card ms-landing__item">
      <span class="ms-landing__icon" aria-hidden="true">⑂</span>
      <h2><?= __h('Перекрёстки на поле') ?></h2>
      <p><?= __h('Не только круг: на развилках вы видите оба маршрута и куда попадёте, и выбираете путь в один клик.') ?></p>
    </div>
    <div class="ms-card ms-landing__item">
      <span class="ms-landing__icon" aria-hidden="true">👥</span>
      <h2><?= __h('От 1 до 8 игроков') ?></h2>
      <p><?= __h('Позовите друзей ссылкой, а свободные места займут боты трёх уровней. Партию можно ограничить по времени.') ?></p>
    </div>
    <div class="ms-card ms-landing__item">
      <span class="ms-landing__icon" aria-hidden="true">⚖</span>
      <h2><?= __h('Восемь версий правил') ?></h2>
      <p><?= __h('Классика с домами и отелями, блиц, рантье, команды 2×2, кредиты, торги — выберите при создании стола.') ?></p>
    </div>
    <div class="ms-card ms-landing__item">
      <span class="ms-landing__icon" aria-hidden="true">🎲</span>
      <h2><?= __h('Честные кубики') ?></h2>
      <p><?= __h('После партии любой может проверить, что броски не подкручены. Магазин только с оформлением — без преимуществ в игре.') ?></p>
    </div>
  </section>

  <section class="ms-card ms-landing__steps">
    <h2><?= __h('Как начать') ?></h2>
    <ol>
      <li><?= __h('Зарегистрируйтесь — почта и пароль, или VK ID и Яндекс ID, если они подключены.') ?></li>
      <li><?= __h('Нажмите «Быстрая игра»: свободный стол или новая партия с ботами за пару секунд.') ?></li>
      <li><?= __h('Первые партии идут с подсказками: что делать на каждом шаге и выгодна ли покупка.') ?></li>
    </ol>
  </section>
</div>

<?php if ($posts !== []): ?>
<h2 class="ms-landing__news"><?= __h('Новости') ?></h2>
<?php endif; ?>
<section class="post-list" id="post-list" data-category-slug="">
  <?php foreach ($posts as $idx => $item): ?>
    <?php
    $mod = (int) $idx % 3;
    $cardClass = $mod === 0 ? 'post-card post-card--wide' : 'post-card post-card--narrow';
    $catSlug = (string) ($item['category_slug'] ?? 'news');
    $href = '/' . htmlspecialchars($catSlug, ENT_QUOTES, 'UTF-8') . '/' . htmlspecialchars($item['slug'], ENT_QUOTES, 'UTF-8');
    ?>
    <article class="<?= htmlspecialchars($cardClass, ENT_QUOTES, 'UTF-8') ?>" data-post-id="<?= (int) $item['id'] ?>" data-post-slug="<?= htmlspecialchars($item['slug'], ENT_QUOTES, 'UTF-8') ?>" data-category-slug="<?= htmlspecialchars($catSlug, ENT_QUOTES, 'UTF-8') ?>">
      <div class="post-card-head">
        <h2 class="post-title"><a class="post-link" href="<?= $href ?>"><?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?></a></h2>
        <?php if (($viewer['role'] ?? '') === 'admin'): ?>
          <a class="btn btn-outline btn-edit" href="/panel/posts/<?= (int) $item['id'] ?>/edit">Редактировать</a>
        <?php endif; ?>
      </div>
      <div class="post-preview"><?= $item['preview_text'] ?? '' ?></div>
      <div class="post-card-foot">
        <small class="date-pill"><?= htmlspecialchars($formatDate((string) ($item['published_at'] ?? '')), ENT_QUOTES, 'UTF-8') ?></small>
        <a class="post-category-pill" href="/<?= htmlspecialchars($catSlug, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($item['category_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></a>
      </div>
    </article>
  <?php endforeach; ?>
</section>

<?php if ($hasMore): ?>
  <div class="section padding-top-bottom background-dark">
    <div class="container load-more-wrap">
      <button id="load-more" class="blog-nav" type="button" aria-controls="post-list" aria-busy="false">Загрузить ещё</button>
    </div>
  </div>
<?php endif; ?>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
