<?php
declare(strict_types=1);
$pageStyles = ['/assets/game.css'];
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$cards = \Stain\Shop\PaymentEmulator::CARDS;
ob_start();
?>
<div class="ms" style="max-width:480px;margin:32px auto">
  <div class="ms-card ms-form ms-pay" id="ms-pay" data-order="<?= $e($order['id']) ?>">
    <div class="ms-banner"><?= __h('Эмулятор платёжного провайдера. Настоящие деньги не списываются.') ?></div>
    <h2><?= __h('Оплата заказа') ?></h2>
    <div class="ms-pay__sum">
      <span><?= $e($order['title']) ?></span>
      <span class="ms-stat__v"><?= $e($order['amount_text']) ?></span>
    </div>
    <?php if ($order['status'] !== 'pending'): ?>
      <p class="muted"><?= __h('Заказ уже обработан:') ?> <?= $e($order['status']) ?>.</p>
      <a class="ms-btn ms-btn--primary" href="/shop"><?= __h('Вернуться в магазин') ?></a>
    <?php else: ?>
      <div class="ms-seg" role="tablist" aria-label="<?= __h('Способ оплаты') ?>">
        <button type="button" class="is-active" data-method="card" role="tab" aria-selected="true"><?= __h('Банковская карта') ?></button>
        <button type="button" data-method="sbp" role="tab" aria-selected="false"><?= __h('СБП') ?></button>
      </div>

      <div data-panel="card">
        <label class="ms-field"><?= __h('Номер карты') ?>
          <input type="text" id="ms-pay-card" inputmode="numeric" autocomplete="off" placeholder="0000 0000 0000 0000" maxlength="23">
        </label>
        <div class="ms-pay__row">
          <label class="ms-field"><?= __h('Срок') ?><input type="text" inputmode="numeric" autocomplete="off" placeholder="12/30" maxlength="5"></label>
          <label class="ms-field">CVC<input type="text" inputmode="numeric" autocomplete="off" placeholder="123" maxlength="3"></label>
        </div>
        <details class="ms-pay__cards" open>
          <summary class="small"><?= __h('Тестовые карты') ?></summary>
          <ul>
            <?php foreach ($cards as $num => $what): ?>
              <li><button type="button" class="ms-linkbtn" data-card="<?= $e((string) $num) ?>"><?= $e(trim(chunk_split((string) $num, 4, ' '))) ?></button> <span class="small muted"><?= __h($what) ?></span></li>
            <?php endforeach; ?>
          </ul>
          <p class="small muted"><?= __h('Срок и CVC — любые. Любая другая карта с верным номером тоже проходит.') ?></p>
        </details>
      </div>

      <div data-panel="sbp" class="hidden">
        <p class="small muted"><?= __h('В настоящей оплате здесь QR-код: его сканируют в приложении банка. В эмуляторе платёж подтверждается сразу.') ?></p>
      </div>

      <div data-panel="3ds" class="hidden">
        <p><?= __h('Банк прислал код подтверждения 3-D Secure.') ?> <span class="small muted"><?= __h('Тестовый код: 123456') ?></span></p>
        <label class="ms-field"><?= __h('Код из СМС') ?>
          <input type="text" id="ms-pay-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6">
        </label>
      </div>

      <p class="ms-error hidden" id="ms-pay-error" role="alert"></p>
      <button type="button" class="ms-btn ms-btn--primary ms-btn--big" data-act="pay"><?= __h('Оплатить') ?> <?= $e($order['amount_text']) ?></button>
      <button type="button" class="ms-btn" data-act="cancel"><?= __h('Отменить') ?></button>
    <?php endif; ?>
  </div>
</div>
<script>
(function () {
  var box = document.getElementById('ms-pay');
  if (!box.querySelector('[data-act]')) return;
  var id = box.getAttribute('data-order');
  var method = 'card', need3ds = false;
  var card = document.getElementById('ms-pay-card'), code = document.getElementById('ms-pay-code');
  var err = document.getElementById('ms-pay-error');
  function panel(name, on) { box.querySelector('[data-panel="' + name + '"]').classList.toggle('hidden', !on); }
  function busy(on) { box.querySelectorAll('button').forEach(function (x) { x.disabled = on; }); }
  function fail(msg) { err.textContent = msg; err.classList.remove('hidden'); }
  card.addEventListener('input', function () {
    var d = card.value.replace(/\D/g, '').slice(0, 19);
    card.value = d.replace(/(\d{4})(?=\d)/g, '$1 ');
    if (need3ds) { need3ds = false; panel('3ds', false); }
  });
  box.addEventListener('click', function (ev) {
    var m = ev.target.closest('[data-method]');
    if (m) {
      method = m.getAttribute('data-method');
      box.querySelectorAll('[data-method]').forEach(function (x) {
        var on = x === m; x.classList.toggle('is-active', on); x.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      panel('card', method === 'card'); panel('sbp', method === 'sbp'); panel('3ds', method === 'card' && need3ds);
      return;
    }
    var c = ev.target.closest('[data-card]');
    if (c) { card.value = c.getAttribute('data-card'); card.dispatchEvent(new Event('input')); card.focus(); return; }
    var a = ev.target.closest('[data-act]');
    if (!a) return;
    err.classList.add('hidden');
    var body = a.getAttribute('data-act') === 'cancel' ? { method: 'cancel' }
      : (method === 'sbp' ? { method: 'sbp' } : { method: 'card', card: card.value, code: need3ds ? code.value : '' });
    busy(true);
    fetch('/api/v1/pay/emulator/' + id, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || T('Ошибка')); return d; }); })
      .then(function (d) {
        if (d.step === '3ds') { need3ds = true; panel('3ds', true); busy(false); code.focus(); return; }
        location.href = '/shop?order=' + id;
      })
      .catch(function (e) { fail(e.message); busy(false); });
  });
})();
</script>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
