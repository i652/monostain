<?php
declare(strict_types=1);

use Stain\Shop\PaymentEmulator;
use Stain\Shop\Refunds;

/** Эмулятор платёжной страницы (тестовые карты, СБП, 3-D Secure) и правила возврата. Без БД. */
final class PaymentTest
{
    public static function run(): void
    {
        $o = static fn(array $in): array => PaymentEmulator::outcome($in);
        self::eq($o(['method' => 'card', 'card' => '4111 1111 1111 1111'])['type'], 'payment.succeeded', 'карта 4111 проходит');
        $f = $o(['method' => 'card', 'card' => '4000000000000002']);
        self::eq($f['type'] . '|' . $f['reason'], 'payment.failed|Недостаточно средств на карте', 'недостаточно средств');
        self::eq($o(['method' => 'card', 'card' => '4000000000000069'])['reason'], 'Истёк срок действия карты', 'истёкшая карта');
        self::eq($o(['method' => 'card', 'card' => '4000000000003220'])['type'], 'needs_3ds', 'карта с 3-D Secure просит код');
        self::eq($o(['method' => 'card', 'card' => '4000000000003220', 'code' => '123456'])['type'], 'payment.succeeded', 'верный код 3-D Secure');
        self::eq($o(['method' => 'card', 'card' => '4000000000003220', 'code' => '000000'])['reason'], 'Не пройдена проверка 3-D Secure', 'неверный код');
        self::eq($o(['method' => 'card', 'card' => '4111111111111112'])['type'], 'invalid', 'номер не проходит проверку Луна');
        self::eq($o(['method' => 'card', 'card' => '5555555555554444'])['type'], 'payment.succeeded', 'другая верная карта проходит');
        $s = $o(['method' => 'sbp']);
        self::eq($s['type'] . '|' . $s['method'], 'payment.succeeded|sbp', 'СБП');
        self::eq($o(['method' => 'cancel'])['type'], 'payment.cancelled', 'отмена');
        self::eq($o(['success' => false])['type'], 'payment.cancelled', 'старый вызов: отмена');
        self::eq($o(['method' => 'cash'])['type'], 'invalid', 'неизвестный способ');
        foreach (array_keys(PaymentEmulator::CARDS) as $card) {
            self::eq($o(['method' => 'card', 'card' => (string) $card])['type'] !== 'invalid', true, "тестовая карта {$card} проходит проверку Луна");
        }

        $now = strtotime('2027-02-10 12:00:00 UTC');
        $paid = static fn(string $code, int $price, string $ago = '-2 days', array $extra = []): array => $extra + [
            'status' => 'paid', 'item_code' => $code, 'amount_kop' => $price, 'paid_at' => gmdate('c', strtotime($ago, $now)), 'refund_status' => null,
        ];
        $q = Refunds::quote($paid('token_star', 4900), ['owned' => true], $now);
        self::eq([$q['ok'], $q['amount']], [true, 4900], 'предмет в профиле: полный возврат');
        self::eq(Refunds::quote($paid('token_star', 4900), ['owned' => false], $now)['why'], 'Предмет уже передан другому игроку', 'передан обменом');
        self::eq(Refunds::quote($paid('token_star', 4900, '-15 days'), ['owned' => true], $now)['ok'], false, 'после 14 дней нельзя');
        self::eq(Refunds::quote($paid('token_star', 4900, '-1 day', ['refund_status' => 'requested']), ['owned' => true], $now)['ok'], false, 'повторная заявка');
        self::eq(Refunds::quote(['status' => 'failed'] + $paid('token_star', 4900), ['owned' => true], $now)['why'], 'Заказ не оплачен', 'неоплаченный заказ');
        $plus = Refunds::quote($paid('plus_30', 12900, '-10 days'), ['plus_until' => gmdate('c', $now + 20 * 86400)], $now);
        self::eq([$plus['ok'], $plus['amount']], [true, 8600], '«Моностейн+»: 20 из 30 дней');
        self::eq(Refunds::plusDays(8600, 12900, 30), 20, 'снять 20 дней подписки');
        self::eq(Refunds::quote($paid('plus_30', 12900), ['plus_until' => gmdate('c', $now - 60)], $now)['ok'], false, 'подписка закончилась');
        self::eq(Refunds::quote($paid('pass_s3', 24900), ['pass_rewards' => true], $now)['why'], 'Награды пропуска уже получены', 'пропуск с наградами');
        self::eq(Refunds::quote($paid('pass_s3', 24900), [], $now)['amount'], 24900, 'пропуск без наград');
    }

    private static function eq(mixed $got, mixed $want, string $msg): void
    {
        if ($got !== $want) {
            throw new \RuntimeException('PaymentTest: ' . $msg . ': ' . var_export($got, true));
        }
    }
}
