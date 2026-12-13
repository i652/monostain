<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/watch';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/board-render.js', '/assets/replay.js'];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
ob_start();
?>
<div class="ms">
  <div class="ms-room" id="ms-replay" data-src="<?= $e($replayUrl) ?>">
    <aside class="ms-col ms-col--left">
      <div class="ms-players" id="ms-players" aria-label="Игроки"></div>
      <div class="ms-card ms-log" id="ms-log" aria-label="Журнал"></div>
    </aside>
    <section class="ms-col ms-col--center">
      <div class="ms-topbar">
        <span class="ms-topbar__title" id="ms-title">Запись партии</span>
        <span class="ms-dice" id="ms-dice" aria-label="Кубики"></span>
      </div>
      <div class="ms-boardwrap">
        <svg id="ms-svg" role="img" aria-label="Игровое поле"></svg>
      </div>
    </section>
    <aside class="ms-col ms-col--right">
      <div class="ms-card ms-action">
        <div class="ms-action__title">Повтор</div>
        <input type="range" id="ms-seek" min="0" max="0" value="0" aria-label="Ход записи" class="ms-seek">
        <div class="small muted" id="ms-pos">—</div>
        <div class="ms-action__row">
          <button type="button" class="ms-btn ms-btn--sm" id="ms-prev" aria-label="Назад">◀</button>
          <button type="button" class="ms-btn ms-btn--primary" id="ms-play">Смотреть</button>
          <button type="button" class="ms-btn ms-btn--sm" id="ms-next" aria-label="Вперёд">▶</button>
          <select id="ms-speed" aria-label="Скорость">
            <option value="900">×1</option>
            <option value="400" selected>×2</option>
            <option value="150">×5</option>
          </select>
        </div>
      </div>
      <div class="ms-card">
        <div class="ms-action__title">Честные кубики</div>
        <p class="small">До начала партии игрокам показан отпечаток секрета. Теперь секрет раскрыт: проверка пересчитает каждый бросок прямо в вашем браузере.</p>
        <div class="small muted ms-mono" id="ms-hash"></div>
        <button type="button" class="ms-btn" id="ms-verify">Проверить кубики</button>
        <p class="small" id="ms-verify-out" role="status"></p>
      </div>
      <p class="ms-error hidden" id="ms-error" role="alert"></p>
    </aside>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
