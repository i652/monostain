<?php
declare(strict_types=1);
$tpl = $editor['template'];
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/panel/game-boards';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/board-render.js', '/assets/board-editor.js'];
$editorJson = json_encode([
    'id' => $tpl !== null ? (int) $tpl['id'] : null,
    'name' => $tpl !== null ? (string) $tpl['name'] : '',
    // Игроку флажок означает «отправить на проверку»: отмечен, пока поле ждёт модератора.
    'published' => $tpl !== null && (($viewer['role'] ?? '') === 'admin'
        ? in_array($tpl['is_published'], [true, 't', '1', 1, 'true'], true)
        : ($tpl['review_status'] ?? '') === 'pending'),
    'board' => $editor['board'],
    'base' => $editorBase,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
ob_start();
?>
<div class="ms" id="ms-editor-root">
  <div class="ms-topbar" style="margin-bottom:12px">
    <a class="ms-btn ms-btn--sm ms-btn--ghost" href="<?= htmlspecialchars($editorBase, ENT_QUOTES, 'UTF-8') ?>">← Поля</a>
    <input type="text" id="ed-name" maxlength="120" placeholder="Название поля" style="max-width:320px">
    <?php if (($viewer['role'] ?? '') === 'admin'): ?>
      <label class="ms-check"><input type="checkbox" id="ed-published"> Опубликовано</label>
    <?php else: ?>
      <label class="ms-check" title="Модератор проверит поле и опубликует его в лобби"><input type="checkbox" id="ed-published"> Отправить на проверку</label>
      <?php if ($tpl !== null && ($tpl['review_status'] ?? '') === 'rejected' && !empty($tpl['review_note'])): ?>
        <span class="ms-pill ms-pill--red" title="<?= htmlspecialchars((string) $tpl['review_note'], ENT_QUOTES, 'UTF-8') ?>">вернули: <?= htmlspecialchars(mb_strimwidth((string) $tpl['review_note'], 0, 60, '…'), ENT_QUOTES, 'UTF-8') ?></span>
      <?php endif; ?>
    <?php endif; ?>
    <span class="muted small" id="ed-status" style="margin-right:auto"></span>
    <button type="button" class="ms-btn" id="ed-sim">Тест-прогон ботами</button>
    <button type="button" class="ms-btn ms-btn--primary" id="ed-save">Сохранить</button>
  </div>
  <div class="ms-card hidden" id="ed-restore" style="margin-bottom:12px">
    Есть несохранённый черновик из этого браузера.
    <button type="button" class="ms-btn ms-btn--sm ms-btn--primary" id="ed-restore-yes">Восстановить</button>
    <button type="button" class="ms-btn ms-btn--sm" id="ed-restore-no">Отбросить</button>
  </div>
  <div class="ms-editor">
    <aside class="ms-col">
      <div class="ms-card ms-tools">
        <h3>Инструменты</h3>
        <button type="button" class="ms-tool is-active" data-tool="path">✎ Путь <kbd>P</kbd></button>
        <button type="button" class="ms-tool" data-tool="select">☝ Выбор <kbd>V</kbd></button>
        <button type="button" class="ms-tool" data-tool="erase">⌫ Стереть <kbd>E</kbd></button>
        <p class="muted small">«Путь»: ведите мышью по сетке — клетки встают в порядке хода и связываются стрелками. Нажмите на клетку, а потом на пустое место рядом — получится развилка. Замкните круг, вернувшись к первой клетке.</p>
      </div>
      <div class="ms-card ms-tools">
        <h3>Новая клетка</h3>
        <select id="ed-newtype">
          <option value="property">Улица</option>
          <option value="railroad">Вокзал</option>
          <option value="utility">Компания</option>
          <option value="chance">Сюрприз</option>
          <option value="chest">Фонд</option>
          <option value="tax">Налог</option>
          <option value="free">Свободная клетка</option>
          <option value="jail">Тюрьма</option>
          <option value="go_to_jail">В тюрьму</option>
          <option value="go">Старт</option>
        </select>
      </div>
      <div class="ms-card ms-tools">
        <h3>Сетка</h3>
        <div class="ms-form__row">
          <label class="ms-field">Ширина<input type="number" id="ed-w" min="5" max="31"></label>
          <label class="ms-field">Высота<input type="number" id="ed-h" min="5" max="31"></label>
        </div>
        <button type="button" class="ms-btn ms-btn--sm" id="ed-ring">Заготовка: кольцо по краю</button>
        <button type="button" class="ms-btn ms-btn--sm" id="ed-undo">↶ Отменить <kbd>Ctrl+Z</kbd></button>
        <button type="button" class="ms-btn ms-btn--sm ms-btn--danger" id="ed-clear">Очистить поле</button>
      </div>
    </aside>
    <section class="ms-grid" id="ed-grid">
      <svg id="ed-svg" aria-label="Редактор поля"></svg>
    </section>
    <aside class="ms-col" style="overflow-y:auto">
      <div class="ms-card" id="ed-props"></div>
      <div class="ms-card">
        <h3 style="margin-bottom:6px">Проверка поля</h3>
        <div class="ms-checks" id="ed-checks"></div>
      </div>
      <div class="ms-card hidden" id="ed-simres"></div>
    </aside>
  </div>
  <script type="application/json" id="ed-data"><?= $editorJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
