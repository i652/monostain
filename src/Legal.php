<?php
declare(strict_types=1);

namespace Stain;

/**
 * Юридические страницы /offer, /refunds, /privacy из docs/legal/*.md.
 * Продавец — индивидуальный предприниматель (решение владельца). Страницы видны, только когда в .env
 * заданы SELLER_NAME (ФИО), SELLER_INN, SELLER_OGRNIP и SELLER_EMAIL;
 * поля в квадратных скобках черновика подставляются из .env.
 */
final class Legal
{
    public const PAGES = [
        'offer' => 'Публичная оферта',
        'refunds' => 'Правила возврата',
        'privacy' => 'Политика обработки персональных данных',
    ];

    public static function enabled(): bool
    {
        foreach (['SELLER_NAME', 'SELLER_INN', 'SELLER_OGRNIP', 'SELLER_EMAIL'] as $k) {
            if (trim(Config::get($k, '')) === '') {
                return false;
            }
        }
        return true;
    }

    /** Реквизиты для подвала: «ИП Иванов И. И., ИНН …, ОГРНИП …». */
    public static function requisites(): string
    {
        $parts = [self::sellerName(), 'ИНН ' . Config::get('SELLER_INN', '')];
        if (Config::get('SELLER_OGRNIP', '') !== '') {
            $parts[] = 'ОГРНИП ' . Config::get('SELLER_OGRNIP', '');
        }
        return implode(', ', $parts);
    }

    /** «ИП Иванов Иван Иванович»: в .env можно писать ФИО как с «ИП», так и без. */
    public static function sellerName(): string
    {
        return 'ИП ' . self::fio();
    }

    public static function fio(): string
    {
        return trim((string) preg_replace('/^\s*(ИП|индивидуальный предприниматель)\s+/ui', '', Config::get('SELLER_NAME', '')));
    }

    /** УСН по умолчанию; НПД — если владелец указал SELLER_TAX=НПД. */
    public static function taxSystem(): string
    {
        return strtoupper(trim(Config::get('SELLER_TAX', 'УСН'))) === 'НПД' ? 'НПД' : 'УСН';
    }

    /** HTML страницы или null, если страницы нет или данные продавца не заданы. */
    public static function html(string $page): ?string
    {
        if (!isset(self::PAGES[$page]) || !self::enabled()) {
            return null;
        }
        $file = dirname(__DIR__) . '/docs/legal/' . $page . '.md';
        if (!is_file($file)) {
            return null;
        }
        return self::render(self::fill((string) file_get_contents($file)));
    }

    public static function fill(string $md): string
    {
        $fio = self::fio();
        $ogrnip = Config::get('SELLER_OGRNIP', '');
        $usn = self::taxSystem() === 'УСН';
        return strtr($md, [
            '[ФИО / ИП ФИО]' => self::sellerName(),
            '[ФИО / ИП]' => self::sellerName(),
            '[ФИО]' => $fio,
            '[ИНН]' => Config::get('SELLER_INN', ''),
            ', [ОГРНИП]' => $ogrnip !== '' ? ', ОГРНИП ' . $ogrnip : '',
            '[ОГРНИП]' => $ogrnip !== '' ? 'ОГРНИП ' . $ogrnip : '',
            '[почта]' => Config::get('SELLER_EMAIL', ''),
            '[дата]' => Config::get('LEGAL_DATE', date('d.m.Y')),
            '[название]' => Config::get('PAYMENT_PROVIDER_NAME', 'ЮKassa'),
            '[система налогообложения]' => $usn ? 'упрощённая (УСН)' : 'налог на профессиональный доход (НПД)',
            '[основание: НПД / УСН]' => $usn ? '(продавец применяет упрощённую систему налогообложения)' : '(продавец применяет налог на профессиональный доход)',
            '[страна и хостинг; 152-ФЗ требует хранить данные граждан РФ в России]' => Config::get('DATA_HOSTING', 'в России'),
        ]);
    }

    /** Простой Markdown: заголовки, абзацы, списки, **жирный**; блок «> Черновик…» убирается. */
    public static function render(string $md): string
    {
        $out = [];
        $list = null;
        $close = static function () use (&$out, &$list): void {
            if ($list !== null) {
                $out[] = '</' . $list . '>';
                $list = null;
            }
        };
        $inline = static fn(string $t): string => preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', htmlspecialchars($t, ENT_QUOTES, 'UTF-8')) ?? '';
        foreach (preg_split('/\R/u', $md) ?: [] as $line) {
            $line = rtrim($line);
            if ($line === '' || str_starts_with($line, '>')) {
                $close();
                continue;
            }
            if (preg_match('/^(#{1,3})\s+(.*)$/u', $line, $m)) {
                $close();
                $lvl = strlen($m[1]);
                $out[] = "<h{$lvl}>" . $inline($m[2]) . "</h{$lvl}>";
            } elseif (preg_match('/^(\d+)\.\s+(.*)$/u', $line, $m)) {
                if ($list !== 'ol') {
                    $close();
                    $out[] = '<ol>';
                    $list = 'ol';
                }
                $out[] = '<li>' . $inline($m[2]) . '</li>';
            } elseif (preg_match('/^[-*]\s+(.*)$/u', $line, $m)) {
                if ($list !== 'ul') {
                    $close();
                    $out[] = '<ul>';
                    $list = 'ul';
                }
                $out[] = '<li>' . $inline($m[1]) . '</li>';
            } else {
                $close();
                $out[] = '<p>' . $inline($line) . '</p>';
            }
        }
        $close();
        return implode("\n", $out);
    }
}
