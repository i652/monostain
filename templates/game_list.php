<?php
declare(strict_types=1);
/* «Мои игры»: текущие партии крупно (чей ход, соперники), ниже — итоги завершённых с графиком капитала. */
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/game';
$pageStyles = ['/assets/game.css'];
$live = $page['live'] ?? [];
$done = $page['done'] ?? [];
$stats = $page['stats'] ?? ['played' => 0, 'wins' => 0, 'win_rate' => 0, 'best_cash' => 0];
$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$money = static fn (int $n): string => number_format($n, 0, ',', ' ');
$formatDate = static function (string $raw): string {
    if ($raw === '') {
        return '';
    }
    try {
        $d = new DateTimeImmutable($raw);
    } catch (Throwable) {
        return '';
    }
    $now = new DateTimeImmutable('now');
    if (\Stain\I18n::lang() === 'en') {
        return $d->format($d->format('Y') === $now->format('Y') ? 'M j, H:i' : 'M j, Y');
    }
    $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    $s = (int) $d->format('j') . ' ' . $months[(int) $d->format('n')];
    return $d->format('Y') === $now->format('Y') ? $s . ', ' . $d->format('H:i') : $s . ' ' . $d->format('Y');
};
/** Аватары игроков: цвет фишки, первая буква, кольцо у того, кто ходит. */
$avatars = static function (array $players) use ($h): string {
    $out = '<ul class="ms-mg-players">';
    foreach ($players as $p) {
        $cls = 'ms-mg-player' . ($p['turn'] ? ' is-turn' : '') . ($p['out'] ? ' is-out' : '') . ($p['me'] ? ' is-me' : '');
        $title = $p['name'] . ($p['bot'] ? ' · ' . __('бот') : '') . ($p['me'] ? ' · ' . __('вы') : '');
        $out .= '<li class="' . $cls . '" style="--p: var(--ms-player-' . (($p['color'] % 8) + 1) . ')" title="' . $h($title) . '">'
            . '<span aria-hidden="true">' . $h(mb_strtoupper(mb_substr($p['name'], 0, 1))) . '</span><span class="sr-only">' . $h($title) . '</span></li>';
    }
    return $out . '</ul>';
};
/** Мини-график капитала по кругам. */
$curve = static function (array $pts): string {
    if (count($pts) < 2) {
        return '';
    }
    $w = 240; $hgt = 56; $max = max(1, max($pts)); $n = count($pts) - 1;
    $xy = [];
    foreach ($pts as $i => $v) {
        $xy[] = round($i * $w / $n, 1) . ',' . round($hgt - 4 - max(0, $v) * ($hgt - 8) / $max, 1);
    }
    $line = implode(' ', $xy);
    return '<svg class="ms-mg-curve" viewBox="0 0 ' . $w . ' ' . $hgt . '" preserveAspectRatio="none" aria-hidden="true">'
        . '<polygon class="ms-mg-curve__area" points="0,' . $hgt . ' ' . $line . ' ' . $w . ',' . $hgt . '"/>'
        . '<polyline class="ms-mg-curve__line" points="' . $line . '"/></svg>';
};
$art = static function (array $g) use ($h): string {
    if ($g['art'] !== null) {
        return '<img class="ms-mg-art" src="' . $h($g['art']) . '" alt="" loading="lazy" width="900" height="900">';
    }
    return \Stain\Util\Icon::svg('ill-mode-' . $g['mode'], 'ms-mg-art ms-mg-art--mode');
};
ob_start();
?>
<div class="ms ms-mg">
  <header class="ms-mg-head">
    <div>
      <h1 class="ms-mg-title"><?= __h('Мои игры') ?></h1>
      <p class="ms-section-lead"><?= __h('Текущие партии, ваши победы и как рос капитал.') ?></p>
    </div>
    <a class="ms-btn ms-btn--amber ms-btn--xl" href="/game/new"><?= \Stain\Util\Icon::svg('ui-dice') ?><?= __h('Новая партия') ?></a>
  </header>

  <?php if ($stats['played'] > 0): ?>
  <ul class="ms-mg-stats">
    <li><b><?= (int) $stats['played'] ?></b><span><?= __h('партий сыграно') ?></span></li>
    <li><b><?= (int) $stats['wins'] ?></b><span><?= __h('побед') ?></span></li>
    <li><b><?= (int) $stats['win_rate'] ?>%</b><span><?= __h('доля побед') ?></span></li>
    <li><b><?= $money((int) $stats['best_cash']) ?></b><span><?= __h('лучший капитал') ?></span></li>
  </ul>
  <?php endif; ?>

  <?php if ($live === [] && $done === []): ?>
  <section class="ms-mg-empty">
    <img class="ms-mascot" src="/assets/mascot/mishka-roll.svg" alt="" width="200" height="216">
    <div>
      <h2 class="ms-section-title"><?= __h('Пока ни одной партии') ?></h2>
      <p class="ms-section-lead"><?= __h('Мишка уже бросает кубики. Быстрая игра найдёт стол за пару секунд, а свободные места займут боты.') ?></p>
      <a class="ms-btn ms-btn--amber ms-btn--xl" href="/game/new"><?= __h('Сыграть первую партию') ?></a>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($live !== []): ?>
  <section aria-labelledby="ms-mg-live">
    <h2 class="ms-mg-section" id="ms-mg-live"><?= __h('Сейчас за столом') ?> <span class="ms-pill ms-pill--indigo"><?= count($live) ?></span></h2>
    <div class="ms-mg-live">
      <?php foreach ($live as $g): $href = '/game/' . $h($g['id']); ?>
      <article class="ms-mg-card<?= $g['my_turn'] ? ' is-my-turn' : '' ?>">
        <a class="ms-mg-card__media" href="<?= $href ?>" tabindex="-1" aria-hidden="true"><?= $art($g) ?></a>
        <div class="ms-mg-card__body">
          <?php if ($g['status'] === 'waiting'): ?>
            <span class="ms-pill"><?= __h('Ждём игроков') ?> · <?= (int) $g['count'] ?> <?= __h('из') ?> <?= (int) $g['max'] ?></span>
          <?php elseif ($g['my_turn']): ?>
            <span class="ms-pill ms-pill--amber ms-mg-pulse"><?= __h('Ваш ход!') ?></span>
          <?php elseif ($g['turn_name'] !== null): ?>
            <span class="ms-pill ms-pill--indigo"><?= __h('Ходит') ?> <?= $h($g['turn_name']) ?></span>
          <?php endif; ?>
          <h3 class="ms-mg-card__title"><a href="<?= $href ?>"><?= $h(__($g['board'])) ?></a></h3>
          <p class="ms-mg-card__meta"><?= $h(__($g['mode_title'])) ?><?php if ($g['round'] > 0): ?> · <?= __h('круг') ?> <?= (int) $g['round'] ?><?php endif; ?><?php if ($g['worth'] !== null && $g['status'] === 'active'): ?> · <?= __h('ваш капитал') ?> <b><?= $money((int) $g['worth']) ?></b><?php endif; ?></p>
          <?= $avatars($g['players']) ?>
        </div>
        <div class="ms-mg-card__cta">
          <?php if ($g['my_turn']): ?>
            <a class="ms-btn ms-btn--amber ms-btn--xl" href="<?= $href ?>"><?= __h('Ходить') ?></a>
          <?php elseif ($g['status'] === 'waiting'): ?>
            <a class="ms-btn ms-btn--soft ms-btn--xl" href="<?= $href ?>"><?= __h('К столу') ?></a>
          <?php else: ?>
            <a class="ms-btn ms-btn--primary ms-btn--xl" href="<?= $href ?>"><?= __h('Вернуться') ?></a>
          <?php endif; ?>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($done !== []): ?>
  <section aria-labelledby="ms-mg-done">
    <h2 class="ms-mg-section" id="ms-mg-done"><?= __h('Сыгранные партии') ?></h2>
    <div class="ms-mg-done">
      <?php foreach ($done as $g): $href = '/game/' . $h($g['id']); $pl = $g['place']; ?>
      <article class="ms-mg-result<?= $g['won'] ? ' is-win' : '' ?>">
        <div class="ms-mg-result__head">
          <span class="ms-mg-place ms-mg-place--<?= $pl !== null && $pl <= 3 ? (int) $pl : 'x' ?>" aria-hidden="true"><?= $pl !== null ? (int) $pl : '–' ?></span>
          <div>
            <p class="ms-mg-result__verdict"><?= $g['won'] ? __h('Победа!') : ($pl !== null ? __h('{n}-е место', ['n' => $pl]) : __h('Партия завершена')) ?></p>
            <p class="ms-mg-card__meta"><?= $pl !== null ? __h('из') . ' ' . (int) $g['count'] . ' · ' : '' ?><?= $h($formatDate($g['date'])) ?></p>
          </div>
        </div>
        <p class="ms-mg-result__board"><?= $h(__($g['board'])) ?> · <span class="muted"><?= $h(__($g['mode_title'])) ?></span></p>
        <?php if (count($g['curve']) >= 2): ?>
        <div class="ms-mg-result__chart">
          <?= $curve($g['curve']) ?>
          <span class="ms-mg-result__worth"><?= __h('капитал') ?> <b><?= $money((int) $g['worth']) ?></b></span>
        </div>
        <?php endif; ?>
        <?= $avatars($g['players']) ?>
        <div class="ms-mg-result__actions">
          <a class="ms-btn ms-btn--soft" href="<?= $href ?>"><?= __h('Итоги') ?></a>
          <a class="ms-btn ms-btn--primary" href="/game/new"><?= __h('Ещё партию') ?></a>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
