<?php
declare(strict_types=1);
/*
 * Шапка сайта. Главное — слева и крупно («Играть»), редкое — в выпадающих меню:
 * «Сообщество» (рейтинг, турниры, клубы, друзья), меню игрока и «Управление» для админа и автора.
 * Меню — <details>: работают без JS, site-nav.js только закрывает их по клику мимо и Esc.
 */
$viewer = $viewer ?? null;
$navPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$navRole = (string) ($viewer['role'] ?? '');
$navIs = static function (string ...$prefixes) use ($navPath): bool {
    foreach ($prefixes as $p) {
        if ($navPath === $p || ($p !== '/' && str_starts_with($navPath, rtrim($p, '/') . '/'))) {
            return true;
        }
    }
    return false;
};
$navCur = static fn (bool $on): string => $on ? ' is-current" aria-current="page' : '';
$navLink = static function (string $href, string $label, bool $on) use ($navCur): string {
    return '<a class="site-nav__link' . $navCur($on) . '" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . __h($label) . '</a>';
};
$menuLink = static function (string $href, string $label, string $hint = '') use ($navIs, $navCur): string {
    return '<a class="site-menu__item' . $navCur($navIs($href)) . '" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"><span>' . __h($label) . '</span>'
        . ($hint !== '' ? '<small>' . __h($hint) . '</small>' : '') . '</a>';
};
$chev = '<svg class="site-menu__chev" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
$nick = (string) ($viewer['nickname'] ?? '');
// Рамка профиля из магазина вокруг аватара. Ошибка БД не должна ломать шапку.
$frameStyle = '';
if (isset($viewer['sub'])) {
    try {
        $frameStyle = (new \Stain\Services\ShopService(new \Stain\Repositories\ShopRepository(\Stain\Database::pdo())))->frameStyle((int) $viewer['sub']);
    } catch (\Throwable) {
        $frameStyle = '';
    }
}
?>
<header class="site-header">
  <a class="site-brand" href="/" aria-label="<?= __h('Моностейн — на главную') ?>">
    <img class="site-brand__mark" src="/assets/mascot/mishka-avatar.svg" alt="" width="44" height="44">
    <span class="site-brand__name"><?= __h('Моностейн') ?></span>
  </a>
  <nav class="site-nav" id="top-nav" aria-label="<?= __h('Основное меню') ?>">
    <div class="site-nav__main">
      <?php if ($viewer !== null): ?>
        <a class="site-nav__play<?= $navCur($navIs('/game/new')) ?>" href="/game/new"><?= \Stain\Util\Icon::svg('ui-dice') ?><span><?= __h('Играть') ?></span></a>
        <?= $navLink('/game', 'Мои игры', $navPath === '/game' || $navPath === '/games') ?>
      <?php else: ?>
        <?= $navLink('/', 'Об игре', $navPath === '/') ?>
      <?php endif; ?>
      <?= $navLink('/watch', 'Смотреть', $navIs('/watch')) ?>
      <details class="site-menu">
        <summary class="site-nav__link<?= $navIs('/rating', '/tournaments', '/clubs', '/friends') ? ' is-current' : '' ?>"><span><?= __h('Сообщество') ?></span><?= $chev ?></summary>
        <div class="site-menu__list">
          <?= $menuLink('/rating', 'Рейтинг', 'Лиги и сезон') ?>
          <?= $menuLink('/tournaments', 'Турниры', 'Сетка и призы') ?>
          <?= $menuLink('/clubs', 'Клубы', 'Играйте командой') ?>
          <?php if ($viewer !== null): ?>
          <?= $menuLink('/friends', 'Друзья', 'Позвать в партию') ?>
          <?php endif; ?>
        </div>
      </details>
      <?php if ($viewer !== null): ?>
        <?= $navLink('/shop', 'Магазин', $navIs('/shop', '/trades')) ?>
      <?php endif; ?>
    </div>
    <div class="site-nav__side">
      <?php if ($navRole === 'admin' || $navRole === 'author'): ?>
      <details class="site-menu site-menu--end">
        <summary class="site-nav__link site-nav__link--admin<?= $navIs('/panel', '/moderation') ? ' is-current' : '' ?>"><?= \Stain\Util\Icon::svg('ui-settings') ?><span><?= __h('Управление') ?></span><?= $chev ?></summary>
        <div class="site-menu__list">
          <span class="site-menu__label"><?= __h('Контент') ?></span>
          <?= $menuLink('/panel/posts/new', '+ Новый пост') ?>
          <?php if ($navRole === 'admin'): ?>
          <?= $menuLink('/panel/posts', 'Посты и страницы') ?>
          <?= $menuLink('/panel/categories', 'Рубрики') ?>
          <?= $menuLink('/panel/media', 'Медиа') ?>
          <span class="site-menu__label"><?= __h('Игра') ?></span>
          <?= $menuLink('/panel/game-boards', 'Поля') ?>
          <?= $menuLink('/panel/games', 'Партии') ?>
          <?= $menuLink('/moderation', 'Модерация') ?>
          <span class="site-menu__label"><?= __h('Сервис') ?></span>
          <?= $menuLink('/panel/users', 'Пользователи') ?>
          <?= $menuLink('/panel/analytics', 'Аналитика') ?>
          <?= $menuLink('/panel/payments', 'Платежи') ?>
          <?= $menuLink('/panel/status', 'Состояние') ?>
          <?php endif; ?>
        </div>
      </details>
      <?php endif; ?>
      <?php if ($viewer !== null): ?>
      <details class="site-menu site-menu--end">
        <summary class="site-nav__link site-nav__user<?= $navIs('/profile', '/boards', '/game/invites') ? ' is-current' : '' ?>">
          <span class="site-nav__avatar<?= $frameStyle !== '' ? ' has-frame ms-frame--' . htmlspecialchars($frameStyle, ENT_QUOTES, 'UTF-8') : '' ?>" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($nick !== '' ? $nick : '?', 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
          <span class="site-nav__nick"><?= $nick !== '' ? htmlspecialchars($nick, ENT_QUOTES, 'UTF-8') : __h('Профиль') ?></span><?= $chev ?>
        </summary>
        <div class="site-menu__list">
          <?= $menuLink('/profile', 'Профиль', 'Статистика и достижения') ?>
          <?= $menuLink('/game/invites', 'Приглашения') ?>
          <?= $menuLink('/boards', 'Мои поля') ?>
          <?= $menuLink('/trades', 'Обмен предметами') ?>
          <a class="site-menu__item site-menu__item--quiet" href="/auth/logout"><span><?= __h('Выход') ?></span></a>
        </div>
      </details>
      <?php else: ?>
        <a class="site-nav__link" href="#auth-popup"><?= __h('Вход') ?></a>
        <a class="site-nav__play" href="#auth-popup"><span><?= __h('Играть бесплатно') ?></span></a>
      <?php endif; ?>
    </div>
  </nav>
  <button class="burger-btn" id="burger-btn" type="button" aria-label="<?= __h('Меню') ?>" aria-controls="top-nav" aria-expanded="false">
    <span></span><span></span><span></span>
  </button>
</header>
