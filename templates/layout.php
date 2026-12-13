<?php declare(strict_types=1); $viewer = $viewer ?? null; ?>
<!doctype html>
<html lang="<?= \Stain\I18n::lang() ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars(__((string) ($title ?? 'Monostain')), ENT_QUOTES, 'UTF-8') ?></title>
  <meta name="description" content="<?= htmlspecialchars(__((string) ($description ?? 'Monostain CMS')), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="canonical" href="<?= htmlspecialchars(($canonical ?? ''), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  <link rel="manifest" href="/manifest.webmanifest">
  <link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png">
  <meta name="theme-color" content="#3B3FD8">
  <meta name="ms-sprite" content="<?= htmlspecialchars(\Stain\Util\Icon::spriteUrl(), ENT_QUOTES, 'UTF-8') ?>">
  <?php if (\Stain\Config::get('VAPID_PUBLIC_KEY', '') !== '' && \Stain\Config::get('VAPID_PRIVATE_PEM', '') !== ''): ?>
  <meta name="ms-push-key" content="<?= htmlspecialchars(\Stain\Config::get('VAPID_PUBLIC_KEY', ''), ENT_QUOTES, 'UTF-8') ?>">
  <?php endif; ?>
  <?php if (\Stain\Config::get('WS_ENABLED', '0') === '1'): ?>
  <meta name="ms-ws" content="<?= htmlspecialchars(\Stain\Config::get('WS_PUBLIC_URL', '/ws'), ENT_QUOTES, 'UTF-8') ?>">
  <?php endif; ?>
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="<?= __h('Моностейн') ?>">
  <script type="application/json" id="ms-i18n"><?= \Stain\I18n::clientJson() ?></script>
  <script src="/assets/i18n.js"></script>
  <link rel="stylesheet" href="/assets/tokens.css">
  <link rel="stylesheet" href="/assets/style.css">
  <?php foreach (($pageStyles ?? []) as $href): ?>
  <link rel="stylesheet" href="<?= htmlspecialchars((string) $href, ENT_QUOTES, 'UTF-8') ?>">
  <?php endforeach; ?>
  <?php
  $ogUrl = $ogUrl ?? ($canonical ?? '');
  $ogTitle = $ogTitle ?? ($title ?? '');
  $ogDescription = $ogDescription ?? ($description ?? '');
  $ogType = $ogType ?? 'website';
  if (($ogUrl ?? '') !== ''):
  ?>
  <meta property="og:url" content="<?= htmlspecialchars((string) $ogUrl, ENT_QUOTES, 'UTF-8') ?>">
  <meta property="og:type" content="<?= htmlspecialchars((string) $ogType, ENT_QUOTES, 'UTF-8') ?>">
  <meta property="og:title" content="<?= htmlspecialchars((string) $ogTitle, ENT_QUOTES, 'UTF-8') ?>">
  <meta property="og:description" content="<?= htmlspecialchars((string) $ogDescription, ENT_QUOTES, 'UTF-8') ?>">
  <meta property="og:site_name" content="<?= __h('Моностейн') ?>">
  <meta property="og:image" content="<?= htmlspecialchars(rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/assets/og.png', ENT_QUOTES, 'UTF-8') ?>">
  <meta property="og:image:width" content="1200">
  <meta property="og:image:height" content="630">
  <meta name="twitter:card" content="summary_large_image">
  <meta property="og:locale" content="<?= \Stain\I18n::lang() === 'en' ? 'en_US' : 'ru_RU' ?>">
  <?php endif; ?>
  <?php if (isset($jsonLd) && $jsonLd !== ''): ?>
  <script type="application/ld+json"><?= $jsonLd ?></script>
  <?php endif; ?>
</head>
<body class="<?= htmlspecialchars((string) ($bodyClass ?? ''), ENT_QUOTES, 'UTF-8') ?>">
  <?php if (($viewer ?? null) === null && !($hideAuthPopup ?? false)): ?>
    <div id="auth-popup" class="auth-overlay" role="dialog" aria-modal="true" aria-labelledby="auth-popup-title">
      <a href="#" class="auth-overlay__backdrop" aria-label="<?= __h('Закрыть окно авторизации') ?>"></a>
      <div class="auth-popup">
        <a class="auth-popup__close" href="#" aria-label="<?= __h('Закрыть') ?>">
          <svg class="auth-popup__close-icon" viewBox="0 0 24 24" width="22" height="22" focusable="false" aria-hidden="true">
            <path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round"/>
          </svg>
        </a>
        <h2 id="auth-popup-title" class="auth-popup__title"><?= __h('Авторизация') ?></h2>
        <div class="auth-popup__content">
          <section class="auth-wrap auth-wrap--modal">
            <?php $authFormUid = 'popup'; require __DIR__ . '/partials/auth_forms.php'; ?>
          </section>
        </div>
      </div>
    </div>
  <?php endif; ?>
  <header class="site-header">
    <a class="brand-wrap" href="/">
      <span class="brand">monostain</span>
      <span class="brand-subtitle"><?= __h('Игра в недвижимость') ?></span>
    </a>
    <nav class="top-nav" id="top-nav">
      <div class="top-nav-center">
        <?php if ($viewer !== null): ?>
          <a class="pill-link pill-link--nav" href="/game/new"><?= __h('Играть') ?></a>
          <a class="pill-link pill-link--nav" href="/game"><?= __h('Мои игры') ?></a>
          <a class="pill-link pill-link--nav" href="/watch"><?= __h('Смотреть') ?></a>
          <a class="pill-link pill-link--nav" href="/friends"><?= __h('Друзья') ?></a>
          <a class="pill-link pill-link--nav" href="/shop"><?= __h('Магазин') ?></a>
          <?php if (($viewer['role'] ?? '') === 'admin'): ?>
          <a class="pill-link pill-link--nav" href="/panel/game-boards"><?= __h('Поля') ?></a>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="top-nav-right">
        <?php if (in_array(($viewer['role'] ?? ''), ['admin', 'author'], true)): ?>
          <a class="pill-link pill-link--new-post" href="/panel/posts/new"><?= __h('+ Новый пост') ?></a>
          <a class="pill-link pill-link--nav" href="/profile"><?= __h('Профиль') ?></a>
        <?php elseif (($viewer['role'] ?? '') === 'player'): ?>
          <a class="pill-link pill-link--nav" href="/profile"><?= __h('Профиль') ?></a>
        <?php endif; ?>
        <?php if (($viewer['role'] ?? '') === 'admin'): ?>
          <a class="pill-link pill-link--nav" href="/panel/posts"><?= __h('Панель') ?></a>
        <?php endif; ?>
        <?php if ($viewer !== null): ?>
          <a class="pill-link pill-link--nav" href="/auth/logout"><?= __h('Выход') ?></a>
        <?php else: ?>
          <a class="pill-link pill-link--nav" href="#auth-popup"><?= __h('Вход') ?></a>
        <?php endif; ?>
      </div>
    </nav>
    <button class="burger-btn" id="burger-btn" aria-label="Menu" aria-expanded="false">
      <span></span><span></span><span></span>
    </button>
  </header>
  <main class="container">
    <?= $content ?? '' ?>
  </main>
  <footer class="footer">
    <div class="footer__addr">
      <h1 class="footer__logo"><a class="footer__logo-link" href="/">monostain</a></h1>
      <p class="footer__subtitle"><?= __h('Игра в недвижимость') ?></p>
      <div class="footer-controls">
        <div class="theme-toggle-wrap" role="group" aria-label="<?= __h('Режим темы') ?>">
          <button class="theme-toggle-btn" type="button" data-theme-mode="day" aria-label="<?= __h('Светлая тема') ?>" title="<?= __h('День') ?>">
            <svg viewBox="0 0 24 24" width="16" height="16" focusable="false" aria-hidden="true">
              <circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="1.8"/>
              <path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.2 2.2M16.9 16.9l2.2 2.2M19.1 4.9l-2.2 2.2M7.1 16.9l-2.2 2.2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
            </svg>
          </button>
          <button class="theme-toggle-btn" type="button" data-theme-mode="night" aria-label="<?= __h('Тёмная тема') ?>" title="<?= __h('Ночь') ?>">
            <svg viewBox="0 0 24 24" width="16" height="16" focusable="false" aria-hidden="true">
              <path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
            </svg>
          </button>
        </div>
        <?php $msLangBack = rawurlencode((string) ($_SERVER['REQUEST_URI'] ?? '/')); ?>
        <div class="theme-toggle-wrap lang-toggle" role="group" aria-label="<?= __h('Язык') ?>">
          <?php foreach (['ru' => 'RU', 'en' => 'EN'] as $code => $label): ?>
          <a class="theme-toggle-btn lang-toggle__btn<?= \Stain\I18n::lang() === $code ? ' is-active' : '' ?>" href="/lang/<?= $code ?>?back=<?= $msLangBack ?>" hreflang="<?= $code ?>" lang="<?= $code ?>"<?= \Stain\I18n::lang() === $code ? ' aria-current="true"' : '' ?>><?= $label ?></a>
          <?php endforeach; ?>
        </div>
        <a class="pill-link pill-link--feedback" href="/feedback"><?= __h('Напишите нам') ?></a>
      </div>
    </div>

    <ul class="footer__nav">
      <li class="nav__item">
        <h2 class="nav__title"><?= __h('Игра') ?></h2>
        <ul class="nav__ul">
          <li><a href="/game/new"><?= __h('Играть') ?></a></li>
          <li><a href="/rating"><?= __h('Рейтинг') ?></a></li>
          <li><a href="/tournaments"><?= __h('Турниры') ?></a></li>
          <li><a href="/clubs"><?= __h('Клубы') ?></a></li>
          <li><a href="/shop"><?= __h('Магазин') ?></a></li>
        </ul>
      </li>
      <li class="nav__item">
        <h2 class="nav__title"><?= __h('Информация') ?></h2>
        <ul class="nav__ul">
          <li><a href="/"><?= __h('Об игре') ?></a></li>
          <li><a href="/feedback"><?= __h('Напишите нам') ?></a></li>
          <li><a href="/site-map"><?= __h('Карта сайта') ?></a></li>
          <?php if (\Stain\Legal::enabled()): ?>
          <li><a href="/offer"><?= __h('Оферта') ?></a></li>
          <li><a href="/refunds"><?= __h('Возврат') ?></a></li>
          <li><a href="/privacy"><?= __h('Персональные данные') ?></a></li>
          <?php endif; ?>
        </ul>
      </li>
    </ul>

    <div class="legal">
      <p><?= __h('© 2026 Моностейн. Все права защищены.') ?></p>
      <?php if (\Stain\Legal::enabled()): ?><p class="footer__requisites"><?= htmlspecialchars(\Stain\Legal::requisites(), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
      <div class="legal__links">
        <span><?= __h('Сделано с') ?> <span class="heart" aria-hidden="true"><svg viewBox="0 0 24 24" width="14" height="14" focusable="false"><path d="M12 21s-6.7-4.35-9.2-7.73C.97 10.86 1.2 7.54 3.52 5.9a5.05 5.05 0 0 1 6.48.69L12 8.65l2-2.06a5.05 5.05 0 0 1 6.48-.69c2.32 1.64 2.55 4.96.72 7.37C18.7 16.65 12 21 12 21Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg></span> <?= __h('в России') ?></span>
      </div>
    </div>
  </footer>
  <script src="/assets/ui-dialog.js"></script>
  <?php if (($viewer ?? null) === null): ?>
  <script src="/assets/auth-register.js" defer></script>
  <?php endif; ?>
  <script src="/assets/load-more.js"></script>
  <script src="/assets/editor.js"></script>
  <script src="/assets/draft-post.js"></script>
  <script src="/assets/auth-popup.js"></script>
  <script src="/assets/theme.js"></script>
  <script src="/assets/pwa.js" defer></script>
  <?php if (($viewer ?? null) !== null): ?>
  <script src="/assets/turn-signal.js" defer></script>
  <script src="/assets/push.js" defer></script>
  <?php endif; ?>
  <?php if (($viewer ?? null) !== null && !in_array(($bodyClass ?? ''), ['is-game', 'is-editor'], true)): ?>
  <script src="/assets/active-game.js" defer></script>
  <?php endif; ?>
  <?php foreach (($pageScripts ?? []) as $src): ?>
  <script src="<?= htmlspecialchars((string) $src, ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <?php endforeach; ?>
</body>
</html>
