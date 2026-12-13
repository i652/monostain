<?php
declare(strict_types=1);

namespace Stain\Game;

/**
 * Проверяемо честные кубики (commit–reveal).
 *
 * В начале партии игрокам показывается sha256(seed). Каждый бросок i вычисляется как
 * HMAC-SHA256(seed, "<i>:<k>") с отбрасыванием смещения. После окончания партии seed раскрывается,
 * и любой может пересчитать все броски по номеру.
 */
final class FairDice
{
    public static function newSeed(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function commitment(string $seed): string
    {
        return hash('sha256', $seed);
    }

    /** Возвращает значение 1..$sides для броска с номером $n и кубика $k. */
    public static function die(string $seed, int $n, int $k, int $sides = 6): int
    {
        for ($attempt = 0; ; $attempt++) {
            $h = hash_hmac('sha256', "{$n}:{$k}:{$attempt}", $seed, true);
            $v = unpack('N', substr($h, 0, 4))[1];
            $limit = intdiv(0xFFFFFFFF, $sides) * $sides;
            if ($v < $limit) {
                return ($v % $sides) + 1;
            }
        }
    }
}
