<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/game/new';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/board-render.js', '/assets/streak.js', '/assets/lobby.js'];
$lobbyJson = json_encode(\Stain\I18n::tree([
    'boards' => $boardTemplates,
    'open' => $openGames,
    'streak' => $streak ?? null,
    'event' => isset($weeklyEvent) ? ['title' => $weeklyEvent['title'], 'desc' => $weeklyEvent['desc'], 'ends_at' => $weeklyEvent['ends_at'], 'bonus' => \Stain\Game\WeeklyEvent::BONUS_XP, 'min_rounds' => \Stain\Game\WeeklyEvent::MIN_ROUNDS,
        'holiday' => !empty($weeklyEvent['holiday']), 'progress' => $weeklyEvent['progress'] ?? null] : null,
    'upcoming' => isset($upcomingHoliday) && $upcomingHoliday !== null ? ['title' => $upcomingHoliday['title'], 'starts_at' => $upcomingHoliday['starts_at']] : null,
    'isAdmin' => ($viewer['role'] ?? '') === 'admin',
]), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms ms-play" id="ms-lobby-root">
  <section class="ms-play-hero">
    <div class="ms-play-hero__text">
      <span class="ms-kicker ms-kicker--on-accent"><?= __h('Лобби') ?></span>
      <h1 class="ms-play-hero__title"><?= __h('Во что сыграем?') ?></h1>
      <p class="ms-play-hero__lead"><?= __h('Быстрая игра найдёт свободный стол или соберёт партию с ботами — за пару секунд.') ?></p>
      <div class="ms-play-hero__cta">
        <button type="button" class="ms-btn ms-btn--amber ms-btn--xl" id="ms-quick"><?= __h('Быстрая игра') ?></button>
        <a class="ms-btn ms-btn--glass ms-btn--xl" href="#ms-create"><?= __h('Своя партия') ?></a>
        <a class="ms-btn ms-btn--glass ms-btn--xl" href="/rating"><?= __h('Рейтинговая') ?></a>
        <button type="button" class="ms-btn ms-btn--glass" data-pwa-install hidden><?= __h('Установить приложение') ?></button>
      </div>
    </div>
    <img class="ms-mascot ms-play-hero__bear" src="/assets/mascot/mishka-roll.svg" alt="" width="260" height="280">
  </section>

  <div class="ms-play__grid">
    <div class="ms-play__main">
      <div class="ms-card ms-event" id="ms-event" hidden></div>
      <section class="ms-card ms-play__tables" aria-labelledby="ms-open-title">
        <div class="ms-play__head">
          <h2 class="ms-play__title" id="ms-open-title"><?= __h('Открытые столы') ?></h2>
          <span class="ms-pill ms-pill--indigo" id="ms-open-count"></span>
        </div>
        <div class="ms-tables" id="ms-open"></div>
      </section>
    </div>
    <aside class="ms-play__aside">
      <div class="ms-card ms-streak" id="ms-streak" hidden></div>
      <a class="ms-promo ms-promo--kingdom ms-promo--compact" href="/tournaments">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Соревнования') ?></span>
          <span class="ms-promo__title"><?= __h('Турниры') ?></span>
          <span class="ms-promo__text"><?= __h('Сетка на выбывание и награды сезона.') ?></span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/kingdom.svg" alt="" loading="lazy" width="900" height="900">
      </a>
      <a class="ms-promo ms-promo--fairytale ms-promo--compact" href="/clubs">
        <span class="ms-promo__body">
          <span class="ms-promo__chip"><?= __h('Вместе веселее') ?></span>
          <span class="ms-promo__title"><?= __h('Клубы') ?></span>
          <span class="ms-promo__text"><?= __h('Соберите команду и играйте за свой клуб.') ?></span>
        </span>
        <img class="ms-promo__art" src="/assets/boards/fairytale.svg" alt="" loading="lazy" width="900" height="900">
      </a>
    </aside>
  </div>

  <section class="ms-card ms-create">
      <form class="ms-form" id="ms-create" autocomplete="off">
        <div class="ms-play__head">
          <h2 class="ms-play__title"><?= __h('Своя партия') ?></h2>
          <span class="muted"><?= __h('Правила, поле и стол — как вам нравится') ?></span>
        </div>
        <fieldset class="ms-modes" id="ms-modes">
          <legend class="ms-create__step"><span>1</span><?= __h('Версия правил') ?></legend>
          <?php foreach (\Stain\Game\Engine::MODES as $code => $m): ?>
            <label class="ms-mode">
              <input type="radio" name="mode" value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>"<?= $code === 'classic' ? ' checked' : '' ?>
                data-preset="<?= htmlspecialchars(json_encode($m['preset']), ENT_QUOTES, 'UTF-8') ?>"
                data-fixed="<?= htmlspecialchars(json_encode($m['fixed']), ENT_QUOTES, 'UTF-8') ?>">
              <?= \Stain\Util\Icon::svg('ill-mode-' . $code, 'ms-mode__art') ?>
              <span class="ms-mode__head"><?= \Stain\Util\Icon::svg('mode-' . $code) ?><span class="ms-mode__title"><?= __h($m['title']) ?></span></span>
              <span class="ms-mode__desc small muted"><?= __h($m['desc']) ?></span>
            </label>
          <?php endforeach; ?>
        </fieldset>
        <div>
          <h3 class="ms-create__step"><span>2</span><?= __h('Поле') ?></h3>
          <div class="ms-boards" id="ms-boards"></div>
        </div>
        <h3 class="ms-create__step"><span>3</span><?= __h('Стол') ?></h3>
        <div class="ms-create__settings">
        <div class="ms-form__row">
          <label class="ms-field"><?= __h('Мест за столом') ?>
            <select name="max_players" id="ms-max">
              <?php for ($i = 2; $i <= 8; $i++): ?>
                <option value="<?= $i ?>"<?= $i === 4 ? ' selected' : '' ?>><?= $i ?></option>
              <?php endfor; ?>
            </select>
          </label>
          <label class="ms-field"><?= __h('Из них ботов') ?>
            <select name="bots" id="ms-bots"></select>
          </label>
          <label class="ms-field"><?= __h('Сложность ботов') ?>
            <select name="bot_level">
              <option value="easy"><?= __h('Лёгкие: осторожные, не торгуют') ?></option>
              <option value="normal" selected><?= __h('Обычные') ?></option>
              <option value="hard"><?= __h('Сильные: перехватывают группы, закладывают ради домов') ?></option>
            </select>
          </label>
        </div>
        <div class="ms-form__row">
          <label class="ms-field"><?= __h('Время на ход') ?>
            <select name="turn_seconds">
              <option value="30"><?= __h('30 секунд') ?></option>
              <option value="45"><?= __h('45 секунд') ?></option>
              <option value="60" selected><?= __h('1 минута') ?></option>
              <option value="90"><?= __h('1,5 минуты') ?></option>
              <option value="120"><?= __h('2 минуты') ?></option>
            </select>
          </label>
          <label class="ms-field"><?= __h('Длительность партии') ?>
            <select name="duration_minutes">
              <option value="0" selected><?= __h('Без ограничения') ?></option>
              <option value="20"><?= __h('20 минут') ?></option>
              <option value="30"><?= __h('30 минут') ?></option>
              <option value="45"><?= __h('45 минут') ?></option>
              <option value="60"><?= __h('1 час') ?></option>
              <option value="90"><?= __h('1,5 часа') ?></option>
            </select>
          </label>
        </div>
        <div class="ms-form__row">
          <label class="ms-field"><?= __h('Стартовый капитал') ?>
            <select name="start_cash">
              <option value="1000">1 000</option>
              <option value="1500" selected>1 500</option>
              <option value="2000">2 000</option>
              <option value="3000">3 000</option>
            </select>
          </label>
          <div class="ms-field" style="justify-content:flex-end;gap:6px">
            <label class="ms-check"><input type="checkbox" name="auction" checked> <?= __h('Аукцион при отказе') ?></label>
            <label class="ms-check"><input type="checkbox" name="is_public" checked> <?= __h('Открытый стол') ?></label>
            <label class="ms-check" title="<?= __h('Очень редко, примерно раз в несколько партий: НЛО, землетрясение, клад Мишки и другие. Итог честный и проверяется по зерну, как кубики.') ?>"><input type="checkbox" name="incidents" checked> <?= __h('Редкие происшествия') ?></label>
          </div>
        </div>
        </div>
        <p class="muted small" id="ms-create-hint"></p>
        <p class="ms-error hidden" id="ms-create-error" role="alert"></p>
        <button type="submit" class="ms-btn ms-btn--primary ms-btn--xl ms-create__submit" id="ms-create-btn"><?= __h('Создать') ?></button>
      </form>
  </section>
  <script type="application/json" id="ms-lobby-data"><?= $lobbyJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
