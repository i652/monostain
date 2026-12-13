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
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Unbounded:wght@500;700;800&display=swap">
  <link rel="stylesheet" href="<?= \Stain\Util\Asset::url('/assets/tokens.css') ?>">
  <link rel="stylesheet" href="<?= \Stain\Util\Asset::url('/assets/style.css') ?>">
  <link rel="stylesheet" href="<?= \Stain\Util\Asset::url('/assets/site.css') ?>">
  <?php foreach (($pageStyles ?? []) as $href): ?>
  <link rel="stylesheet" href="<?= htmlspecialchars(\Stain\Util\Asset::url((string) $href), ENT_QUOTES, 'UTF-8') ?>">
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
  <?php require __DIR__ . '/partials/site_header.php'; ?>
  <main class="container site-main">
    <?= $content ?? '' ?>
  </main>
  <?php require __DIR__ . '/partials/site_footer.php'; ?>
  <script src="/assets/ui-dialog.js"></script>
  <?php if (($viewer ?? null) === null): ?>
  <script src="/assets/auth-register.js" defer></script>
  <?php endif; ?>
  <script src="/assets/load-more.js"></script>
  <script src="/assets/editor.js"></script>
  <script src="/assets/draft-post.js"></script>
  <script src="/assets/auth-popup.js"></script>
  <script src="/assets/theme.js"></script>
  <script src="<?= \Stain\Util\Asset::url('/assets/site-nav.js') ?>" defer></script>
  <script src="/assets/pwa.js" defer></script>
  <?php if (($viewer ?? null) !== null): ?>
  <script src="/assets/turn-signal.js" defer></script>
  <script src="/assets/push.js" defer></script>
  <?php endif; ?>
  <?php if (($viewer ?? null) !== null && !in_array(($bodyClass ?? ''), ['is-game', 'is-editor'], true)): ?>
  <script src="/assets/active-game.js" defer></script>
  <?php endif; ?>
  <?php foreach (($pageScripts ?? []) as $src): ?>
  <script src="<?= htmlspecialchars(\Stain\Util\Asset::url((string) $src), ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <?php endforeach; ?>
</body>
</html>
