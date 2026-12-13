<?php
declare(strict_types=1);

use Stain\Legal;

/** Оферта, возвраты, политика ПД: скрыты без данных продавца, поля подставляются, черновая пометка убрана. */
final class LegalTest
{
    public static function run(): void
    {
        foreach (['SELLER_NAME', 'SELLER_INN', 'SELLER_EMAIL', 'SELLER_OGRNIP'] as $k) {
            putenv($k);
            unset($_ENV[$k], $_SERVER[$k]);
        }
        self::assertTrue(!Legal::enabled() && Legal::html('offer') === null, 'без данных продавца страниц нет');
        putenv('SELLER_NAME=Иванов Иван Иванович');
        putenv('SELLER_INN=771234567890');
        putenv('SELLER_EMAIL=sales@example.com');
        self::assertTrue(Legal::enabled(), 'с данными продавца страницы включаются');
        foreach (array_keys(Legal::PAGES) as $page) {
            $html = (string) Legal::html($page);
            self::assertTrue($html !== '' && str_contains($html, '<h1>'), "{$page}: есть заголовок");
            self::assertTrue(!preg_match('/\[[^\]]+\]/u', $html), "{$page}: все поля в скобках заполнены");
            self::assertTrue(!str_contains($html, 'Черновик'), "{$page}: пометка черновика убрана");
        }
        self::assertTrue(str_contains((string) Legal::html('offer'), '771234567890') && !str_contains((string) Legal::html('offer'), 'ОГРНИП'), 'оферта: ИНН подставлен, пустой ОГРНИП не выводится');
        self::assertTrue(Legal::html('nope') === null, 'неизвестная страница');
        self::assertTrue(Legal::render('<script>x</script> **b**') === '<p>&lt;script&gt;x&lt;/script&gt; <b>b</b></p>', 'текст экранируется');
        foreach (['SELLER_NAME', 'SELLER_INN', 'SELLER_EMAIL'] as $k) {
            putenv($k);
        }
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('LegalTest: ' . $msg);
        }
    }
}
