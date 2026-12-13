<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/rating';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/rating.js'];
$rd = $ratingData;
$me = $rd['me'];
$h = static fn($v): string => htmlspecialchars(__((string) $v), ENT_QUOTES, 'UTF-8');
ob_start();
?>
<div class="ms" id="ms-rating-root">
  <div class="ms-shop">
    <?php $hero = ['theme' => 'kingdom', 'chip' => 'Сообщество', 'title' => 'Рейтинг', 'lead' => 'Очки дают только рейтинговые партии: соперники подбираются по силе, ботов нет.', 'mascot' => 'mishka-win']; require __DIR__ . '/partials/page_hero.php'; ?>

    <div class="ms-rating-top">
      <div class="ms-card ms-league ms-league--<?= $h($me['league']['code']) ?>">
        <span class="ms-league__badge" aria-hidden="true"></span>
        <div class="ms-league__body">
          <div class="small muted"><?= __h('Ваша лига') ?></div>
          <div class="ms-league__title"><?= $h($me['league']['title']) ?></div>
          <div class="small"><b><?= (int) $me['rating'] ?></b> <?= __h('очков ·') ?> <?= (int) $me['place'] ?><?= __h('-е место') ?></div>
          <?php if ($me['league']['next'] !== null): ?>
            <div class="ms-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) $me['league']['progress'] ?>"><span style="width:<?= (int) $me['league']['progress'] ?>%"></span></div>
            <div class="small muted"><?= __h('До лиги «{league}» — {n} очков', ['league' => (string) $me['league']['next_title'], 'n' => (int) $me['league']['next'] - (int) $me['rating']]) ?></div>
          <?php else: ?>
            <div class="small muted"><?= __h('Высшая лига') ?></div>
          <?php endif; ?>
        </div>
      </div>

      <form class="ms-card ms-form ms-match" id="ms-match" autocomplete="off">
        <h2><?= __h('Рейтинговая игра') ?></h2>
        <div class="ms-match__modes">
          <?php foreach ($rd['modes'] as $code => $title): ?>
            <label class="ms-mode">
              <input type="radio" name="mode" value="<?= $h($code) ?>"<?= $code === 'classic' ? ' checked' : '' ?>>
              <span class="ms-mode__title"><?= $h($title) ?></span>
              <span class="ms-mode__desc small muted"><?= __h($code === 'blitz' ? 'До 30 минут, короткие партии' : 'До 60 минут, дома и отели') ?>
                <?= __h('· ищут:') ?> <b data-count="<?= $h($code) ?>"><?= (int) ($rd['searching'][$code] ?? 0) ?></b></span>
            </label>
          <?php endforeach; ?>
        </div>
        <p class="small muted"><?= __h('Подбираем 2–4 соперников близкого рейтинга. Чем дольше поиск, тем шире разброс; через 20 секунд можно начать втроём, через 40 — вдвоём.') ?></p>
        <button type="submit" class="ms-btn ms-btn--amber ms-btn--big" id="ms-match-go"><?= __h('Найти соперников') ?></button>
        <div class="ms-match__status" id="ms-match-status" role="status" hidden></div>
      </form>
    </div>

    <div class="ms-rating-cols">
      <div class="ms-card">
        <h3 style="margin-bottom:8px"><?= __h('Лидеры недели') ?> <span class="small muted"><?= __h('с') ?> <?= $h($rd['week_since']) ?></span></h3>
        <?php if ($rd['week'] === []): ?>
          <p class="muted small"><?= __h('На этой неделе рейтинговых побед ещё нет. Будьте первым.') ?></p>
        <?php else: ?>
          <ol class="ms-leaders">
            <?php foreach ($rd['week'] as $r): ?>
              <li class="<?= $r['id'] === $me['id'] ? 'is-me' : '' ?>">
                <span class="ms-league-dot ms-league--<?= $h($r['league_code']) ?>" title="<?= $h($r['league']) ?>"></span>
                <span class="ms-leaders__name"><?= $h($r['nickname']) ?></span>
                <span class="ms-pill ms-pill--amber">+<?= (int) $r['gain'] ?></span>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
      </div>
      <div class="ms-card">
        <h3 style="margin-bottom:8px"><?= __h('Лучшие за всё время') ?></h3>
        <?php if ($rd['top'] === []): ?>
          <p class="muted small"><?= __h('Таблица заполнится после первых рейтинговых партий.') ?></p>
        <?php else: ?>
          <ol class="ms-leaders">
            <?php foreach ($rd['top'] as $r): ?>
              <li class="<?= $r['id'] === $me['id'] ? 'is-me' : '' ?>">
                <span class="ms-league-dot ms-league--<?= $h($r['league_code']) ?>" title="<?= $h($r['league']) ?>"></span>
                <span class="ms-leaders__name"><?= $h($r['nickname']) ?></span>
                <span class="small muted"><?= $h($r['league']) ?></span>
                <b><?= (int) $r['rating'] ?></b>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
      </div>
      <div class="ms-card">
        <h3 style="margin-bottom:8px"><?= __h('Лиги') ?></h3>
        <ul class="ms-leaders">
          <?php foreach ($rd['leagues'] as $l): ?>
            <li class="<?= $l['code'] === $me['league']['code'] ? 'is-me' : '' ?>">
              <span class="ms-league-dot ms-league--<?= $h($l['code']) ?>"></span>
              <span class="ms-leaders__name"><?= $h($l['title']) ?></span>
              <span class="small muted"><?= __h('от') ?> <?= (int) $l['min'] ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
        <p class="small muted"><?= __h('Победа над сильным даёт больше очков, поражение от слабого стоит дороже (Эло, K=32).') ?></p>
      </div>
    </div>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
