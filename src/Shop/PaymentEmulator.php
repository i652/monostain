<?php
declare(strict_types=1);

namespace Stain\Shop;

/**
 * Решение «банка» в эмуляторе платёжной страницы. Чистая логика, без БД.
 * Тестовые карты (как у настоящих провайдеров, номера свои):
 *   4111 1111 1111 1111 — успешная оплата;
 *   4000 0000 0000 0002 — отказ: недостаточно средств;
 *   4000 0000 0000 0069 — отказ: истёк срок действия карты;
 *   4000 0000 0000 3220 — нужен код 3-D Secure: 123456 — успех, другой — отказ;
 *   любая другая карта, проходящая проверку Луна, — успех.
 * СБП — успех («подтверждено в приложении банка»), «Отменить» — отмена.
 */
final class PaymentEmulator
{
    public const CARDS = [
        '4111111111111111' => 'Успешная оплата',
        '4000000000000002' => 'Отказ: недостаточно средств',
        '4000000000000069' => 'Отказ: истёк срок действия карты',
        '4000000000003220' => 'Нужен код 3-D Secure (123456)',
    ];
    public const CODE_3DS = '123456';

    /**
     * @param array{method?:string, card?:string, code?:string, success?:bool} $in
     * @return array{type:string, reason:?string, method:string}
     *   type: payment.succeeded | payment.failed | payment.cancelled | needs_3ds | invalid
     */
    public static function outcome(array $in): array
    {
        if (array_key_exists('success', $in) && !isset($in['method'])) {
            // Старый вызов: просто «оплатить» или «отменить».
            return ['type' => $in['success'] ? 'payment.succeeded' : 'payment.cancelled', 'reason' => null, 'method' => 'card'];
        }
        $method = (string) ($in['method'] ?? '');
        if ($method === 'cancel') {
            return ['type' => 'payment.cancelled', 'reason' => 'Оплата отменена покупателем', 'method' => 'card'];
        }
        if ($method === 'sbp') {
            return ['type' => 'payment.succeeded', 'reason' => null, 'method' => 'sbp'];
        }
        if ($method !== 'card') {
            return ['type' => 'invalid', 'reason' => 'Выберите способ оплаты', 'method' => 'card'];
        }
        $card = preg_replace('/\D/', '', (string) ($in['card'] ?? '')) ?? '';
        if (strlen($card) < 13 || strlen($card) > 19 || !self::luhn($card)) {
            return ['type' => 'invalid', 'reason' => 'Проверьте номер карты', 'method' => 'card'];
        }
        return match ($card) {
            '4000000000000002' => ['type' => 'payment.failed', 'reason' => 'Недостаточно средств на карте', 'method' => 'card'],
            '4000000000000069' => ['type' => 'payment.failed', 'reason' => 'Истёк срок действия карты', 'method' => 'card'],
            '4000000000003220' => !isset($in['code']) || (string) $in['code'] === ''
                ? ['type' => 'needs_3ds', 'reason' => null, 'method' => 'card']
                : ((string) $in['code'] === self::CODE_3DS
                    ? ['type' => 'payment.succeeded', 'reason' => null, 'method' => 'card']
                    : ['type' => 'payment.failed', 'reason' => 'Не пройдена проверка 3-D Secure', 'method' => 'card']),
            default => ['type' => 'payment.succeeded', 'reason' => null, 'method' => 'card'],
        };
    }

    public static function luhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($alt) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $alt = !$alt;
        }
        return $sum % 10 === 0;
    }
}
