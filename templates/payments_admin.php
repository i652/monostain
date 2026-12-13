<?php
declare(strict_types=1);
$pageStyles = ['/assets/game.css'];
$e = static fn(?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$ST = ['pending' => 'ожидает оплаты', 'paid' => 'оплачен', 'failed' => 'ошибка', 'cancelled' => 'отменён', 'refunded' => 'возвращён'];
$RS = ['requested' => 'просит возврат', 'declined' => 'в возврате отказано', 'done' => 'деньги возвращены'];
$requests = array_values(array_filter($orders, static fn(array $o): bool => ($o['refund_status'] ?? '') === 'requested' && $o['status'] === 'paid'));
ob_start();
?>
<div class="ms">
  <div class="ms-shop">
    <div class="ms-topbar">
      <h1 class="ms-topbar__title"><?= __h('Платежи') ?></h1>
      <span class="ms-pill ms-pill--amber"><?= $e(\Stain\Config::get('PAYMENTS_MODE', 'emulator') === 'emulator' ? __('эмулятор') : __('боевой режим')) ?></span>
      <a class="small" href="/panel/analytics"><?= __h('Аналитика') ?></a>
    </div>
    <?php if ($flash === 'refunded'): ?><p class="ms-ok" role="status"><?= __h('Деньги возвращены, покупка снята, чек возврата сформирован.') ?></p><?php endif; ?>
    <?php if ($flash === 'declined'): ?><p class="ms-ok" role="status"><?= __h('В возврате отказано, игрок увидит пояснение.') ?></p><?php endif; ?>

    <section class="ms-card">
      <h3><?= __h('Заявки на возврат') ?> · <?= count($requests) ?></h3>
      <?php if ($requests === []): ?>
        <p class="small muted"><?= __h('Новых заявок нет.') ?></p>
      <?php endif; ?>
      <div class="ms-tables">
        <?php foreach ($requests as $o): ?>
          <div class="ms-order">
            <span><strong><?= $e($o['title']) ?></strong> · <?= $e($o['nickname']) ?></span>
            <span><?= $e($o['refund_amount_text']) ?> <span class="small muted"><?= __h('из') ?> <?= $e($o['amount_text']) ?></span></span>
            <span class="ms-pill ms-pill--amber"><?= __h($RS['requested']) ?></span>
            <div class="ms-order__more"><span class="muted"><?= __h('Причина:') ?></span> <?= $e($o['refund_reason']) ?></div>
            <form class="ms-order__refund" method="post" action="/panel/payments/<?= $e($o['id']) ?>/refund">
              <input type="text" name="note" maxlength="300" placeholder="<?= __h('Комментарий игроку (необязательно)') ?>" aria-label="<?= __h('Комментарий игроку') ?>">
              <button class="ms-btn ms-btn--sm ms-btn--primary" name="decision" value="approve"><?= __h('Вернуть') ?></button>
              <button class="ms-btn ms-btn--sm ms-btn--danger" name="decision" value="decline"><?= __h('Отказать') ?></button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="ms-card">
      <h3><?= __h('Последние заказы') ?></h3>
      <div class="ms-an-tablewrap">
        <table class="ms-an-table">
          <thead><tr><th><?= __h('Заказ') ?></th><th><?= __h('Игрок') ?></th><th><?= __h('Сумма') ?></th><th><?= __h('Способ') ?></th><th><?= __h('Статус') ?></th><th><?= __h('Чеки') ?></th></tr></thead>
          <tbody>
          <?php foreach ($orders as $o): ?>
            <tr>
              <td><?= $e($o['title']) ?><br><span class="small muted"><?= $e(date('d.m.Y H:i', strtotime((string) $o['created_at']) ?: 0)) ?></span></td>
              <td><?= $e($o['nickname']) ?></td>
              <td><?= $e($o['amount_text']) ?></td>
              <td><?= $o['method'] === 'sbp' ? __h('СБП') : ($o['method'] ? __h('карта') : '—') ?></td>
              <td>
                <?= __h($ST[$o['status']] ?? $o['status']) ?>
                <?php if ($o['fail_reason']): ?><br><span class="small muted"><?= __h((string) $o['fail_reason']) ?></span><?php endif; ?>
                <?php if ($o['refund_status'] && $o['refund_status'] !== 'requested'): ?><br><span class="small muted"><?= __h($RS[$o['refund_status']] ?? $o['refund_status']) ?></span><?php endif; ?>
              </td>
              <td>
                <?php foreach ($o['receipts'] as $k): ?>
                  <a class="small" href="/shop/receipt/<?= $e($o['id']) ?>/<?= $e($k) ?>"><?= $k === 'income' ? __h('приход') : __h('возврат') ?></a>
                <?php endforeach; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</div>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
