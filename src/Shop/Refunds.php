<?php
declare(strict_types=1);

namespace Stain\Shop;

/**
 * Можно ли вернуть деньги за заказ и сколько (правила — docs/legal/refunds.md). Чистая логика.
 */
final class Refunds
{
    public const DAYS = 14;

    /**
     * @param array $order строка shop_orders (status, paid_at, amount_kop, item_code, refund_status)
     * @param array{owned?:bool, plus_until?:?string, pass_rewards?:bool} $ctx состояние игрока
     * @return array{ok:bool, amount:int, why:?string}
     */
    public static function quote(array $order, array $ctx, int $now): array
    {
        $no = static fn(string $why): array => ['ok' => false, 'amount' => 0, 'why' => $why];
        if (($order['status'] ?? '') !== 'paid') {
            return $no(($order['status'] ?? '') === 'refunded' ? 'Деньги уже возвращены' : 'Заказ не оплачен');
        }
        $rs = (string) ($order['refund_status'] ?? '');
        if ($rs === 'requested') {
            return $no('Заявка на возврат уже на рассмотрении');
        }
        if ($rs === 'declined') {
            return $no('В возврате отказано');
        }
        $paid = strtotime((string) ($order['paid_at'] ?? '')) ?: 0;
        if ($paid === 0 || $now - $paid > self::DAYS * 86400) {
            return $no('Прошло больше 14 дней после оплаты');
        }
        $price = (int) $order['amount_kop'];
        $it = Catalog::item((string) $order['item_code']);
        $kind = $it['kind'] ?? '';
        if ($kind === 'subscription') {
            $until = strtotime((string) ($ctx['plus_until'] ?? '')) ?: 0;
            $days = max(0, min((int) ($it['days'] ?? 30), (int) ceil(($until - $now) / 86400)));
            $amount = intdiv($price * $days, (int) ($it['days'] ?? 30));
            return $amount > 0 ? ['ok' => true, 'amount' => $amount, 'why' => null] : $no('Подписка уже закончилась');
        }
        if ($kind === 'pass') {
            return !empty($ctx['pass_rewards']) ? $no('Награды пропуска уже получены') : ['ok' => true, 'amount' => $price, 'why' => null];
        }
        if (in_array($kind, Catalog::SLOTS, true) && empty($ctx['owned'])) {
            return $no('Предмет уже передан другому игроку');
        }
        return ['ok' => true, 'amount' => $price, 'why' => null];
    }

    /** Сколько дней «Моностейн+» снять при возврате суммы $refund из цены $price. */
    public static function plusDays(int $refund, int $price, int $days): int
    {
        return $price > 0 ? (int) round($days * $refund / $price) : 0;
    }
}
