<?php
declare(strict_types=1);
/** Юридическая страница: $legalHtml собран из docs/legal/*.md (только на русском — документ для РФ). */
ob_start();
?>
<article class="legal-page" lang="ru">
  <?= $legalHtml ?>
</article>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/layout.php';
