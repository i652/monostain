<?php
declare(strict_types=1);
$pageStyles = ['/assets/game.css'];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$rub = static fn(int $kop): string => \Stain\Shop\Catalog::rub($kop);
$when = date('d.m.Y H:i', strtotime((string) $receipt['created_at']) ?: time());
ob_start();
?>
<div class="ms">
  <div class="ms-card ms-receipt ms-light">
    <?php if (!empty($receipt['emulated'])): ?>
      <div class="ms-banner"><?= __h('Тестовый режим: это образец чека, а не фискальный документ.') ?></div>
    <?php endif; ?>
    <h2><?= __h('Кассовый чек') ?> · <?= __h((string) $receipt['kind_title']) ?></h2>
    <dl>
      <dt><?= __h('Продавец') ?></dt><dd><?= $e((string) $receipt['seller']) ?></dd>
      <dt><?= __h('ИНН') ?></dt><dd><?= $e((string) $receipt['inn']) ?></dd>
      <dt><?= __h('Система налогообложения') ?></dt><dd><?= __h((string) $receipt['tax_system']) ?></dd>
      <dt><?= __h('Сайт') ?></dt><dd><?= $e((string) $receipt['site']) ?></dd>
      <dt><?= __h('Чек №') ?></dt><dd><?= $e((string) $receipt['number']) ?></dd>
      <dt><?= __h('Дата') ?></dt><dd><?= $e($when) ?></dd>
    </dl>
    <?php foreach ((array) $receipt['items'] as $it): ?>
      <div class="ms-receipt__item">
        <strong><?= $e((string) $it['name']) ?></strong>
        <dl>
          <dt><?= __h('Количество') ?></dt><dd><?= (int) $it['qty'] ?></dd>
          <dt><?= __h('Цена') ?></dt><dd><?= $e($rub((int) $it['price_kop'])) ?></dd>
          <dt><?= __h('НДС') ?></dt><dd><?= __h((string) $it['vat']) ?></dd>
          <dt><?= __h('Предмет расчёта') ?></dt><dd><?= __h((string) $it['payment_subject']) ?></dd>
          <dt><?= __h('Способ расчёта') ?></dt><dd><?= __h((string) $it['payment_mode']) ?></dd>
        </dl>
      </div>
    <?php endforeach; ?>
    <div class="ms-receipt__total"><span><?= __h('Итого') ?></span><span><?= $e($rub((int) $receipt['total_kop'])) ?></span></div>
    <dl>
      <dt><?= __h((string) $receipt['paid_by']) ?></dt><dd><?= $e($rub((int) $receipt['total_kop'])) ?></dd>
      <?php if (!empty($receipt['email'])): ?>
        <dt><?= __h('Чек отправлен на') ?></dt><dd><?= $e((string) $receipt['email']) ?></dd>
      <?php endif; ?>
    </dl>
    <div class="ms-receipt__actions" style="display:flex;gap:8px;margin-top:12px">
      <button type="button" class="ms-btn ms-btn--sm" onclick="window.print()"><?= __h('Распечатать') ?></button>
      <a class="ms-btn ms-btn--sm ms-btn--ghost" href="/shop"><?= __h('В магазин') ?></a>
    </div>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
