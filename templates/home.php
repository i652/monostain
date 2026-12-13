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
<div class="ms ms-home">
  <section class="ms-home-hero">
    <div class="ms-home-hero__text">
      <span class="ms-kicker"><?= __h('Экономическая настолка онлайн') ?></span>
      <h1 class="ms-home-hero__title"><?= __h('Скупай улицы.') ?><br><span class="ms-marker"><?= __h('Выбирай путь.') ?></span></h1>
      <p class="ms-home-hero__lead"><?= __h('Стройте дома и отели, торгуйтесь с соперниками и решайте на перекрёстках, куда свернуть: короче или выгоднее.') ?></p>
      <div class="ms-home-hero__cta">
        <a class="ms-btn ms-btn--amber ms-btn--xl" href="<?= $playHref ?>"><?= \Stain\Util\Icon::svg('ui-dice') ?><?= __h('Играть бесплатно') ?></a>
        <a class="ms-btn ms-btn--soft ms-btn--xl" href="#how"><?= __h('Как играть') ?></a>
      </div>
      <ul class="ms-home-hero__facts">
        <li><b>1–8</b> <?= __h('игроков') ?></li>
        <li><b>8</b> <?= __h('версий правил') ?></li>
        <li><b><?= __h('Боты') ?></b> <?= __h('займут свободные места') ?></li>
      </ul>
    </div>
    <div class="ms-home-hero__art" aria-hidden="true">
      <img class="ms-home-hero__card ms-home-hero__card--1" src="/assets/boards/world.svg" alt="" width="900" height="900">
      <img class="ms-home-hero__card ms-home-hero__card--2" src="/assets/boards/space.svg" alt="" width="900" height="900">
      <img class="ms-home-hero__card ms-home-hero__card--3" src="/assets/boards/resort.svg" alt="" width="900" height="900">
      <img class="ms-mascot ms-home-hero__bear" src="/assets/mascot/mishka-roll.svg" alt="" width="260" height="280">
      <span class="ms-die ms-die--float ms-die--float-1">5</span>
      <span class="ms-die ms-die--float ms-die--float-2 ms-die--plus">3</span>
    </div>
  </section>

  <section class="ms-home__section" aria-labelledby="ms-promos-title">
    <div class="ms-section-head">
      <h2 class="ms-section-title" id="ms-promos-title"><?= __h('Восемь миров на выбор') ?></h2>
      <p class="ms-section-lead"><?= __h('У каждого поля свои названия клеток, карточки и настроение. Правила те же — меняется приключение.') ?></p>
    </div>
    <div class="ms-promos">
      <a class="ms-promo ms-promo--space ms-promo--wide" href="<?= $playHref ?>">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Новое поле') ?></span>
          <span class="ms-promo__title"><?= __h('Космос') ?></span>
          <span class="ms-promo__text"><?= __h('Скупайте планеты, стройте станции и не попадите на перезагрузку.') ?></span>
          <span class="ms-promo__go"><?= __h('Полетели') ?> →</span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/space.svg" alt="" loading="lazy" width="900" height="900">
      </a>
      <a class="ms-promo ms-promo--resort" href="<?= $playHref ?>">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Поле') ?></span>
          <span class="ms-promo__title"><?= __h('Курорт') ?></span>
          <span class="ms-promo__text"><?= __h('Пляжи, отели и экскурсии.') ?></span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/resort.svg" alt="" loading="lazy" width="900" height="900">
      </a>
      <a class="ms-promo ms-promo--kingdom" href="<?= $playHref ?>">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Поле') ?></span>
          <span class="ms-promo__title"><?= __h('Королевство') ?></span>
          <span class="ms-promo__text"><?= __h('Замки, мельницы и ярмарки.') ?></span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/kingdom.svg" alt="" loading="lazy" width="900" height="900">
      </a>
      <a class="ms-promo ms-promo--world" href="<?= $playHref ?>">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Поле') ?></span>
          <span class="ms-promo__title"><?= __h('Города мира') ?></span>
          <span class="ms-promo__text"><?= __h('От Каира до Токио.') ?></span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/world.svg" alt="" loading="lazy" width="900" height="900">
      </a>
      <a class="ms-promo ms-promo--ocean" href="<?= $playHref ?>">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Поле') ?></span>
          <span class="ms-promo__title"><?= __h('Подводный мир') ?></span>
          <span class="ms-promo__text"><?= __h('Рифы, затонувшие корабли и жемчуг.') ?></span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/ocean.svg" alt="" loading="lazy" width="900" height="900">
      </a>
      <a class="ms-promo ms-promo--neon ms-promo--wide ms-promo--full" href="/tournaments">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Соревнования') ?></span>
          <span class="ms-promo__title"><?= __h('Турниры и рейтинг') ?></span>
          <span class="ms-promo__text"><?= __h('Сезоны, лиги и сетка на выбывание. Поднимитесь в таблице и заберите награды сезона.') ?></span>
          <span class="ms-promo__go"><?= __h('К турнирам') ?> →</span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/neon.svg" alt="" loading="lazy" width="900" height="900">
      </a>
    </div>
  </section>

  <section class="ms-home__section" aria-labelledby="ms-why-title">
    <div class="ms-section-head">
      <h2 class="ms-section-title" id="ms-why-title"><?= __h('Почему здесь интересно') ?></h2>
    </div>
    <div class="ms-features">
      <div class="ms-feature ms-feature--indigo">
        <span class="ms-feature__icon"><?= \Stain\Util\Icon::svg('cell-fork') ?></span>
        <h3 class="ms-feature__title"><?= __h('Перекрёстки на поле') ?></h3>
        <p><?= __h('Не только круг: на развилках вы видите оба маршрута и куда попадёте, и выбираете путь в один клик.') ?></p>
      </div>
      <div class="ms-feature ms-feature--amber">
        <span class="ms-feature__icon"><?= \Stain\Util\Icon::svg('ui-friends') ?></span>
        <h3 class="ms-feature__title"><?= __h('От 1 до 8 игроков') ?></h3>
        <p><?= __h('Позовите друзей ссылкой, а свободные места займут боты трёх уровней. Партию можно ограничить по времени.') ?></p>
      </div>
      <div class="ms-feature ms-feature--teal">
        <span class="ms-feature__icon"><?= \Stain\Util\Icon::svg('ui-trade') ?></span>
        <h3 class="ms-feature__title"><?= __h('Сделки и аукционы') ?></h3>
        <p><?= __h('Меняйтесь улицами, торгуйтесь за пустые клетки и собирайте группы, чтобы строить отели.') ?></p>
      </div>
      <div class="ms-feature ms-feature--ok">
        <span class="ms-feature__icon"><?= \Stain\Util\Icon::svg('ui-verify') ?></span>
        <h3 class="ms-feature__title"><?= __h('Честные кубики') ?></h3>
        <p><?= __h('После партии любой может проверить, что броски не подкручены. Магазин только с оформлением — без преимуществ в игре.') ?></p>
      </div>
    </div>
  </section>

  <section class="ms-home__section" aria-labelledby="ms-modes-title">
    <div class="ms-section-head">
      <h2 class="ms-section-title" id="ms-modes-title"><?= __h('Восемь версий правил') ?></h2>
      <p class="ms-section-lead"><?= __h('Классика с домами и отелями или что-то острее — выберите при создании стола.') ?></p>
    </div>
    <ul class="ms-modes-show">
      <?php foreach (\Stain\Game\Engine::MODES as $code => $m): ?>
      <li class="ms-modes-show__item">
        <?= \Stain\Util\Icon::svg('ill-mode-' . $code, 'ms-modes-show__art') ?>
        <span class="ms-modes-show__title"><?= __h($m['title']) ?></span>
      </li>
      <?php endforeach; ?>
    </ul>
  </section>

  <section class="ms-home__section" id="how" aria-labelledby="ms-how-title">
    <div class="ms-section-head">
      <h2 class="ms-section-title" id="ms-how-title"><?= __h('Как начать') ?></h2>
    </div>
    <ol class="ms-steps">
      <li class="ms-step">
        <span class="ms-step__num">1</span>
        <h3 class="ms-step__title"><?= __h('Войдите') ?></h3>
        <p><?= __h('Почта и пароль, или VK ID и Яндекс ID, если они подключены.') ?></p>
      </li>
      <li class="ms-step">
        <span class="ms-step__num">2</span>
        <h3 class="ms-step__title"><?= __h('Нажмите «Быстрая игра»') ?></h3>
        <p><?= __h('Свободный стол или новая партия с ботами — за пару секунд.') ?></p>
      </li>
      <li class="ms-step">
        <span class="ms-step__num">3</span>
        <h3 class="ms-step__title"><?= __h('Играйте с подсказками') ?></h3>
        <p><?= __h('Первые партии подсказывают, что делать на каждом шаге и выгодна ли покупка.') ?></p>
      </li>
    </ol>
  </section>

  <section class="ms-cta">
    <img class="ms-mascot ms-cta__bear" src="/assets/mascot/mishka-win.svg" alt="" width="220" height="240" loading="lazy">
    <div class="ms-cta__text">
      <h2 class="ms-cta__title"><?= __h('Первая партия — через минуту') ?></h2>
      <p><?= __h('Мишка уже расставил фишки. Боты подождут, пока вы разберётесь.') ?></p>
    </div>
    <a class="ms-btn ms-btn--amber ms-btn--xl" href="<?= $playHref ?>"><?= __h('Играть бесплатно') ?></a>
  </section>
</div>

<?php if ($posts !== []): ?>
<h2 class="ms-section-title ms-home__news"><?= __h('Новости') ?></h2>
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
