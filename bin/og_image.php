<?php
declare(strict_types=1);

/**
 * Картинка-превью для ссылок (og:image, 1200×630): php bin/og_image.php [шрифт.ttf]
 * Пишет public/assets/og.png. Нужен GD с FreeType; шрифт по умолчанию — DejaVu Sans Bold.
 */
$font = $argv[1] ?? '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
$fontReg = str_replace('-Bold', '', $font);
if (!is_file($font)) {
    fwrite(STDERR, "Шрифт не найден: $font\n");
    exit(1);
}
$w = 1200;
$h = 630;
$im = imagecreatetruecolor($w, $h);
imageantialias($im, true);
$hex = static fn (string $c): int => imagecolorallocate($im, hexdec(substr($c, 1, 2)), hexdec(substr($c, 3, 2)), hexdec(substr($c, 5, 2)));
// Цвета бренда и групп — как в tokens.css (светлая тема).
$indigo = $hex('#3B3FD8');
$indigo2 = $hex('#5A5EF0');
$white = $hex('#FFFFFF');
$amber = $hex('#F2A900');
$groups = array_map($hex, ['#8B5E3C', '#7CC4E8', '#C2409A', '#F08A24', '#D93A3A', '#E8C61A', '#2E9E5B', '#2B57C7']);
imagefilledrectangle($im, 0, 0, $w, $h, $indigo);
imagefilledellipse($im, 1080, 90, 520, 520, $indigo2);

// Кольцо клеток по краю, как у поля, с развилкой-перекрёстком в центре.
$cell = 50;
$gap = 6;
$n = (int) floor(($w - 40) / ($cell + $gap));
for ($i = 0; $i < $n; $i++) {
    $x = 20 + $i * ($cell + $gap);
    $c = $groups[intdiv($i, 3) % 8];
    imagefilledrectangle($im, $x, 20, $x + $cell, 20 + 14, $c);
    imagefilledrectangle($im, $x, $h - 34, $x + $cell, $h - 20, $groups[(intdiv($i, 3) + 4) % 8]);
}
// Перекрёсток: две дорожки, янтарная — альтернативный маршрут.
imagesetthickness($im, 10);
imageline($im, 820, 470, 1140, 470, $white);
imageline($im, 900, 470, 1010, 330, $amber);
imageline($im, 1010, 330, 1120, 330, $amber);
imagefilledellipse($im, 900, 470, 34, 34, $amber);

imagettftext($im, 92, 0, 70, 250, $white, $font, 'Моностейн');
imagettftext($im, 34, 0, 74, 330, $white, is_file($fontReg) ? $fontReg : $font, 'Экономическая игра онлайн');
imagettftext($im, 34, 0, 74, 385, $white, is_file($fontReg) ? $fontReg : $font, 'с перекрёстками на поле');
imagettftext($im, 30, 0, 74, 500, $amber, $font, '1–8 игроков · боты · клубы');

$out = dirname(__DIR__) . '/public/assets/og.png';
imagepng($im, $out, 9);
echo "Готово: $out\n";
