<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\I18n;

use Stain\Config;
use Stain\Log;
use Stain\Push\WebPush;
use Stain\Repositories\PushRepository;

/**
 * Уведомления Web Push: «ваш ход» (если игрок ушёл с сайта) и «друг зовёт за стол».
 * Отправка — из bin/tick.php (deliverDue), не в запросе игрока.
 */
final class PushService
{
    /** Через сколько секунд после начала хода слать «ваш ход», если игрок так и не появился. */
    public const TURN_DELAY = 20;
    /** Не чаще раза в 5 минут на одну партию. */
    public const TURN_COOLDOWN = 300;

    /** Службы push браузеров: адрес подписки обязан вести к ним (иначе сервер можно заставить стучаться куда угодно). */
    private const HOSTS = ['fcm.googleapis.com', 'web.push.apple.com'];
    private const HOST_SUFFIXES = ['.push.services.mozilla.com', '.notify.windows.com', '.push.apple.com'];

    private ?WebPush $wp = null;

    public function __construct(private readonly PushRepository $repo)
    {
        $pub = Config::get('VAPID_PUBLIC_KEY', '');
        $pem = base64_decode(Config::get('VAPID_PRIVATE_PEM', ''), true);
        if ($pub !== '' && is_string($pem) && $pem !== '') {
            $this->wp = new WebPush($pub, $pem, rtrim(Config::get('APP_URL', 'https://localhost'), '/'));
        }
    }

    public function enabled(): bool
    {
        return $this->wp !== null;
    }

    public static function allowedEndpoint(string $url): bool
    {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || !isset($p['host']) || isset($p['port']) || isset($p['user'])) {
            return false;
        }
        $host = strtolower($p['host']);
        if (in_array($host, self::HOSTS, true)) {
            return true;
        }
        foreach (self::HOST_SUFFIXES as $s) {
            if (str_ends_with($host, $s)) {
                return true;
            }
        }
        return false;
    }

    public function subscribe(array $actor, string $endpoint, string $p256dh, string $auth): void
    {
        if (!$this->enabled()) {
            throw new \InvalidArgumentException('Уведомления на сервере не настроены');
        }
        if (strlen($endpoint) > 1000 || !self::allowedEndpoint($endpoint)) {
            throw new \InvalidArgumentException('Неизвестная служба уведомлений');
        }
        if (strlen(WebPush::unb64u($p256dh)) !== 65 || strlen(WebPush::unb64u($auth)) !== 16) {
            throw new \InvalidArgumentException('Некорректные ключи подписки');
        }
        if ($this->repo->countFor((int) $actor['sub']) >= 10) {
            throw new \InvalidArgumentException('Слишком много устройств с уведомлениями');
        }
        $this->repo->save((int) $actor['sub'], $endpoint, $p256dh, $auth);
    }

    public function unsubscribe(array $actor, string $endpoint): void
    {
        $this->repo->delete((int) $actor['sub'], $endpoint);
    }

    /** @param list<int> $userIds — игроки, от которых ждут хода в партии */
    public function queueTurn(array $userIds, string $gameId): void
    {
        if (!$this->enabled()) {
            return;
        }
        foreach ($this->repo->subscribedAmong($userIds) as $uid) {
            $this->repo->enqueue($uid, 'turn', $gameId, [], self::TURN_DELAY);
        }
    }

    public function queueInvite(int $userId, string $gameId, string $from, string $url): void
    {
        if (!$this->enabled() || $this->repo->subscribedAmong([$userId]) === []) {
            return;
        }
        $this->repo->enqueue($userId, 'invite', $gameId, ['from' => $from, 'url' => $url], 0);
    }

    /** Разослать созревшее. $stillMyTurn(userId, gameId) — ход всё ещё за игроком. */
    public function deliverDue(callable $stillMyTurn, int $limit = 50): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $sent = 0;
        foreach ($this->repo->takeDue($limit) as $row) {
            $uid = (int) $row['user_id'];
            $ref = (string) $row['ref'];
            $lang = in_array($row['lang'] ?? 'ru', I18n::LANGS, true) ? (string) $row['lang'] : 'ru';
            $payload = is_string($row['payload']) ? (json_decode($row['payload'], true) ?: []) : (array) $row['payload'];
            if (in_array($row['online'], [true, 't', '1', 1], true) && $row['kind'] === 'turn') {
                continue; // игрок на сайте — ему хватит звука и вкладки
            }
            if ($row['kind'] === 'turn') {
                if (!$stillMyTurn($uid, $ref) || !$this->repo->markSent($uid, 'turn', $ref, self::TURN_COOLDOWN)) {
                    continue;
                }
                $msg = ['title' => I18n::t('Ваш ход', [], $lang), 'body' => I18n::t('Соперники ждут — вернитесь в партию.', [], $lang), 'url' => '/game/' . $ref, 'tag' => 'turn-' . $ref];
            } elseif ($row['kind'] === 'invite') {
                if (!$this->repo->markSent($uid, 'invite', $ref, 3600)) {
                    continue;
                }
                $msg = ['title' => I18n::t('Зовут за стол', [], $lang), 'body' => I18n::t('{from} приглашает сыграть.', ['from' => (string) ($payload['from'] ?? I18n::t('Друг', [], $lang))], $lang), 'url' => (string) ($payload['url'] ?? '/game/' . $ref), 'tag' => 'invite-' . $ref];
            } else {
                continue;
            }
            foreach ($this->repo->subscriptionsFor($uid) as $sub) {
                try {
                    $code = $this->wp->send($sub, $msg);
                } catch (\Throwable $e) {
                    Log::exception($e, 'push: отправка');
                    continue;
                }
                if ($code === 404 || $code === 410) {
                    $this->repo->deleteById((int) $sub['id']); // браузер отписался
                } elseif ($code >= 200 && $code < 300) {
                    $sent++;
                } else {
                    Log::warning('push: служба ответила', ['code' => $code, 'host' => parse_url((string) $sub['endpoint'], PHP_URL_HOST)]);
                }
            }
        }
        return $sent;
    }
}
