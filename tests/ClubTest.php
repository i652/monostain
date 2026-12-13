<?php
declare(strict_types=1);

use Stain\Services\ClubService;

/** Проверки названий и прав в клубах — чистые функции. */
final class ClubTest
{
    public static function run(): void
    {
        self::assertTrue(ClubService::validateName('  Северный   ветер ', 'св') === ['Северный ветер', 'СВ'], 'название и тег нормализуются');
        foreach ([['ab', 'AB'], ['Клуб<script>', 'AB'], ['Клуб', 'A'], ['Клуб', 'ABCDEF'], ['Клуб', 'A-B'], [str_repeat('я', 33), 'AB']] as [$n, $t]) {
            self::expectError(fn() => ClubService::validateName($n, $t), "отклоняется «{$n}» / {$t}");
        }
        self::expectError(fn() => ClubService::validateAbout('Заходите на t.me/club'), 'ссылки в описании запрещены');
        self::expectError(fn() => ClubService::validateAbout('см. https://x.y'), 'http-ссылки запрещены');
        self::assertTrue(ClubService::validateAbout(' Играем  по вечерам ') === 'Играем по вечерам', 'описание чистится');
        self::assertTrue(ClubService::canKick('owner', 'officer') && ClubService::canKick('owner', 'member'), 'владелец исключает всех');
        self::assertTrue(ClubService::canKick('officer', 'member') && !ClubService::canKick('officer', 'officer') && !ClubService::canKick('officer', 'owner'), 'офицер — только участников');
        // Коды приглашений: только безопасный алфавит.
        self::assertTrue(\Stain\Services\ReferralService::validCode('5e6ebeug') && !\Stain\Services\ReferralService::validCode('abc') && !\Stain\Services\ReferralService::validCode('ABCDEFGH') && !\Stain\Services\ReferralService::validCode('a/../bcd1'), 'проверка кода приглашения');
        self::assertTrue(!ClubService::canKick('member', 'member') && !ClubService::canKick('owner', 'owner'), 'участник не исключает, владельца не исключить');
    }

    private static function expectError(callable $fn, string $msg): void
    {
        try {
            $fn();
        } catch (\InvalidArgumentException) {
            return;
        }
        throw new \RuntimeException('ClubTest: ожидалась ошибка — ' . $msg);
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('ClubTest: ' . $msg);
        }
    }
}
