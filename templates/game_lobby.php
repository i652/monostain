<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/game/new';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/board-render.js', '/assets/streak.js', '/assets/lobby.js'];
$lobbyJson = json_encode([
    'boards' => $boardTemplates,
    'open' => $openGames,
    'streak' => $streak ?? null,
    'event' => isset($weeklyEvent) ? ['title' => $weeklyEvent['title'], 'desc' => $weeklyEvent['desc'], 'ends_at' => $weeklyEvent['ends_at'], 'bonus' => \Stain\Game\WeeklyEvent::BONUS_XP, 'min_rounds' => \Stain\Game\WeeklyEvent::MIN_ROUNDS] : null,
    'isAdmin' => ($viewer['role'] ?? '') === 'admin',
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms" id="ms-lobby-root">
  <div class="ms-lobby">
    <div class="ms-col">
      <div class="ms-hero">
        <div>
          <h1>Играть</h1>
          <p>Свободный стол или новая партия с ботами — за пару секунд.</p>
        </div>
        <div class="ms-action__row">
          <button type="button" class="ms-btn ms-btn--amber ms-btn--big" id="ms-quick">Быстрая игра</button>
          <a class="ms-btn ms-btn--primary ms-btn--big" href="/rating">Рейтинговая</a>
          <a class="ms-btn ms-btn--ghost ms-btn--big" href="/tournaments">Турниры</a>
          <a class="ms-btn ms-btn--ghost ms-btn--big" href="/clubs">Клубы</a>
          <button type="button" class="ms-btn ms-btn--ghost" data-pwa-install hidden>Установить приложение</button>
        </div>
      </div>

      <div class="ms-card ms-event" id="ms-event" hidden></div>

      <div class="ms-card ms-streak" id="ms-streak" hidden></div>

      <div class="ms-card">
        <div class="ms-topbar" style="margin-bottom:10px">
          <h2 class="ms-topbar__title">Открытые столы</h2>
          <span class="muted small" id="ms-open-count"></span>
        </div>
        <div class="ms-tables" id="ms-open"></div>
      </div>
    </div>

    <div class="ms-card">
      <form class="ms-form" id="ms-create" autocomplete="off">
        <h2>Своя партия</h2>
        <fieldset class="ms-modes" id="ms-modes">
          <legend class="ms-modes__legend">Версия правил</legend>
          <?php foreach (\Stain\Game\Engine::MODES as $code => $m): ?>
            <label class="ms-mode">
              <input type="radio" name="mode" value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>"<?= $code === 'classic' ? ' checked' : '' ?>
                data-preset="<?= htmlspecialchars(json_encode($m['preset']), ENT_QUOTES, 'UTF-8') ?>"
                data-fixed="<?= htmlspecialchars(json_encode($m['fixed']), ENT_QUOTES, 'UTF-8') ?>">
              <span class="ms-mode__title"><?= htmlspecialchars($m['title'], ENT_QUOTES, 'UTF-8') ?></span>
              <span class="ms-mode__desc small muted"><?= htmlspecialchars($m['desc'], ENT_QUOTES, 'UTF-8') ?></span>
            </label>
          <?php endforeach; ?>
        </fieldset>
        <div>
          <h3 style="margin-bottom:6px">Поле</h3>
          <div class="ms-boards" id="ms-boards"></div>
        </div>
        <div class="ms-form__row">
          <label class="ms-field">Мест за столом
            <select name="max_players" id="ms-max">
              <?php for ($i = 2; $i <= 8; $i++): ?>
                <option value="<?= $i ?>"<?= $i === 4 ? ' selected' : '' ?>><?= $i ?></option>
              <?php endfor; ?>
            </select>
          </label>
          <label class="ms-field">Из них ботов
            <select name="bots" id="ms-bots"></select>
          </label>
          <label class="ms-field">Сложность ботов
            <select name="bot_level">
              <option value="easy">Лёгкие: осторожные, не торгуют</option>
              <option value="normal" selected>Обычные</option>
              <option value="hard">Сильные: перехватывают группы, закладывают ради домов</option>
            </select>
          </label>
        </div>
        <div class="ms-form__row">
          <label class="ms-field">Время на ход
            <select name="turn_seconds">
              <option value="30">30 секунд</option>
              <option value="45">45 секунд</option>
              <option value="60" selected>1 минута</option>
              <option value="90">1,5 минуты</option>
              <option value="120">2 минуты</option>
            </select>
          </label>
          <label class="ms-field">Длительность партии
            <select name="duration_minutes">
              <option value="0" selected>Без ограничения</option>
              <option value="20">20 минут</option>
              <option value="30">30 минут</option>
              <option value="45">45 минут</option>
              <option value="60">1 час</option>
              <option value="90">1,5 часа</option>
            </select>
          </label>
        </div>
        <div class="ms-form__row">
          <label class="ms-field">Стартовый капитал
            <select name="start_cash">
              <option value="1000">1 000</option>
              <option value="1500" selected>1 500</option>
              <option value="2000">2 000</option>
              <option value="3000">3 000</option>
            </select>
          </label>
          <div class="ms-field" style="justify-content:flex-end;gap:6px">
            <label class="ms-check"><input type="checkbox" name="auction" checked> Аукцион при отказе</label>
            <label class="ms-check"><input type="checkbox" name="is_public" checked> Открытый стол</label>
          </div>
        </div>
        <p class="muted small" id="ms-create-hint"></p>
        <p class="ms-error hidden" id="ms-create-error" role="alert"></p>
        <button type="submit" class="ms-btn ms-btn--primary ms-btn--big" id="ms-create-btn">Создать</button>
      </form>
    </div>
  </div>
  <script type="application/json" id="ms-lobby-data"><?= $lobbyJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
