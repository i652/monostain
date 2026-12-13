<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/profile';
$error = isset($_GET['error']) ? (string) $_GET['error'] : '';
$notice = isset($_GET['notice']) ? (string) $_GET['notice'] : '';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/signal-settings.js', '/assets/invite.js'];
$gs = $gameStats ?? null;
$statusRu = ['waiting' => __('ждёт игроков'), 'active' => __('идёт'), 'finished' => __('завершена'), 'cancelled' => __('отменена')];
ob_start();
?>
<?php if ($gs !== null): ?>
<section class="ms ms-page">
  <?php $hero = ['theme' => 'world', 'chip' => 'Профиль', 'title' => (string) ($user['nickname'] ?? ''), 'raw_title' => true, 'lead' => 'Ваша статистика, приглашения друзей и настройки.', 'actions' => '<a class="ms-btn ms-btn--xl ms-btn--amber" href="/game/new">' . __h('Играть') . '</a>', 'mascot' => 'mishka-hello']; require __DIR__ . '/partials/page_hero.php'; ?>
  <div class="ms-stats">
    <a class="ms-card ms-stat ms-league-edge ms-league--<?= htmlspecialchars((string) $gs['league']['code'], ENT_QUOTES, 'UTF-8') ?>" href="/rating" style="text-decoration:none;color:inherit"><span class="ms-stat__v"><?= (int) $gs['rating'] ?></span><span class="muted small"><?= __h('рейтинг ·') ?> <?= __h((string) $gs['league']['title']) ?></span></a>
    <div class="ms-card ms-stat"><span class="ms-stat__v"><?= (int) $gs['played'] ?></span><span class="muted small"><?= __h('партий сыграно') ?></span></div>
    <div class="ms-card ms-stat"><span class="ms-stat__v"><?= (int) $gs['wins'] ?></span><span class="muted small"><?= __h('побед (') ?><?= (int) $gs['win_rate'] ?>%)</span></div>
    <div class="ms-card ms-stat"><span class="ms-stat__v"><?= number_format((int) $gs['best_cash'], 0, '', ' ') ?></span><span class="muted small"><?= __h('лучший банк победы') ?></span></div>
  </div>
  <?php $cp = $clubProgress ?? null; if ($cp !== null && !$cp['in_club']): ?>
  <div class="ms-card ms-club-nudge">
    <img class="ms-mascot" src="/assets/mascot/<?= $cp['left'] > 0 && !$cp['plus'] ? 'mishka-think' : 'mishka-hello' ?>.svg" alt="" width="72" height="78">
    <div class="ms-club-nudge__body">
      <?php if ($cp['left'] > 0 && !$cp['plus']): ?>
        <b><?= __h('Ещё {n} {w} — и клуб ваш', ['n' => $cp['left'], 'w' => \Stain\I18n::plural($cp['left'], __('партия'), __('партии'), __('партий'))]) ?></b>
        <div class="ms-club-progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?= $cp['need'] ?>" aria-valuenow="<?= $cp['played'] ?>"><span style="width:<?= $cp['need'] > 0 ? (int) round(min($cp['played'], $cp['need']) * 100 / $cp['need']) : 100 ?>%"></span></div>
        <span class="muted small"><?= __h('Сыграно {a} из {b}', ['a' => $cp['played'], 'b' => $cp['need']]) ?> · <?= __h('свой клуб открывается после {need} партий', ['need' => $cp['need']]) ?></span>
      <?php else: ?>
        <b><?= __h('Можно создать свой клуб') ?></b>
        <span class="muted small"><?= __h('Соберите компанию до {n} человек и пригласите друзей по ссылке.', ['n' => \Stain\Services\ClubService::MAX_MEMBERS]) ?></span>
      <?php endif; ?>
    </div>
    <a class="ms-btn <?= $cp['left'] > 0 && !$cp['plus'] ? '' : 'ms-btn--amber' ?>" href="/clubs"><?= __h('Клубы') ?></a>
  </div>
  <?php endif; ?>
  <p class="muted small"><?= __h('Рейтинг меняется только в') ?> <a href="/rating"><?= __h('рейтинговых партиях') ?></a><?= __h(': соперников подбирает очередь, ботов нет. Обычные столы и игры с друзьями — без очков. Правила общения, жалобы и журнал наказаний — на странице') ?> <a href="/moderation"><?= __h('«Модерация»') ?></a><?= __h('. Онлайн-партий:') ?> <?= (int) $gs['played_online'] ?>.</p>
  <?php if (!empty($invite)): ?>
  <div class="ms-card ms-invite">
    <h3 style="margin:0"><?= __h('Пригласить друга') ?></h3>
    <p class="small muted" style="margin:0"><?= __h('Когда друг зарегистрируется по ссылке и доиграет') ?> <?= (int) $invite['games'] ?> <?= __h('партии (от') ?> <?= (int) $invite['rounds'] ?> <?= __h('кругов), вы оба получите') ?> <?= (int) $invite['xp'] ?> <?= __h('опыта сезона и рамку «Друг».') ?></p>
    <div class="ms-invite__row">
      <input type="text" readonly value="<?= htmlspecialchars((string) $invite['url'], ENT_QUOTES, 'UTF-8') ?>" id="ms-invite-url" aria-label="<?= __h('Ваша ссылка') ?>">
      <button type="button" class="ms-btn ms-btn--primary" id="ms-invite-copy"><?= __h('Копировать') ?></button>
    </div>
    <?php $shareUrl = (string) $invite['url']; $shareText = __('Сыграем в Моностейн?'); require __DIR__ . '/partials/share_links.php'; ?>
    <p class="small" style="margin:0"><?= __h('Пришло по ссылке:') ?> <b><?= (int) $invite['invited'] ?></b> <?= __h('· доиграли и получили награду:') ?> <b><?= (int) $invite['rewarded'] ?></b></p>
  </div>
  <?php endif; ?>
  <?php if (!empty($achievements)): $gotA = count(array_filter($achievements, static fn($a) => $a['at'] !== null)); ?>
  <div class="ms-card ms-ach">
    <h3 style="margin-bottom:8px"><?= __h('Достижения') ?> <span class="muted small"><?= $gotA ?> <?= __h('из') ?> <?= count($achievements) ?></span></h3>
    <ul class="ms-ach__grid">
      <?php foreach ($achievements as $a): ?>
        <li class="ms-ach__item<?= $a['at'] === null ? ' is-locked' : '' ?>" title="<?= __h($a['desc']) ?>">
          <span class="ms-ach__icon"><?= \Stain\Util\Icon::svg('ach-' . $a['code']) ?></span>
          <span><b><?= __h($a['title']) ?></b>
            <span class="small muted" style="display:block"><?= __h($a['desc']) ?> · +<?= (int) $a['xp'] ?> <?= __h('опыта') ?><?= $a['at'] !== null ? ' · ' . date('d.m.Y', (int) $a['at']) : '' ?></span></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>
  <div class="ms-form__row" style="align-items:start">
    <div class="ms-card">
      <h3 style="margin-bottom:8px"><?= __h('Последние партии') ?></h3>
      <?php if ($gs['recent'] === []): ?>
        <img class="ms-mascot ms-mascot--empty" src="/assets/mascot/mishka-empty.svg" alt="" width="96" height="105">
        <p class="muted small"><?= __h('Пока пусто —') ?> <a href="/game/new"><?= __h('сыграйте первую') ?></a>.</p>
      <?php endif; ?>
      <div class="ms-tables">
      <?php foreach ($gs['recent'] as $g): ?>
        <a class="ms-table-row" style="text-decoration:none;color:inherit;grid-template-columns:1fr auto" href="/game/<?= htmlspecialchars((string) $g['id'], ENT_QUOTES, 'UTF-8') ?>">
          <span><b><?= __h((string) ($g['board_template_name'] ?? 'Партия')) ?></b>
            <span class="small muted"> · <?= __h($statusRu[(string) $g['status']] ?? (string) $g['status']) ?></span></span>
          <?php if ((string) $g['status'] === 'finished'): ?>
            <?php $won = (int) ($g['winner_player_id'] ?? 0) === (int) ($g['my_player_id'] ?? -1); ?>
            <span class="ms-pill<?= $won ? ' ms-pill--amber' : '' ?>"><?= $won ? __h('победа') . ' · ' : '' ?><?= __h('банк') ?> <?= number_format((int) ($g['final_cash'] ?? 0), 0, '', ' ') ?></span>
          <?php else: ?>
            <span class="ms-pill ms-pill--indigo"><?= __h('открыть') ?></span>
          <?php endif; ?>
        </a>
      <?php endforeach; ?>
      </div>
    </div>
    <div class="ms-card">
      <h3 style="margin-bottom:8px"><?= __h('Лучшие игроки') ?></h3>
      <?php if ($gs['top'] === []): ?>
        <p class="muted small"><?= __h('Таблица появится после первых онлайн-партий.') ?></p>
      <?php endif; ?>
      <ol class="small" style="margin:0;padding-left:20px;display:flex;flex-direction:column;gap:4px">
      <?php foreach ($gs['top'] as $t): ?>
        <li<?= (int) $t['id'] === (int) ($user['id'] ?? 0) ? ' style="font-weight:700"' : '' ?>><?= htmlspecialchars((string) $t['nickname'], ENT_QUOTES, 'UTF-8') ?> — <?= (int) $t['rating'] ?></li>
      <?php endforeach; ?>
      </ol>
    </div>
  </div>
  <p class="small" style="margin-top:12px"><a href="/boards"><?= __h('Мои поля') ?></a> <?= __h('— свои поля с развилками (с «Моностейн+»).') ?></p>
  <div class="ms-card" style="margin-top:14px">
    <h3 style="margin-bottom:8px"><?= __h('Сигналы хода') ?></h3>
    <p class="small muted"><?= __h('Звук и мигающая вкладка, когда наступил ваш ход, пришла сделка или друг зовёт за стол. Настройки хранятся в этом браузере.') ?></p>
    <div class="ms-signal-box" id="ms-signal-settings"></div>
  </div>
  <div class="ms-card" style="margin-top:14px">
    <h3 style="margin-bottom:8px"><?= __h('Приложение на телефон') ?></h3>
    <p class="small muted"><?= __h('Моностейн ставится как приложение: иконка на экране, окно без адресной строки, быстрые ярлыки «Играть», «Рейтинг», «Друзья».') ?></p>
    <button type="button" class="ms-btn ms-btn--primary" data-pwa-install hidden><?= __h('Установить приложение') ?></button>
    <p class="small" data-pwa-ios hidden><?= __h('На iPhone: кнопка «Поделиться» → «На экран „Домой“».') ?></p>
    <p class="small" data-pwa-installed hidden><?= __h('Приложение уже установлено — вы в нём.') ?></p>
  </div>
