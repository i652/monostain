<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/tournaments';
$pageStyles = ['/assets/game.css'];
$pageScripts = ['/assets/tournaments.js'];
$tourJson = json_encode($tourData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$pz = $tourData['prizes'];
ob_start();
?>
<div class="ms" id="ms-tour-root">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title">Турниры</h1>
      <span class="muted small">Каждую субботу и воскресенье в 18:00 по Москве. Записаться можно заранее.</span>
    </div>
    <div class="ms-card">
      <ul class="ms-mod-rules small">
        <li>Столы по 3–4 игрока, сильные разведены по разным столам. Двое лучших со стола проходят дальше, последний круг — финальный стол.</li>
        <li>Партии ограничены по времени: классика — 40 минут, блиц — 25. Не успели — побеждает самый богатый.</li>
        <li>Призы — опыт сезона: 1 место — <?= (int) $pz[1] ?>, 2 — <?= (int) $pz[2] ?>, 3 — <?= (int) $pz[3] ?>, каждому участнику — <?= (int) $tourData['participation'] ?>. Победителю — рамка «Кубок». С «Моностейн+» опыт вдвое.</li>
        <li>Рейтинг в турнире не меняется. Если записалось меньше трёх игроков, турнир отменяется.</li>
      </ul>
    </div>
    <div id="ms-tour-app"></div>
  </div>
  <script type="application/json" id="ms-tour-data"><?= $tourJson ?></script>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
