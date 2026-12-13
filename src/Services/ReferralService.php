<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Repositories\ReferralRepository;

/**
 * Приглашение друзей: личная ссылка /r/КОД. Новичок, пришедший по ссылке в течение 30 дней, привязывается к пригласившему.
 * Когда новичок доиграет 3 партии (от 5 кругов), оба получают опыт сезона и рамку «Друг».
 * Против накрутки: только новые аккаунты (привязка в первые 10 минут после регистрации), не себя, до 10 наград в 30 дней.
 */
final class ReferralService
{
    public const COOKIE = 'ms_ref';
    public const GAMES_NEEDED = 3;
    public const MIN_ROUNDS = 5;
    public const XP = 150;
    public const ITEM = 'frame_friend';
    public const MONTHLY_CAP = 10;
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(
        private readonly ReferralRepository $repo,
        private readonly ShopService $shop,
    ) {}

    public static function validCode(string $code): bool
    {
        return preg_match('/^[a-z2-9]{6,12}$/', $code) === 1;
    }

    /** Личный код (создаётся при первом обращении). */
    public function codeFor(int $userId): string
    {
        $code = $this->repo->codeOf($userId);
        for ($try = 0; $code === null && $try < 10; $try++) {
            $new = '';
            for ($i = 0; $i < 8; $i++) {
                $new .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            if ($this->repo->setCode($userId, $new)) {
                $code = $new;
            } else {
                $code = $this->repo->codeOf($userId);
            }
        }
        if ($code === null) {
            throw new \RuntimeException('Не удалось выдать код приглашения');
        }
        return $code;
    }

    /** После регистрации: привязать к пригласившему по коду из cookie. */
    public function attach(int $newUserId, string $code): bool
    {
        if (!self::validCode($code)) {
            return false;
        }
        $referrer = $this->repo->userByCode($code);
        if ($referrer === null || $referrer === $newUserId) {
            return false;
        }
        if (time() - $this->repo->createdAt($newUserId) > 600) {
            return false; // только свежая регистрация
        }
        return $this->repo->attach($newUserId, $referrer);
    }

    /** Вызывается в конце партии для каждого человека: не пора ли наградить. */
    public function checkReward(int $userId): bool
    {
        $pdo = $this->repo->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $ref = $this->repo->pendingFor($userId);
            $done = false;
            if ($ref !== null && $this->repo->qualifiedGames($userId, self::MIN_ROUNDS) >= self::GAMES_NEEDED) {
                $this->repo->markRewarded($userId);
                $referrer = (int) $ref['referrer_id'];
                $this->shop->awardTournament($userId, self::XP, self::ITEM);
                // Пригласивший получает награду не больше MONTHLY_CAP раз в 30 дней (с учётом этой).
                if ($this->repo->rewardedThisMonth($referrer) <= self::MONTHLY_CAP) {
                    $this->shop->awardTournament($referrer, self::XP, self::ITEM);
                }
                $done = true;
            }
            if ($own) {
                $pdo->commit();
            }
            return $done;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function view(int $userId, string $baseUrl): array
    {
        $code = $this->codeFor($userId);
        return ['url' => rtrim($baseUrl, '/') . '/r/' . $code, 'games' => self::GAMES_NEEDED, 'rounds' => self::MIN_ROUNDS, 'xp' => self::XP]
            + $this->repo->stats($userId);
    }
}
