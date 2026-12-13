<?php
declare(strict_types=1);
/** Кнопки «Поделиться»: $shareUrl, $shareText. Ссылки открывают окно отправки мессенджера. */
$u = rawurlencode((string) $shareUrl);
$t = rawurlencode((string) $shareText);
$links = [
    'Telegram' => 'https://t.me/share/url?url=' . $u . '&text=' . $t,
    'VK' => 'https://vk.com/share.php?url=' . $u . '&title=' . $t,
    'WhatsApp' => 'https://wa.me/?text=' . $t . '%20' . $u,
];
?>
<div class="ms-share">
  <span class="ms-share__label"><?= __h('Отправить:') ?></span>
  <?php foreach ($links as $name => $href): ?>
    <a class="ms-btn ms-btn--sm" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= $name ?></a>
  <?php endforeach; ?>
</div>
