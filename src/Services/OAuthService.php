<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Config;
use Stain\Repositories\IdentityRepository;
use Stain\Repositories\UserRepository;

/**
 * Вход через VK ID и Яндекс ID: OAuth 2 с кодом авторизации и PKCE.
 * Провайдер включён, если задан его client_id в .env (VKID_CLIENT_ID, YANDEX_CLIENT_ID).
 * Состояние запроса (state, verifier, «привязать к аккаунту») хранится в подписанной cookie на 10 минут.
 * По email аккаунты не склеиваются: новый вход — новый игрок, привязка к существующему — только из профиля.
 */
final class OAuthService
{
    /** Сообщения, которые можно показать на /auth?error= (остальное не отражаем). */
    public const ERRORS = [
        'Вход устарел — попробуйте ещё раз',
        'Вход отменён',
        'Этот аккаунт уже привязан к другому игроку',
        'Не удалось войти — попробуйте ещё раз',
        'Этот способ входа не настроен',
    ];

    public const COOKIE = 'ms_oauth';
    private const TTL = 600;

    public const PROVIDERS = [
        'vk' => [
            'title' => 'VK ID',
            'env' => 'VKID',
            'authorize' => 'https://id.vk.ru/authorize',
            'token' => 'https://id.vk.ru/oauth2/auth',
            'userinfo' => 'https://id.vk.ru/oauth2/user_info',
            'scope' => 'vkid.personal_info email',
        ],
        'yandex' => [
            'title' => 'Яндекс ID',
            'env' => 'YANDEX',
            'authorize' => 'https://oauth.yandex.ru/authorize',
            'token' => 'https://oauth.yandex.ru/token',
            'userinfo' => 'https://login.yandex.ru/info?format=json',
            'scope' => 'login:info login:email',
        ],
    ];

    /** @var callable(string $method, string $url, array $form, array $headers): array{0:int,1:string} */
    private $http;

    public function __construct(
        private readonly UserRepository $users,
        private readonly IdentityRepository $identities,
        private readonly string $secret,
        ?callable $http = null
    ) {
        $this->http = $http ?? [self::class, 'curl'];
    }

