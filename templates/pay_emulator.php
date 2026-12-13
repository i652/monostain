<?php
declare(strict_types=1);
$pageStyles = ['/assets/game.css'];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
ob_start();
?>
<div class="ms" style="max-width:460px;margin:40px auto">
  <div class="ms-card ms-form" id="ms-pay" data-order="<?= $e($order['id']) ?>">
    <div class="ms-banner">Эмулятор платёжного провайдера. Настоящие деньги не списываются.</div>
    <h2>Оплата заказа</h2>
    <div><?= $e($order['title']) ?></div>
    <div class="ms-stat__v"><?= $e($order['amount_text']) ?></div>
    <?php if ($order['status'] !== 'pending'): ?>
      <p class="muted">Заказ уже обработан: <?= $e($order['status']) ?>.</p>
      <a class="ms-btn ms-btn--primary" href="/shop">Вернуться в магазин</a>
    <?php else: ?>
      <button type="button" class="ms-btn ms-btn--primary ms-btn--big" data-pay="1">Оплатить</button>
      <button type="button" class="ms-btn" data-pay="0">Отменить</button>
      <p class="ms-error hidden" id="ms-pay-error" role="alert"></p>
    <?php endif; ?>
  </div>
</div>
<script>
(function () {
  var box = document.getElementById('ms-pay');
  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-pay]');
    if (!b) return;
    box.querySelectorAll('[data-pay]').forEach(function (x) { x.disabled = true; });
    var id = box.getAttribute('data-order');
    fetch('/api/v1/pay/emulator/' + id, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ success: b.getAttribute('data-pay') === '1' })
    }).then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || 'Ошибка'); return d; }); })
      .then(function () { location.href = '/shop?order=' + id; })
      .catch(function (e) {
        var err = document.getElementById('ms-pay-error');
        err.textContent = e.message; err.classList.remove('hidden');
        box.querySelectorAll('[data-pay]').forEach(function (x) { x.disabled = false; });
      });
  });
})();
</script>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
