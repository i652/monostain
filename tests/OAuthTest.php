<?php
declare(strict_types=1);

use Stain\Repositories\IdentityRepository;
use Stain\Repositories\UserRepository;
use Stain\Services\OAuthService;

/** Вход через VK ID / Яндекс ID: PKCE и state, создание игрока, повторный вход, привязка, защита от подмены. */
final class OAuthTest
{
    public static function run(): void
    {
        putenv('VKID_CLIENT_ID=vk-app');
        putenv('YANDEX_CLIENT_ID=ya-app');
        $_ENV['VKID_CLIENT_ID'] = 'vk-app';
        $_ENV['YANDEX_CLIENT_ID'] = 'ya-app';
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE NOT NULL, password_hash TEXT NOT NULL, role TEXT NOT NULL, nickname TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $pdo->exec("CREATE TABLE user_identities (provider TEXT, subject TEXT, user_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (provider, subject))");
        $users = new UserRepository($pdo);
        $users->create('ivan@example.com', 'x', 'player', 'Иван_Петров');

        $calls = [];
        $profile = ['user_id' => '777', 'first_name' => 'Иван', 'last_name' => 'Петров', 'email' => 'ivan@example.com'];
        $http = static function (string $method, string $url, array $form, array $headers) use (&$calls, &$profile): array {
            $calls[] = [$method, $url, $form, $headers];
            if (str_contains($url, 'oauth2/auth') || str_ends_with($url, '/token')) {
                return [200, json_encode(['access_token' => 'AT'])];
            }
            if (str_contains($url, 'user_info')) {
                return [200, json_encode(['user' => $profile])];
            }
            return [200, json_encode(['id' => 'ya-1', 'display_name' => 'Ya', 'default_email' => 'ya@example.com'])];
        };
        $svc = new OAuthService($users, new IdentityRepository($pdo), 'secret-secret-secret-secret-secret-1', $http);

        $s = $svc->start('vk', null, '//evil.example/');
        parse_str((string) parse_url($s['url'], PHP_URL_QUERY), $q);
        self::assertTrue(str_starts_with($s['url'], 'https://id.vk.ru/authorize?') && $q['code_challenge_method'] === 'S256' && strlen($q['code_challenge']) === 43, 'PKCE в адресе входа');
        self::expectFail(fn() => $svc->finish('vk', ['state' => 'other', 'code' => 'c', 'device_id' => 'd'], $s['cookie']), 'чужой state');
        self::expectFail(fn() => $svc->finish('vk', ['state' => $q['state'], 'code' => 'c'], $s['cookie'] . 'x'), 'подделанная cookie');
        self::expectFail(fn() => $svc->finish('yandex', ['state' => $q['state'], 'code' => 'c'], $s['cookie']), 'cookie другого провайдера');
        self::expectFail(fn() => $svc->finish('vk', ['state' => $q['state'], 'code' => 'c'], $s['cookie'], time() + 3600), 'просроченный вход');

        $r = $svc->finish('vk', ['state' => $q['state'], 'code' => 'c', 'device_id' => 'dev1'], $s['cookie']);
        self::assertTrue($r['created'] && $r['back'] === '/game/new', 'новый игрок, возврат только на свой сайт');
        self::assertTrue($r['user']['email'] !== 'ivan@example.com' && str_ends_with($r['user']['email'], '@oauth.monostain.invalid'), 'занятая почта не склеивает аккаунты');
        self::assertTrue($r['user']['nickname'] !== 'Иван_Петров' && str_starts_with($r['user']['nickname'], 'Иван_Петров_'), 'ник свободный');
        $tokenCall = $calls[0][2];
        self::assertTrue($tokenCall['code_verifier'] !== '' && $tokenCall['device_id'] === 'dev1' && $tokenCall['client_id'] === 'vk-app', 'обмен кода с verifier и device_id');

        $s2 = $svc->start('vk', null, '/rating');
        parse_str((string) parse_url($s2['url'], PHP_URL_QUERY), $q2);
        $r2 = $svc->finish('vk', ['state' => $q2['state'], 'code' => 'c2', 'device_id' => 'dev1'], $s2['cookie']);
        self::assertTrue(!$r2['created'] && (int) $r2['user']['id'] === (int) $r['user']['id'] && $r2['back'] === '/rating', 'повторный вход — тот же игрок');

        // Привязка Яндекса к первому игроку и запрет перепривязки VK к другому.
        $s3 = $svc->start('yandex', 1, '/');
        parse_str((string) parse_url($s3['url'], PHP_URL_QUERY), $q3);
        $r3 = $svc->finish('yandex', ['state' => $q3['state'], 'code' => 'c3'], $s3['cookie']);
        self::assertTrue($r3['linked'] && $svc->linkedProviders(1) === ['yandex'], 'Яндекс привязан');
        $last = end($calls);
        self::assertTrue($last[3] === ['Authorization: OAuth AT'], 'профиль Яндекса — токен в заголовке');
        $s4 = $svc->start('vk', 1, '/');
        parse_str((string) parse_url($s4['url'], PHP_URL_QUERY), $q4);
        self::expectFail(fn() => $svc->finish('vk', ['state' => $q4['state'], 'code' => 'c4', 'device_id' => 'd'], $s4['cookie']), 'VK уже у другого игрока');

        self::assertTrue($svc->freeNickname('!!', 'vk') === 'Игрок', 'короткое имя — «Игрок»');
        self::assertTrue(OAuthService::safeBack('https://evil') === '/game/new' && OAuthService::safeBack('/shop') === '/shop', 'возврат только на свой сайт');
        putenv('VKID_CLIENT_ID');
        putenv('YANDEX_CLIENT_ID');
        unset($_ENV['VKID_CLIENT_ID'], $_ENV['YANDEX_CLIENT_ID']);
        self::assertTrue(OAuthService::enabled() === [], 'без ключей вход через соцсети выключен');
    }

    private static function expectFail(callable $fn, string $msg): void
    {
        try {
            $fn();
        } catch (\InvalidArgumentException) {
            return;
        }
        throw new \RuntimeException('OAuthTest: ожидалась ошибка — ' . $msg);
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('OAuthTest: ' . $msg);
        }
    }
}