    /** @return list<array{code:string,title:string}> включённые провайдеры */
    public static function enabled(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $code => $p) {
            if (Config::get($p['env'] . '_CLIENT_ID', '') !== '') {
                $out[] = ['code' => $code, 'title' => $p['title']];
            }
        }
        return $out;
    }

    public static function redirectUri(string $provider): string
    {
        return rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/') . '/auth/oauth/' . $provider . '/callback';
    }

    /**
     * Начало входа: адрес провайдера и значение cookie состояния.
     * @return array{url:string,cookie:string}
     */
    public function start(string $provider, ?int $linkUserId, string $back, ?int $now = null): array
    {
        $p = $this->provider($provider);
        $state = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $query = [
            'response_type' => 'code',
            'client_id' => Config::get($p['env'] . '_CLIENT_ID', ''),
            'redirect_uri' => self::redirectUri($provider),
            'state' => $state,
            'scope' => $p['scope'],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ];
        $payload = ['p' => $provider, 's' => $state, 'v' => $verifier, 'l' => $linkUserId, 'b' => self::safeBack($back), 'e' => ($now ?? time()) + self::TTL];
        return ['url' => $p['authorize'] . '?' . http_build_query($query), 'cookie' => $this->sign($payload)];
    }

    /**
     * Возврат от провайдера: проверка state, обмен кода, профиль, поиск или создание игрока.
     * @return array{user:array,created:bool,linked:bool,back:string}
     */
    public function finish(string $provider, array $query, string $cookie, ?int $now = null): array
    {
        $p = $this->provider($provider);
        $st = $this->verify($cookie);
        if ($st === null || ($st['p'] ?? '') !== $provider || (int) ($st['e'] ?? 0) < ($now ?? time())) {
            throw new \InvalidArgumentException('Вход устарел — попробуйте ещё раз');
        }
        if (!hash_equals((string) $st['s'], (string) ($query['state'] ?? ''))) {
            throw new \InvalidArgumentException('Вход устарел — попробуйте ещё раз');
        }
        if (($query['error'] ?? '') !== '' || ($query['code'] ?? '') === '') {
            throw new \InvalidArgumentException('Вход отменён');
        }
        $profile = $this->fetchProfile($provider, $p, $query, (string) $st['v']);
        $back = (string) ($st['b'] ?? '/game/new');

        $existing = $this->identities->find($provider, $profile['subject']);
        $linkTo = isset($st['l']) && $st['l'] !== null ? (int) $st['l'] : null;
        if ($linkTo !== null) {
            if ($existing !== null && (int) $existing['user_id'] !== $linkTo) {
                throw new \InvalidArgumentException('Этот аккаунт уже привязан к другому игроку');
            }
            $this->identities->link($provider, $profile['subject'], $linkTo);
            $user = $this->users->findById($linkTo);
            return ['user' => $user ?? [], 'created' => false, 'linked' => true, 'back' => '/profile'];
        }
        if ($existing !== null) {
            $user = $this->users->findById((int) $existing['user_id']);
            if ($user !== null) {
                return ['user' => $user, 'created' => false, 'linked' => false, 'back' => $back];
            }
        }
        $email = $profile['email'];
        if ($email === null || !filter_var($email, FILTER_VALIDATE_EMAIL) || $this->users->findByEmail($email) !== null) {
            $email = $provider . '-' . preg_replace('/[^a-z0-9]/i', '', $profile['subject']) . '@oauth.monostain.invalid';
        }
        $user = $this->users->create(strtolower($email), password_hash(bin2hex(random_bytes(24)), PASSWORD_ARGON2ID), 'player', $this->freeNickname($profile['name'], $provider));
        $this->identities->link($provider, $profile['subject'], (int) $user['id']);
        return ['user' => $user, 'created' => true, 'linked' => false, 'back' => $back];
    }

    /** @return array{subject:string,email:?string,name:string} */
    private function fetchProfile(string $code, array $p, array $query, string $verifier): array
    {
        $env = $p['env'];
        $form = [
            'grant_type' => 'authorization_code',
            'code' => (string) $query['code'],
            'code_verifier' => $verifier,
            'client_id' => Config::get($env . '_CLIENT_ID', ''),
            'redirect_uri' => self::redirectUri($code),
        ];
        if ($code === 'vk') {
            $form['device_id'] = (string) ($query['device_id'] ?? '');
            $form['state'] = (string) ($query['state'] ?? '');
        } elseif (Config::get($env . '_CLIENT_SECRET', '') !== '') {
            $form['client_secret'] = Config::get($env . '_CLIENT_SECRET', '');
        }
        [$status, $body] = ($this->http)('POST', $p['token'], $form, []);
        $tok = json_decode($body, true);
        $access = is_array($tok) ? (string) ($tok['access_token'] ?? '') : '';
        if ($status !== 200 || $access === '') {
            \Stain\Log::warning('oauth: обмен кода', ['provider' => $code, 'status' => $status]);
            throw new \InvalidArgumentException('Не удалось войти — попробуйте ещё раз');
        }
        if ($code === 'vk') {
            [$status, $body] = ($this->http)('POST', $p['userinfo'], ['access_token' => $access, 'client_id' => $form['client_id']], []);
            $u = json_decode($body, true)['user'] ?? null;
            $subject = is_array($u) ? (string) ($u['user_id'] ?? '') : '';
            $name = is_array($u) ? trim((string) ($u['first_name'] ?? '') . ' ' . (string) ($u['last_name'] ?? '')) : '';
            $email = is_array($u) && ($u['email'] ?? '') !== '' ? (string) $u['email'] : null;
        } else {
            [$status, $body] = ($this->http)('GET', $p['userinfo'], [], ['Authorization: OAuth ' . $access]);
            $u = json_decode($body, true);
            $subject = is_array($u) ? (string) ($u['id'] ?? '') : '';
            $name = is_array($u) ? (string) ($u['display_name'] ?? $u['login'] ?? '') : '';
            $email = is_array($u) && ($u['default_email'] ?? '') !== '' ? (string) $u['default_email'] : null;
        }
        if ($status !== 200 || $subject === '') {
            \Stain\Log::warning('oauth: профиль', ['provider' => $code, 'status' => $status]);
            throw new \InvalidArgumentException('Не удалось войти — попробуйте ещё раз');
        }
        return ['subject' => $subject, 'email' => $email, 'name' => $name];
    }

    /** Ник из имени: допустимые символы, 3–32, свободный (с числом в конце при совпадении). */
    public function freeNickname(string $name, string $provider): string
    {
        $base = preg_replace('/[^a-zA-Z0-9_\x{0410}-\x{044F}\x{0451}\x{0401}]+/u', '_', trim($name)) ?? '';
        $base = trim(mb_substr($base, 0, 24), '_');
        if (mb_strlen($base) < 3) {
            $base = 'Игрок';
        }
        if ($this->users->isNicknameAvailable($base)) {
            return $base;
        }
        for ($i = 0; $i < 50; $i++) {
            $nick = $base . '_' . random_int(10, 9999);
            if ($this->users->isNicknameAvailable($nick)) {
                return $nick;
            }
        }
        return $provider . '_' . bin2hex(random_bytes(5));
    }

    public function linkedProviders(int $userId): array
    {
        return $this->identities->providersOf($userId);
    }

    private function provider(string $code): array
    {
        if (!isset(self::PROVIDERS[$code]) || Config::get(self::PROVIDERS[$code]['env'] . '_CLIENT_ID', '') === '') {
            throw new \InvalidArgumentException('Этот способ входа не настроен');
        }
        return self::PROVIDERS[$code];
    }

    public static function safeBack(string $back): string
    {
        return str_starts_with($back, '/') && !str_starts_with($back, '//') && !str_contains($back, '\\') ? $back : '/game/new';
    }

    private function sign(array $payload): string
    {
        $data = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        return $data . '.' . hash_hmac('sha256', $data, $this->secret . '|oauth');
    }

    private function verify(string $cookie): ?array
    {
        $parts = explode('.', $cookie);
        if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', $parts[0], $this->secret . '|oauth'), $parts[1])) {
            return null;
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    /** @return array{0:int,1:string} */
    public static function curl(string $method, string $url, array $form, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, is_string($body) ? $body : ''];
    }
}