</section>
<?php endif; ?>
<?php $oauthList = \Stain\Services\OAuthService::enabled(); ?>
<?php if ($oauthList !== []): ?>
<section class="ms ms-page ms-page--next">
  <div class="ms-card">
    <h3><?= __h('Быстрый вход') ?></h3>
    <p class="small muted"><?= __h('Привяжите аккаунт, чтобы входить в один клик без пароля.') ?></p>
    <div class="ms-action__row">
      <?php foreach ($oauthList as $op): ?>
        <?php if (in_array($op['code'], $linkedProviders ?? [], true)): ?>
          <span class="ms-pill ms-pill--indigo"><?= __h('{name} привязан', ['name' => $op['title']]) ?> ✓</span>
        <?php else: ?>
          <a class="ms-btn ms-btn--sm" href="/auth/oauth/<?= $op['code'] ?>?link=1"><?= __h('Привязать {name}', ['name' => $op['title']]) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>
<section class="ms ms-page ms-page--next">
  <div class="ms-card ms-settings">
    <h3><?= __h('Настройки профиля') ?></h3>
    <?php if ($error !== ''): ?>
      <p class="form-error"><?= __h($error) ?></p>
    <?php endif; ?>
    <?php if ($notice !== ''): ?>
      <p class="form-ok"><?= __h($notice) ?></p>
    <?php endif; ?>
    <form method="post" action="/profile" class="quick-form panel-form ms-settings__form">
      <label for="profile_nickname"><?= __h('Никнейм') ?></label>
      <input id="profile_nickname" type="text" name="nickname" required maxlength="32" value="<?= htmlspecialchars((string) ($user['nickname'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      <label for="profile_email">Email</label>
      <input id="profile_email" type="email" name="email" required value="<?= htmlspecialchars((string) ($user['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      <span class="ms-settings__actions"><button class="ms-btn ms-btn--primary" type="submit"><?= __h('Сохранить профиль') ?></button>
      <a class="ms-btn" href="#pwd-profile"><?= __h('Сменить пароль') ?></a></span>
    </form>
  </div>
</section>

<div id="pwd-profile" class="pwd-overlay" role="dialog" aria-modal="true" aria-labelledby="pwd-profile-title">
  <a href="#" class="pwd-overlay__backdrop" aria-label="<?= __h('Закрыть') ?>"></a>
  <div class="pwd-popup">
    <a href="#" class="pwd-popup__close" aria-label="<?= __h('Закрыть') ?>">
      <svg viewBox="0 0 24 24" width="20" height="20" focusable="false" aria-hidden="true">
        <path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round"/>
      </svg>
    </a>
    <h2 id="pwd-profile-title" class="pwd-popup__title"><?= __h('Смена пароля') ?></h2>
    <p class="meta"><?= htmlspecialchars((string) ($user['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
    <form method="post" action="/profile/password" class="quick-form">
      <input class="password-inline" type="password" name="password" placeholder="<?= __h('Новый пароль') ?>" minlength="8" required autocomplete="new-password">
      <input class="password-inline" type="password" name="password_confirm" placeholder="<?= __h('Подтверждение пароля') ?>" minlength="8" required autocomplete="new-password">
      <button class="btn btn-outline" type="submit"><?= __h('Сохранить пароль') ?></button>
    </form>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
