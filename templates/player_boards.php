<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/boards';
$pageStyles = ['/assets/game.css'];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$statusText = [
    'none' => ['черновик', 'ms-pill'],
    'pending' => ['на проверке', 'ms-pill ms-pill--amber'],
    'approved' => ['опубликовано', 'ms-pill ms-pill--indigo'],
    'rejected' => ['вернули на доработку', 'ms-pill ms-pill--red'],
];
ob_start();
?>
<div class="ms ms-page">
  <?php
  $heroActions = ($canAuthor && count($myBoards) < \Stain\Services\GameService::PLAYER_BOARDS_MAX)
      ? '<a class="ms-btn ms-btn--xl ms-btn--primary" href="/boards/new">＋ ' . __h('Новое поле') . '</a>' : '';
  $hero = ['theme' => 'russia', 'chip' => 'Мастерская', 'title' => 'Мои поля', 'lead' => 'Рисуйте свои поля с развилками и играйте на них с друзьями.', 'actions' => $heroActions];
  require __DIR__ . '/partials/page_hero.php';
  ?>
  <div class="ms-card">
    <p class="small">Нарисуйте своё поле с развилками: клетки, улицы, цены, маршруты. Своё поле сразу можно опробовать с ботами и друзьями, а после проверки модератором оно появится в лобби у всех — с вашим ником.</p>
    <p class="small muted">До <?= \Stain\Services\GameService::PLAYER_BOARDS_MAX ?> полей. Любая правка снимает поле с публикации до новой проверки. Без ссылок и рекламы в названиях.</p>
    <?php if (!$canAuthor): ?>
      <p><a class="ms-btn ms-btn--amber" href="/shop">Свои поля — с подпиской «Моностейн+»</a></p>
    <?php endif; ?>
  </div>
  <div class="ms-tables">
    <?php foreach ($myBoards as $b): [$st, $cls] = $statusText[$b['review_status']] ?? $statusText['none']; ?>
      <div class="ms-table-row">
        <div>
          <b><?= $e($b['name']) ?></b>
          <?php if ($b['review_status'] === 'rejected' && $b['review_note']): ?>
            <div class="small">Замечание модератора: <?= $e((string) $b['review_note']) ?></div>
          <?php endif; ?>
        </div>
        <span class="<?= $cls ?>"><?= $st ?></span>
        <?php if ($canAuthor): ?>
          <a class="ms-btn ms-btn--sm" href="/boards/<?= (int) $b['id'] ?>/edit">Редактировать</a>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($myBoards === [] && $canAuthor): ?>
      <p class="muted">Полей пока нет — начните с нового.</p>
    <?php endif; ?>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
