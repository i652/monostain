<?php
declare(strict_types=1);
$canonical = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/') . '/feedback';
$pageStyles = ['/assets/game.css'];
ob_start();
?>
<div class="ms ms-page">
  <?php $hero = ['theme' => 'ocean', 'chip' => 'Связь', 'title' => 'Напишите нам', 'lead' => 'Нашли ошибку, придумали улучшение или просто хотите сказать спасибо? Мы читаем каждое письмо.', 'mascot' => 'mishka-think']; require __DIR__ . '/partials/page_hero.php'; ?>
  <section class="ms-card ms-settings">
    <h3><?= __h('Обратная связь') ?></h3>
    <form id="feedback-form" class="quick-form ms-settings__form">
      <label for="feedback_email">Email</label>
      <input id="feedback_email" type="email" name="email" required>
      <label for="feedback_message"><?= __h('Сообщение') ?></label>
      <textarea id="feedback_message" name="message" maxlength="256" rows="5" required></textarea>
      <span class="ms-settings__actions"><button type="submit" class="ms-btn ms-btn--primary"><?= __h('Отправить') ?></button></span>
    </form>
    <p id="feedback-result" class="meta"></p>
  </section>
</div>
<script>
(() => {
  const form = document.getElementById('feedback-form');
  const result = document.getElementById('feedback-result');
  if (!form || !result) return;

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    result.textContent = '';
    const fd = new FormData(form);
    const payload = {
      email: String(fd.get('email') || '').trim(),
      message: String(fd.get('message') || '').trim(),
    };

    const res = await fetch('/api/v1/feedback', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      credentials: 'same-origin',
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) {
      const err = data.error || 'Ошибка отправки';
      if (window.uiAlert) await window.uiAlert(err);
      else result.textContent = err;
      return;
    }
    if (window.uiAlert) await window.uiAlert('Сообщение отправлено');
    else result.textContent = 'Сообщение отправлено';
    form.reset();
  });
})();
</script>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
