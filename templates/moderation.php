<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/moderation';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/moderation.js'];
$md = $modData;
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$status = static function (array $s): array {
    if ($s['appeal_status'] === 'accepted') {
        return ['снято по апелляции', 'ms-pill'];
    }
    if ($s['revoked']) {
        return ['снято', 'ms-pill'];
    }
    if ($s['active'] === false) {
        return ['истекло', 'ms-pill'];
    }
    return ['действует', 'ms-pill ms-pill--red'];
};
$appealTitle = ['pending' => 'апелляция на рассмотрении', 'rejected' => 'апелляция отклонена', 'accepted' => 'апелляция принята'];
$reportStatus = ['open' => ['на рассмотрении', 'ms-pill ms-pill--amber'], 'resolved' => ['нарушение подтверждено', 'ms-pill ms-pill--red'], 'rejected' => ['нарушения нет', 'ms-pill']];
ob_start();
?>
<div class="ms" id="ms-mod-root">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title">Модерация</h1>
      <span class="muted small">Каждое наказание — с причиной и сроком, в открытом журнале. Не согласны — подайте апелляцию, ответ придёт сюда же.</span>
    </div>

    <?php if ($md['is_admin']): ?>
      <div class="ms-card">
        <h2 style="margin-bottom:8px">Жалобы <span class="muted small"><?= count($md['reports']) ?></span></h2>
        <?php if ($md['reports'] === []): ?><p class="muted small">Открытых жалоб нет.</p><?php endif; ?>
        <div class="ms-mod-list">
        <?php foreach ($md['reports'] as $r): ?>
          <div class="ms-mod-item">
            <div class="ms-topbar">
              <b><?= $h($r['target']) ?></b>
              <span class="small muted">жалоб в партии: <?= (int) $r['count'] ?> · за 30 дней: <?= (int) $r['reports_30d'] ?> · наказаний: <?= (int) $r['sanctions_total'] ?> · <?= $h($r['created_at']) ?></span>
              <a class="ms-btn ms-btn--sm ms-btn--ghost" href="/game/<?= $h($r['game_id']) ?>" target="_blank" rel="noopener">Партия</a>
            </div>
            <ul class="ms-mod-quotes">
              <?php foreach ($r['items'] as $i): ?>
                <li><span class="ms-pill ms-pill--amber"><?= $h($i['reason']) ?></span> <span class="small muted">от <?= $h($i['reporter']) ?></span><?= $i['comment'] !== '' ? ' — ' . $h($i['comment']) : '' ?></li>
              <?php endforeach; ?>
            </ul>
            <details>
              <summary class="small">Сообщения игрока в партии (<?= count($r['chat']) ?>)</summary>
              <?php if ($r['chat'] === []): ?><p class="small muted">Игрок ничего не писал.</p><?php endif; ?>
              <ul class="ms-mod-chat">
                <?php foreach ($r['chat'] as $c): ?>
                  <li><span class="small muted"><?= $h($c['at']) ?><?= $c['private'] ? ' · лично' : '' ?></span> <?= $h($c['message']) ?></li>
                <?php endforeach; ?>
              </ul>
            </details>
            <form class="ms-mod-form" data-decide="<?= (int) $r['id'] ?>">
              <select name="decision" aria-label="Решение">
                <?php foreach ($md['decisions'] as $code => $label): ?>
                  <option value="<?= $h($code) ?>"><?= $h($label) ?></option>
                <?php endforeach; ?>
              </select>
              <input type="text" name="note" maxlength="500" placeholder="Причина для игрока и журнала (необязательно)">
              <button type="submit" class="ms-btn ms-btn--primary ms-btn--sm">Решить</button>
            </form>
          </div>
        <?php endforeach; ?>
        </div>
      </div>

      <div class="ms-card">
        <h2 style="margin-bottom:8px">Апелляции <span class="muted small"><?= count($md['appeals']) ?></span></h2>
        <?php if ($md['appeals'] === []): ?><p class="muted small">Апелляций нет.</p><?php endif; ?>
        <div class="ms-mod-list">
        <?php foreach ($md['appeals'] as $a): ?>
          <div class="ms-mod-item">
            <div><b><?= $h($a['nickname']) ?></b> · <?= $h($a['kind_title']) ?> <?= $h($a['term']) ?> · <span class="small muted"><?= $h($a['reason']) ?></span></div>
            <blockquote class="ms-mod-appeal"><?= $h($a['appeal_text']) ?></blockquote>
            <form class="ms-mod-form" data-appeal-decide="<?= (int) $a['id'] ?>">
              <input type="text" name="answer" maxlength="500" required placeholder="Ответ игроку">
              <button type="submit" class="ms-btn ms-btn--sm" data-accept="1">Снять наказание</button>
              <button type="submit" class="ms-btn ms-btn--sm ms-btn--ghost" data-accept="0">Оставить</button>
            </form>
          </div>
        <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <div class="ms-rating-cols">
      <div class="ms-card">
        <h3 style="margin-bottom:8px">Правила общения</h3>
        <ul class="ms-mod-rules small">
          <li>Без оскорблений, угроз и травли — запрет чата от суток.</li>
          <li>Без спама, рекламы и ссылок на сторонние сайты — запрет чата.</li>
          <li>Без сговора и передачи имущества «своим» вне командного режима — запрет игр.</li>
          <li>Систематический выход из партий — запрет игр от суток.</li>
          <li>Ник без оскорблений и чужих брендов.</li>
        </ul>
        <p class="small muted">Пожаловаться можно из партии: кнопка «⚑» у игрока. Жалобы на одного игрока в одной партии рассматриваются вместе.</p>
      </div>

      <div class="ms-card">
        <h3 style="margin-bottom:8px">Ваши наказания</h3>
        <?php if ($md['mine'] === []): ?><p class="muted small">Наказаний нет.</p><?php endif; ?>
        <div class="ms-mod-list">
        <?php foreach ($md['mine'] as $s): [$st, $cls] = $status($s); ?>
          <div class="ms-mod-item">
            <div><b><?= $h($s['kind_title']) ?></b> <?= $h($s['term']) ?> <span class="<?= $cls ?>"><?= $st ?></span></div>
            <div class="small">Причина: <?= $h($s['reason']) ?> · <?= $h($s['created_at']) ?></div>
            <?php if ($s['appeal_status'] !== 'none'): ?>
              <div class="small muted"><?= $h($appealTitle[$s['appeal_status']] ?? '') ?><?= $s['appeal_answer'] ? ': «' . $h($s['appeal_answer']) . '»' : '' ?></div>
            <?php elseif ($s['active']): ?>
              <form class="ms-mod-form ms-mod-form--col" data-appeal="<?= (int) $s['id'] ?>">
                <textarea name="text" rows="3" minlength="10" maxlength="1000" required placeholder="Почему наказание ошибочно"></textarea>
                <button type="submit" class="ms-btn ms-btn--sm">Подать апелляцию</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
        </div>
      </div>

      <div class="ms-card">
        <h3 style="margin-bottom:8px">Ваши жалобы</h3>
        <?php if ($md['my_reports'] === []): ?><p class="muted small">Вы ещё не жаловались.</p><?php endif; ?>
        <ul class="ms-leaders ms-leaders--wrap">
          <?php foreach ($md['my_reports'] as $r): [$st, $cls] = $reportStatus[$r['status']] ?? [$r['status'], 'ms-pill']; ?>
            <li>
              <span class="ms-leaders__name"><b><?= $h($r['target']) ?></b> <span class="small muted"><?= $h($r['reason']) ?> · <?= $h($r['created_at']) ?></span></span>
              <span class="<?= $cls ?>" title="<?= $h($r['note'] ?? '') ?>"><?= $st ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>

    <div class="ms-card">
      <h3 style="margin-bottom:8px">Журнал наказаний</h3>
      <?php if ($md['log'] === []): ?><p class="muted small">Пока никого не наказывали.</p><?php else: ?>
      <div class="ms-mod-table" role="table">
        <?php foreach ($md['log'] as $s): [$st, $cls] = $status($s); ?>
          <div class="ms-mod-row" role="row">
            <span class="small muted" role="cell"><?= $h($s['created_at']) ?></span>
            <b role="cell"><?= $h($s['nickname']) ?></b>
            <span role="cell"><?= $h($s['kind_title']) ?> <?= $h($s['term']) ?></span>
            <span class="small" role="cell"><?= $h($s['reason']) ?></span>
            <span role="cell"><span class="<?= $cls ?>"><?= $st ?></span><?= $s['appeal_status'] === 'rejected' ? ' <span class="small muted">апелляция отклонена</span>' : '' ?><?= $s['appeal_status'] === 'pending' ? ' <span class="small muted">обжалуется</span>' : '' ?></span>
          </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <p class="small" id="ms-mod-msg" role="status"></p>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
