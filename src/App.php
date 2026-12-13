<?php
declare(strict_types=1);

namespace Stain;

use Stain\Auth\Jwt;
use Stain\Http\ApiErrorMapper;
use Stain\Http\PublicDocumentHeaders;
use Stain\Http\Router;
use Stain\Repositories\CategoryRepository;
use Stain\Repositories\GameRepository;
use Stain\Repositories\MediaRepository;
use Stain\Repositories\PostRepository;
use Stain\Repositories\UserRepository;
use Stain\Services\AuthService;
use Stain\Services\GameService;
use Stain\Services\ShopService;
use Stain\Repositories\ShopRepository;
use Stain\Services\MediaService;
use Stain\Services\PostService;
use Stain\Util\HtmlPublicContent;
use Throwable;

final class App
{
    use AppRouteRegistration;

    private ?AuthService $authService = null;
    private ?PostService $postService = null;
    private ?MediaService $mediaService = null;
    private ?GameService $gameService = null;
    private ?ShopService $shopService = null;
    private ?\Stain\Services\FriendService $friendService = null;
    private ?\Stain\Services\MatchService $matchService = null;
    private ?\Stain\Services\TournamentService $tournamentService = null;
    private ?\Stain\Services\ClubService $clubService = null;
    private ?\Stain\Services\ReferralService $referralService = null;
    private ?\Stain\Services\OAuthService $oauthService = null;
    private ?\Stain\Services\ModerationService $moderationService = null;
    private ?\Stain\Services\ItemTradeService $itemTradeService = null;
    private ?\Stain\Services\PushService $pushService = null;
    private ?\Stain\Http\RateLimiter $rateLimiter = null;
    private ?CategoryRepository $categoryRepository = null;
    private ?UserRepository $userRepository = null;
    private Jwt $jwt;
    private ?string $bootError = null;

    public function __construct()
    {
        $jwtSecret = (string) Config::get('JWT_SECRET', '');
        if (strlen($jwtSecret) < 32 || $jwtSecret === 'change-me') {
            if (Config::get('APP_ENV', 'prod') !== 'dev') {
                throw new \RuntimeException('JWT_SECRET не задан или слишком короткий (нужно не меньше 32 символов)');
            }
            $jwtSecret = 'dev-secret-change-me-dev-secret-change-me';
        }
        $this->jwt = new Jwt($jwtSecret);
        try {
            $pdo = Database::pdo();
            $ttl = (int) Config::get('JWT_TTL_SECONDS', '3600');
            $this->userRepository = new UserRepository($pdo);
            $this->authService = new AuthService($this->userRepository, $this->jwt, $ttl);
            $this->categoryRepository = new CategoryRepository($pdo);
            $mediaRepository = new MediaRepository($pdo);
            $postRepository = new PostRepository($pdo);
            $gameRepository = new GameRepository($pdo);
            $this->postService = new PostService($postRepository, $this->categoryRepository, $mediaRepository);
            $this->mediaService = new MediaService($mediaRepository, $postRepository);
            $this->shopService = new ShopService(new ShopRepository($pdo));
            $this->rateLimiter = new \Stain\Http\RateLimiter($pdo);
            $this->moderationService = new \Stain\Services\ModerationService(new \Stain\Repositories\ModerationRepository($pdo), $gameRepository);
            $this->gameService = new GameService($gameRepository, $this->userRepository, $this->shopService, $this->moderationService);
            $this->pushService = new \Stain\Services\PushService(new \Stain\Repositories\PushRepository($pdo));
            $this->gameService->setPush($this->pushService);
            $friendRepository = new \Stain\Repositories\FriendRepository($pdo);
            $this->friendService = new \Stain\Services\FriendService($friendRepository, $this->userRepository, $this->gameService);
            $this->itemTradeService = new \Stain\Services\ItemTradeService(new \Stain\Repositories\ItemTradeRepository($pdo), $friendRepository);
            $clubRepository = new \Stain\Repositories\ClubRepository($pdo);
            $this->clubService = new \Stain\Services\ClubService($clubRepository, $gameRepository, $this->shopService);
            $this->oauthService = new \Stain\Services\OAuthService($this->userRepository, new \Stain\Repositories\IdentityRepository($pdo), $jwtSecret);
            $this->referralService = new \Stain\Services\ReferralService(new \Stain\Repositories\ReferralRepository($pdo), $this->shopService);
            $this->gameService->setReferrals($this->referralService);
            $this->gameService->setAchievements(new \Stain\Repositories\AchievementRepository($pdo));
            $this->gameService->setClubTags(static fn(array $ids): array => $clubRepository->tagsFor($ids));
            $this->tournamentService = new \Stain\Services\TournamentService(new \Stain\Repositories\TournamentRepository($pdo), $this->gameService, $this->shopService);
            $this->tournamentService->setModeration($this->moderationService);
            $this->matchService = new \Stain\Services\MatchService(new \Stain\Repositories\MatchRepository($pdo), $gameRepository, $this->userRepository, $this->gameService);
            // No background worker/cron: promote scheduled posts on requests.
            $this->postService->promoteScheduled();
        } catch (Throwable $e) {
            Log::exception($e, 'сбой запуска приложения');
            $this->bootError = $this->translateErrorMessage($e->getMessage());
        }
    }

    public function run(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        if ($this->bootError !== null) {
            if (str_starts_with($path, '/api/')) {
                $this->respondJson(['error' => $this->bootError, 'code' => 'BOOT_ERROR'], 503);
                return;
            }
            http_response_code(503);
            $title = 'Сервис временно недоступен';
            $description = $this->bootError;
            $viewer = null;
            require dirname(__DIR__) . '/templates/error.php';
            return;
        }

        if (!headers_sent()) {
            header('X-Request-Id: ' . Log::requestId());
        }
        try {
            $this->guardRequest($method, $path);
            $router = new Router();
            $this->registerHttpRoutes($router);
            if ($router->dispatch($method, $path)) {
                return;
            }

            if (str_starts_with($path, '/api/')) {
                $this->respondJson(['error' => 'Not found', 'code' => 'NOT_FOUND'], 404);

                return;
            }
            http_response_code(404);
            $title = '404 - Stain';
            $description = 'Запрошенная страница не найдена';
            $viewer = $this->getCurrentUser();
            require dirname(__DIR__) . '/templates/404.php';

            return;
        } catch (Throwable $e) {
            if ($e instanceof \PDOException || $e instanceof \Error) {
                Log::exception($e, 'ошибка страницы');
            }
            $status = ($e instanceof \InvalidArgumentException) ? 422 : (($e->getMessage() === 'Unauthorized') ? 401 : (($e->getMessage() === 'Forbidden') ? 403 : 400));
            if (str_starts_with($path, '/api/')) {
                [$apiStatus, $payload] = ApiErrorMapper::fromThrowable($e);
                $this->respondJson($payload, $apiStatus);
                return;
            }
            if ($method === 'POST') {
                // Возвращаем только на свой сайт: чужой Referer не превращаем в открытый редирект.
                $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
                $refHost = strtolower((string) (parse_url($ref, PHP_URL_HOST) ?? '') . (parse_url($ref, PHP_URL_PORT) ? ':' . parse_url($ref, PHP_URL_PORT) : ''));
                $back = $ref !== '' && $refHost === strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')) ? $ref : '/';
                $sep = str_contains($back, '?') ? '&' : '?';
                header('Location: ' . $back . $sep . 'error=' . rawurlencode($this->translateErrorMessage($e->getMessage())));
                exit();
            }
            http_response_code($status);
            $title = 'Ошибка';
            $description = $this->translateErrorMessage($e->getMessage());
            $viewer = $this->getCurrentUser();
            require dirname(__DIR__) . '/templates/404.php';
        }
    }

    /**
     * Защита до маршрутизации: CSRF для запросов с cookie и ограничение частоты.
     */
    private function guardRequest(string $method, string $path): void
    {
        $unsafe = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
        $isWebhook = str_starts_with($path, '/api/v1/payments/webhook/');
        $bearer = preg_match('/^Bearer\s+\S+/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '')) === 1;
        if ($unsafe && !$isWebhook && !$bearer && !$this->isSameOrigin()) {
            throw new \Stain\Exceptions\CsrfException();
        }
        if ($this->rateLimiter === null) {
            return;
        }
        // [метод, путь, лимит, окно в секундах, ключ: user | ip]
        $rules = [
            ['POST', '#^(/auth/login|/api/v1/auth/login)$#', 10, 300, 'ip'],
            ['POST', '#^(/auth/register|/api/v1/auth/register)$#', 5, 3600, 'ip'],
            ['POST', '#^/feedback$#', 5, 600, 'ip'],
            ['POST', '#^/api/v1/game/[a-f0-9-]{36}/commands$#', 40, 10, 'user'],
            ['POST', '#^/api/v1/game/[a-f0-9-]{36}/chat$#', 8, 15, 'user'],
            ['GET', '#^/api/v1/game/[a-f0-9-]{36}/state$#', 40, 10, 'user'],
            ['POST', '#^/api/v1/game(/quick|/join|/[a-f0-9-]{36}/(join|start|leave|invites))?$#', 20, 60, 'user'],
            ['POST', '#^/api/v1/shop/orders$#', 10, 60, 'user'],
            ['POST', '#^/api/v1/pay/emulator/#', 10, 60, 'user'],
            ['POST', '#^/api/v1/boards/simulate$#', 6, 60, 'user'],
            ['POST', '#^/api/v1/payments/webhook/#', 300, 60, 'ip'],
            ['POST', '#^/api/v1/friends(/|$)#', 20, 60, 'user'],
            ['POST', '#^/api/v1/match$#', 20, 60, 'user'],
            ['GET', '#^/api/v1/match$#', 40, 60, 'user'],
            ['POST', '#^/api/v1/reports$#', 10, 3600, 'user'],
            ['POST', '#^/api/v1/shop/streak$#', 10, 60, 'user'],
            ['POST', '#^/api/v1/trades(/|$)#', 20, 60, 'user'],
            ['POST', '#^/api/v1/tournaments(/|$)#', 20, 60, 'user'],
            ['POST', '#^/api/v1/clubs(/|$)#', 30, 60, 'user'],
            ['POST', '#^/api/v1/push/#', 10, 60, 'user'],
            ['POST', '#^/api/v1/moderation/sanctions/[0-9]+/appeal$#', 5, 3600, 'user'],
        ];
        foreach ($rules as $i => [$m, $re, $limit, $window, $scope]) {
            if ($m === $method && preg_match($re, $path) === 1) {
                $who = $scope === 'user' ? ($this->currentUserIdQuiet() ?? 'ip:' . $this->clientIp()) : 'ip:' . $this->clientIp();
                $this->rateLimiter->hit("r{$i}:{$who}", $limit, $window);
            }
        }
    }

    /** Origin/Referer должны совпадать с нашим хостом. Без обоих заголовков — не браузер, CSRF невозможен. */
    private function isSameOrigin(): bool
    {
        $allowed = [strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''))];
        $appUrl = (string) Config::get('APP_URL', '');
        if ($appUrl !== '') {
            $p = parse_url($appUrl);
            if (isset($p['host'])) {
                $allowed[] = strtolower($p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
            }
        }
        foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
            $v = (string) ($_SERVER[$h] ?? '');
            if ($v === '' || $v === 'null' && $h === 'HTTP_REFERER') {
                continue;
            }
            $p = parse_url($v);
            if (!isset($p['host'])) {
                return false;
            }
            return in_array(strtolower($p['host'] . (isset($p['port']) ? ':' . $p['port'] : '')), $allowed, true);
        }
        return true;
    }

    private function currentUserIdQuiet(): ?string
    {
        try {
            return 'u:' . (int) $this->requireAuth()['sub'];
        } catch (\Throwable) {
            return null;
        }
    }

    private function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    private function requireAuth(): array
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            $claims = $this->jwt->verify($matches[1]);
            if ($claims !== null && isset($claims['sub'], $claims['role'])) {
                return $claims;
            }
        }

        $token = $_COOKIE['stain_auth'] ?? '';
        if ($token !== '') {
            $claims = $this->jwt->verify($token);
            if ($claims !== null && isset($claims['sub'], $claims['role'])) {
                return $claims;
            }
        }

        throw new \RuntimeException('Unauthorized');
    }

    private function jsonInput(): array
    {
        $raw = file_get_contents('php://input');
        $decoded = json_decode($raw ?: '{}', true);
        return is_array($decoded) ? $decoded : [];
    }

    /** Проверка живости для мониторинга: БД отвечает, cron недавно шагал партии. Без секретов и версий. */
    private function handleHealthApi(): void
    {
        $pdo = Database::pdo();
        $t = microtime(true);
        $pdo->query('SELECT 1')->fetchColumn();
        $dbMs = (int) round((microtime(true) - $t) * 1000);
        $overdue = (int) $pdo->query("SELECT COUNT(*) FROM games WHERE status = 'active' AND tick_at < NOW() - INTERVAL '2 minutes'")->fetchColumn();
        // Фоновые процессы: tick обязателен, ws — только если включён.
        $beats = (new \Stain\Services\StatusService($pdo))->heartbeats();
        $tickOk = !isset($beats['tick']) || !$beats['tick']['stale'];
        $wsOk = !$this->envFlag('WS_ENABLED', false) || !isset($beats['ws']) || !$beats['ws']['stale'];
        $ok = $overdue === 0 && $tickOk && $wsOk;
        header('Cache-Control: no-store');
        $this->respondJson(['ok' => $ok, 'db_ms' => $dbMs, 'overdue_games' => $overdue, 'tick' => $tickOk, 'ws' => $wsOk, 'time' => gmdate('c')], $ok ? 200 : 503);
    }

    private function respondJson(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(\Stain\I18n::tree($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function respondText(string $text): void
    {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
    }

    /** Лучшая метка времени из полей поста/страницы для Last-Modified. */
    private static function bestContentTimestamp(?string $updatedAt, ?string $publishedAt, ?string $createdAt): ?string
    {
        $best = null;
        $bestTs = 0;
        foreach ([$updatedAt, $publishedAt, $createdAt] as $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $ts = strtotime($v);
            if ($ts !== false && $ts >= $bestTs) {
                $bestTs = $ts;
                $best = $v;
            }
        }

        return $best;
    }

    private static function pluralRuPost(int $n): string
    {
        $n = abs($n) % 100;
        $n1 = $n % 10;
        if ($n > 10 && $n < 20) {
            return 'постов';
        }
        if ($n1 > 1 && $n1 < 5) {
            return 'поста';
        }
        if ($n1 === 1) {
            return 'пост';
        }

        return 'постов';
    }

    private function renderHome(): void
    {
        // Без 304: кнопка «Играть» зависит от того, вошёл ли игрок.
        $batch = $this->postService->listPublished(7, 0);
        $hasMore = count($batch) > 6;
        $posts = array_slice($batch, 0, 6);
        $viewer = $this->getCurrentUser();
        $title = 'Моностейн — экономическая игра онлайн с перекрёстками';
        $description = 'Покупайте улицы, стройте дома и отели, договаривайтесь с соперниками и выбирайте путь на перекрёстках. От 1 до 8 игроков, боты, рейтинг и турниры.';
        $canonical = rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/') . '/';
        $ogType = 'website';
        $ogTitle = $title;
        $ogDescription = $description;
        $ogUrl = $canonical;
        require dirname(__DIR__) . '/templates/home.php';
    }

    /**
     * @param array{id:int, name:string, slug:string} $categoryRow
     */
    private function renderCategoryArchive(string $categorySlug, array $categoryRow): void
    {
        PublicDocumentHeaders::maybeSend304AndExit($this->postService->categoryArchiveLastModified($categorySlug));
        $batch = $this->postService->listPublishedInCategory($categorySlug, 7, 0);
        $hasMore = count($batch) > 6;
        $posts = array_slice($batch, 0, 6);
        $viewer = $this->getCurrentUser();
        $category = $categoryRow;
        $categorySlugForView = $categorySlug;
        $catName = (string) $categoryRow['name'];
        $publishedCount = $this->postService->countPublishedPostsByCategorySlug($categorySlug);
        $categoryPublishedCount = $publishedCount;
        $categoryPostCountText = $publishedCount . ' ' . self::pluralRuPost($publishedCount);
        $title = $catName . ' - Stain';
        $description = PostService::clipMetaDescription(
            'Категория «' . $catName . '»: ' . $publishedCount . ' ' . self::pluralRuPost($publishedCount) . ' в ленте.'
        );
        $canonical = rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/') . '/' . rawurlencode($categorySlug);
        $ogType = 'website';
        $ogTitle = $title;
        $ogDescription = $description;
        $ogUrl = $canonical;
        require dirname(__DIR__) . '/templates/category.php';
    }

    private function redirectLegacyPostSlug(string $postSlug): void
    {
        $viewer = $this->getCurrentUser();
        $post = (($viewer['role'] ?? '') === 'admin')
            ? $this->postService->getLegacyPostBySlugForAdmin($postSlug)
            : $this->postService->getLegacyPublishedPostBySlug($postSlug);
        if ($post === null) {
            http_response_code(404);
            $title = 'Post not found';
            $description = 'This post does not exist.';
            require dirname(__DIR__) . '/templates/404.php';
            return;
        }
        $target = PostService::postPublicPath($post);
        header('Location: ' . $target, true, 301);
        exit();
    }

    private function renderPostInCategory(string $categorySlug, string $postSlug): void
    {
        $viewer = $this->getCurrentUser();
        $post = (($viewer['role'] ?? '') === 'admin')
            ? $this->postService->getPostForAdmin($categorySlug, $postSlug)
            : $this->postService->getPublishedPost($categorySlug, $postSlug);
        if ($post === null) {
            http_response_code(404);
            $title = 'Post not found';
            $description = 'This post does not exist.';
            require dirname(__DIR__) . '/templates/404.php';
            return;
        }
        $newerPost = $this->postService->getAdjacent((int) $post['id'], 'newer');
        $olderPost = $this->postService->getAdjacent((int) $post['id'], 'older');
        PublicDocumentHeaders::maybeSend304AndExit(self::bestContentTimestamp(
            (string) ($post['updated_at'] ?? ''),
            (string) ($post['published_at'] ?? ''),
            (string) ($post['created_at'] ?? ''),
        ));
        $title = $post['title'] . ' - Stain';
        $seo = trim((string) ($post['seo_description'] ?? ''));
        $fallback = (string) ($post['preview_text'] ?? $post['full_text'] ?? '');
        $description = PostService::clipMetaDescription($seo !== '' ? $seo : $fallback);
        $canonical = rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/') . PostService::postPublicPath($post);
        $ogType = 'article';
        $ogTitle = $title;
        $ogDescription = $description;
        $ogUrl = $canonical;
        $base = rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/');
        $jsonLd = json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                [
                    '@type' => 'ListItem',
                    'position' => 1,
                    'name' => 'Главная',
                    'item' => $base . '/',
                ],
                [
                    '@type' => 'ListItem',
                    'position' => 2,
                    'name' => (string) ($post['category_name'] ?? $categorySlug),
                    'item' => $base . '/' . rawurlencode($categorySlug),
                ],
                [
                    '@type' => 'ListItem',
                    'position' => 3,
                    'name' => (string) ($post['title'] ?? ''),
                    'item' => $canonical,
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        require dirname(__DIR__) . '/templates/post.php';
    }

    private function renderPage(string $slug): void
    {
        $viewer = $this->getCurrentUser();
        $page = (($viewer['role'] ?? '') === 'admin')
            ? $this->postService->getBySlug($slug, 'page')
            : $this->postService->getPublishedPageBySlug($slug);
        if ($page === null) {
            http_response_code(404);
            $title = 'Page not found';
            $description = 'This page does not exist.';
            require dirname(__DIR__) . '/templates/404.php';
            return;
        }
        PublicDocumentHeaders::maybeSend304AndExit(self::bestContentTimestamp(
            (string) ($page['updated_at'] ?? ''),
            (string) ($page['published_at'] ?? ''),
            (string) ($page['created_at'] ?? ''),
        ));
        $title = $page['title'] . ' - Stain';
        $description = PostService::clipMetaDescription((string) ($page['full_text'] ?? ''));
        $canonical = rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/') . '/' . $page['slug'];
        $ogType = 'website';
        $ogTitle = $title;
        $ogDescription = $description;
        $ogUrl = $canonical;
        require dirname(__DIR__) . '/templates/page.php';
    }

    private function renderSitemap(): void
    {
        $base = rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/');
        header('Content-Type: application/xml; charset=utf-8');
        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";

        $homeLm = PublicDocumentHeaders::w3cLastmodFromOptional($this->postService->maxPublicContentLastTouch());
        echo '  <url><loc>' . htmlspecialchars($base . '/', ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc><lastmod>' . htmlspecialchars($homeLm, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</lastmod></url>\n";

        foreach ($this->postService->listSitemapCategoryArchives() as $row) {
            $slug = (string) ($row['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $loc = $base . '/' . rawurlencode($slug);
            $lm = PublicDocumentHeaders::w3cLastmodFromOptional((string) ($row['last_touch'] ?? ''));
            echo '  <url><loc>' . htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc><lastmod>' . htmlspecialchars($lm, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</lastmod></url>\n";
        }

        foreach ($this->postService->listSitemapPublishedPosts() as $post) {
            $url = $base . PostService::postPublicPath($post);
            $lm = PublicDocumentHeaders::w3cLastmodFromTimestamps(
                isset($post['updated_at']) ? (string) $post['updated_at'] : null,
                isset($post['published_at']) ? (string) $post['published_at'] : null,
                (string) ($post['created_at'] ?? ''),
            );
            echo '  <url><loc>' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc><lastmod>' . htmlspecialchars($lm, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</lastmod></url>\n";
        }

        foreach ($this->postService->listSitemapPublishedPages() as $page) {
            $loc = $base . '/' . rawurlencode((string) ($page['slug'] ?? ''));
            $lm = PublicDocumentHeaders::w3cLastmodFromTimestamps(
                isset($page['updated_at']) ? (string) $page['updated_at'] : null,
                isset($page['published_at']) ? (string) $page['published_at'] : null,
                (string) ($page['created_at'] ?? ''),
            );
            echo '  <url><loc>' . htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc><lastmod>' . htmlspecialchars($lm, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</lastmod></url>\n";
        }

        echo "</urlset>\n";
    }

    private function renderHtmlSitemap(): void
    {
        $viewer = $this->getCurrentUser();
        $pagesRaw = $this->postService->listPublishedPages(200);
        $pages = array_map(
            static fn (array $p): array => [
                'title' => (string) ($p['title'] ?? ''),
                'url' => '/' . (string) ($p['slug'] ?? ''),
            ],
            $pagesRaw
        );
        $posts = $this->postService->listPublished(200, 0);
        $title = 'Карта сайта - stain';
        $description = 'Site map';
        require dirname(__DIR__) . '/templates/site_map.php';
    }

    private function renderAuth(): void
    {
        $viewer = $this->getCurrentUser();
        $title = 'Auth - Stain';
        $description = 'Login or register.';
        require dirname(__DIR__) . '/templates/auth.php';
    }

    /** Оферта, возвраты, политика ПД — только когда в .env заданы данные продавца. */
    private function renderLegal(string $page): ?bool
    {
        $legalHtml = \Stain\Legal::html($page);
        if ($legalHtml === null) {
            return false;
        }
        $viewer = $this->getCurrentUser();
        $title = \Stain\Legal::PAGES[$page] . ' - Моностейн';
        $description = \Stain\Legal::PAGES[$page];
        $canonical = rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/') . '/' . $page;
        require dirname(__DIR__) . '/templates/legal.php';
        return null;
    }

    private function renderFeedback(): void
    {
        $viewer = $this->getCurrentUser();
        $title = 'Обратная связь - Stain';
        $description = 'Свяжитесь с нами';
        require dirname(__DIR__) . '/templates/feedback.php';
    }

    private function handleFeedbackApi(): void
    {
        $data = $this->jsonInput();
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $message = trim((string) ($data['message'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Некорректный email');
        }
        if ($message === '' || mb_strlen($message) > 256) {
            throw new \InvalidArgumentException('Сообщение должно быть от 1 до 256 символов');
        }

        $emailsRaw = Config::get('ADMIN_EMAILS', 'admin@example.com');
        $targets = array_values(array_filter(array_map(
            static fn (string $v): string => trim($v),
            explode(',', $emailsRaw)
        )));
        if ($targets === []) {
            throw new \RuntimeException('Не задана почта администратора');
        }

        $subject = 'Письмо с сайта';
        $body = "Отправитель: {$email}\n\n{$message}";
        $fromAddr = trim((string) Config::get('MAIL_FROM', ''));
        if ($fromAddr === '' || !filter_var($fromAddr, FILTER_VALIDATE_EMAIL)) {
            $fromAddr = 'noreply@example.com';
        }

        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . $fromAddr,
            'Reply-To: ' . $email,
            'X-Mailer: PHP/' . phpversion(),
        ];

        $ok = @\mail(implode(',', $targets), $subject, $body, implode("\r\n", $headers));
        if (!$ok) {
            throw new \RuntimeException(
                'Не удалось отправить письмо: на сервере не настроена отправка почты (PHP mail()). ' .
                'Укажите MAIL_FROM в .env; на shared-хостинге подключите почту в панели хостинга или используйте SMTP через плагин/обёртку.'
            );
        }

        $this->respondJson(['ok' => true], 201);
    }

    private function renderPanel(string $section): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        if (!in_array($section, ['posts', 'pages', 'categories', 'games'], true)) {
            $section = 'posts';
        }
        $gamesDashboard = null;
        if ($section === 'games') {
            $gamesDashboard = $this->gameService->adminGamesDashboard($actor);
        }
        $title = 'Панель - Stain';
        $description = 'Manage posts and static pages.';
        require dirname(__DIR__) . '/templates/panel.php';
    }

    private function renderMediaLibrary(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        $mediaSlice = $this->mediaService->listSliceForAdmin($actor, 0, 10);
        $mediaItems = $mediaSlice['items'];
        $mediaHasMore = $mediaSlice['has_more'];
        $title = 'Медиа - Stain';
        $description = 'Файлы медиатеки';
        $canonical = rtrim(Config::get('APP_URL', 'http://localhost:8080'), '/') . '/panel/media';
        require dirname(__DIR__) . '/templates/media.php';
    }

    private function renderCategories(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        $categories = $this->postService->listCategoriesWithCounts();
        $title = 'Категории - Stain';
        $description = 'Manage categories.';
        require dirname(__DIR__) . '/templates/categories.php';
    }

    private function renderNewCategory(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        $title = 'Новая категория - Stain';
        $description = 'Create category';
        require dirname(__DIR__) . '/templates/new_category.php';
    }

    private function handleCreateCategory(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $name = trim((string) ($_POST['name'] ?? ''));
        $slug = trim((string) ($_POST['slug'] ?? ''));
        try {
            $this->categoryRepository->createWithNameAndSlug($name, $slug);
        } catch (\InvalidArgumentException $e) {
            header('Location: /panel/categories/new?error=' . rawurlencode($e->getMessage()));
            exit();
        }
        header('Location: /panel/categories?notice=' . rawurlencode('Категория создана'));
        exit();
    }

    private function handleDeleteCategory(int $categoryId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $newsId = $this->categoryRepository->findDefaultNewsId();
        $this->categoryRepository->deleteById($categoryId, $newsId);
        header('Location: /panel/categories?notice=' . rawurlencode('Категория удалена'));
        exit();
    }

    private function renderEditCategory(int $categoryId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        $category = $this->categoryRepository->findById($categoryId);
        if ($category === null) {
            header('Location: /panel/categories?error=' . rawurlencode('Категория не найдена'));
            exit();
        }
        if (($category['slug'] ?? '') === 'news') {
            header('Location: /panel/categories?error=' . rawurlencode('Категорию «Новости» нельзя редактировать'));
            exit();
        }
        $title = 'Редактировать категорию - Stain';
        $description = 'Edit category';
        require dirname(__DIR__) . '/templates/edit_category.php';
    }

    private function handleEditCategory(int $categoryId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $name = trim((string) ($_POST['name'] ?? ''));
        $slug = trim((string) ($_POST['slug'] ?? ''));
        try {
            $this->categoryRepository->updateWithNameAndSlug($categoryId, $name, $slug);
        } catch (\InvalidArgumentException $e) {
            header('Location: /panel/categories/' . $categoryId . '/edit?error=' . rawurlencode($e->getMessage()));
            exit();
        }
        header('Location: /panel/categories?notice=' . rawurlencode('Категория обновлена'));
        exit();
    }

    private function renderUsers(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        $usersRepo = new UserRepository(Database::pdo());
        $users = $usersRepo->listAll();
        $title = 'Users - Stain';
        $description = 'Manage users';
        require dirname(__DIR__) . '/templates/users.php';
    }

    private function renderNewUser(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        $title = 'Новый пользователь - Stain';
        $description = 'Create user';
        require dirname(__DIR__) . '/templates/new_user.php';
    }

    private function handleCreateUser(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $role = (string) ($_POST['role'] ?? 'player');
        if (!in_array($role, ['admin', 'author', 'player'], true)) {
            throw new \InvalidArgumentException('Invalid role');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            header('Location: /panel/users/new?error=' . rawurlencode('Некорректный email'));
            exit();
        }
        if (strlen($password) < 8) {
            header('Location: /panel/users/new?error=' . rawurlencode('Пароль не короче 8 символов'));
            exit();
        }
        $nickname = trim((string) ($_POST['nickname'] ?? ''));
        $nickErr = $this->authService->validateNickname($nickname);
        if ($nickErr !== null) {
            header('Location: /panel/users/new?error=' . rawurlencode($nickErr));
            exit();
        }
        $usersRepo = new UserRepository(Database::pdo());
        if ($usersRepo->findByEmail($email) !== null) {
            header('Location: /panel/users/new?error=' . rawurlencode('Email уже зарегистрирован'));
            exit();
        }
        if ($usersRepo->findByNicknameIgnoreCase($nickname) !== null) {
            header('Location: /panel/users/new?error=' . rawurlencode('Этот никнейм уже занят'));
            exit();
        }
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $usersRepo->create($email, $hash, $role, $nickname);
        header('Location: /panel/users?notice=' . rawurlencode('Пользователь создан'));
        exit();
    }

    private function handleDeleteUser(int $userId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        if ($userId === (int) ($actor['sub'] ?? 0)) {
            header('Location: /panel/users?error=' . rawurlencode('Нельзя удалить свою учётную запись'));
            exit();
        }
        $usersRepo = new UserRepository(Database::pdo());
        $user = $usersRepo->findById($userId);
        if ($user === null) {
            header('Location: /panel/users?error=' . rawurlencode('Пользователь не найден'));
            exit();
        }
        if (($user['role'] ?? '') === 'admin' && $usersRepo->countByRole('admin') <= 1) {
            header('Location: /panel/users?error=' . rawurlencode('Нельзя удалить последнего администратора'));
            exit();
        }
        $usersRepo->deleteById($userId);
        header('Location: /panel/users?notice=' . rawurlencode('Пользователь удалён'));
        exit();
    }

    private function handleUserRoleUpdate(int $userId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $role = (string) ($_POST['role'] ?? '');
        if (!in_array($role, ['admin', 'author', 'player'], true)) {
            throw new \InvalidArgumentException('Invalid role');
        }
        $usersRepo = new UserRepository(Database::pdo());
        $password = trim((string) ($_POST['password'] ?? ''));
        $passwordConfirm = trim((string) ($_POST['password_confirm'] ?? ''));
        if ($password !== '' || $passwordConfirm !== '') {
            if (strlen($password) < 8) {
                header('Location: /panel/users?error=' . rawurlencode('Пароль не короче 8 символов'));
                exit();
            }
            if ($password !== $passwordConfirm) {
                header('Location: /panel/users?error=' . rawurlencode('Пароль и подтверждение не совпадают'));
                exit();
            }
            $usersRepo->updatePasswordHash($userId, password_hash($password, PASSWORD_ARGON2ID));
        }
        $usersRepo->updateRole($userId, $role);
        $notice = ($password !== '' || $passwordConfirm !== '') ? 'Роль и пароль обновлены' : 'Роль обновлена';
        header('Location: /panel/users?notice=' . rawurlencode($notice));
        exit();
    }

    private function renderNewPost(): void
    {
        $actor = $this->requireAuth();
        if (!in_array(($actor['role'] ?? ''), ['admin', 'author'], true)) {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        $categories = ($actor['role'] ?? '') === 'admin' ? $this->categoryRepository->listAll() : [];
        $title = 'Новый пост - Stain';
        $description = 'Create new post';
        require dirname(__DIR__) . '/templates/new_post.php';
    }

    private function renderNewPage(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $viewer = $actor;
        $title = 'Новая страница - Stain';
        $description = 'Create new page';
        require dirname(__DIR__) . '/templates/new_page.php';
    }

    private function renderEditPost(int $postId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $post = $this->postService->getById($postId);
        if ($post === null || $post['content_type'] !== 'post') {
            throw new \RuntimeException('Post not found');
        }

        $categories = $this->categoryRepository->listAll();
        $viewer = $actor;
        $title = 'Редактировать пост - Stain';
        $description = 'Edit post';
        require dirname(__DIR__) . '/templates/edit_post.php';
    }

    private function renderEditPage(int $pageId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $page = $this->postService->getById($pageId);
        if ($page === null || $page['content_type'] !== 'page') {
            throw new \RuntimeException('Page not found');
        }
        $viewer = $actor;
        $title = 'Редактировать страницу - Stain';
        $description = 'Edit page';
        require dirname(__DIR__) . '/templates/edit_page.php';
    }

    private function serveMedia(int $id): void
    {
        $repo = new MediaRepository(Database::pdo());
        $item = $repo->findById($id);
        if ($item === null) {
            http_response_code(404);
            echo 'Not found';
            return;
        }

        $storedPath = (string) ($item['stored_path'] ?: $item['stored_name']);
        $path = dirname(__DIR__) . '/storage/media/' . $storedPath;
        if (!is_file($path)) {
            http_response_code(404);
            echo 'Not found';
            return;
        }

        $mtime = filemtime($path);
        if ($mtime !== false) {
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
        }
        header('Content-Type: ' . $item['mime_type']);
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
    }

    private function getCurrentUser(): ?array
    {
        $token = $_COOKIE['stain_auth'] ?? '';
        if ($token === '') {
            return null;
        }
        $claims = $this->jwt->verify($token);
        return is_array($claims) ? $claims : null;
    }

    private function createPostFromHome(): void
    {
        $actor = $this->requireAuth();
        if (!in_array(($actor['role'] ?? ''), ['admin', 'author'], true)) {
            throw new \RuntimeException('Forbidden');
        }

        $isAuthor = ($actor['role'] ?? '') === 'author';
        $data = [
            'title' => (string) ($_POST['title'] ?? ''),
            'category_id' => $isAuthor ? 0 : (int) ($_POST['category_id'] ?? 0),
            'created_at' => (string) ($_POST['created_at'] ?? ''),
            'preview_text' => (string) ($_POST['preview_text'] ?? ''),
            'full_text' => (string) ($_POST['full_text'] ?? ''),
            'status' => $isAuthor ? 'draft' : (string) ($_POST['status'] ?? 'draft'),
        ];

        $created = $this->postService->create($actor, $data, 'post');
        $this->attachMediaToPost((int) $created['id'], (string) ($created['full_text'] ?? ''));
        header('Location: ' . PostService::postPublicPath($created) . '?notice=' . rawurlencode('Пост создан'));
        exit();
    }

    private function createPageFromAdmin(): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }

        $data = [
            'title' => (string) ($_POST['title'] ?? ''),
            'slug' => (string) ($_POST['slug'] ?? ''),
            'full_text' => (string) ($_POST['full_text'] ?? ''),
            'preview_text' => '',
            'created_at' => '',
        ];
        $created = $this->postService->create($actor, $data, 'page');
        header('Location: /' . $created['slug'] . '?notice=' . rawurlencode('Страница создана'));
        exit();
    }

    private function handlePostMediaUpload(int $postId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $file = $_FILES['file'] ?? [];
        $media = $this->mediaService->storeForPost($actor, $postId, is_array($file) ? $file : []);
        header('Location: /panel/posts/' . $postId . '/edit?notice=' . rawurlencode('Медиа загружено') . '#media-' . (int) $media['id']);
        exit();
    }

    private function setWebAuthCookie(string $token): void
    {
        $ttl = (int) Config::get('JWT_TTL_SECONDS', '3600');
        if ($ttl <= 0) {
            $ttl = 60 * 60 * 24 * 365 * 10; // keep auth effectively persistent until cookie cleanup
        }
        setcookie('stain_auth', $token, array_merge($this->webAuthCookieOptions(), [
            'expires' => time() + $ttl,
        ]));
    }

    /**
     * Атрибуты cookie stain_auth (без expires). Для production: AUTH_COOKIE_SECURE=1, SAMESITE по необходимости.
     *
     * @return array{path: string, secure: bool, httponly: true, samesite: string, domain?: string}
     */
    private function webAuthCookieOptions(): array
    {
        $secure = $this->envFlag('AUTH_COOKIE_SECURE', false);
        $sameSite = $this->normalizeSameSite(Config::get('AUTH_COOKIE_SAMESITE', 'Lax'));
        if ($sameSite === 'None') {
            $secure = true;
        }

        $opts = [
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $sameSite,
        ];

        $domain = trim(Config::get('AUTH_COOKIE_DOMAIN', ''));
        if ($domain !== '') {
            $opts['domain'] = $domain;
        }

        return $opts;
    }

    private function envFlag(string $key, bool $default): bool
    {
        $raw = strtolower(trim(Config::get($key, $default ? '1' : '0')));

        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    private function normalizeSameSite(string $raw): string
    {
        $s = ucfirst(strtolower(trim($raw)));
        if (!in_array($s, ['Strict', 'Lax', 'None'], true)) {
            return 'Lax';
        }

        return $s;
    }

    private function handleAuthLogin(): void
    {
        $email = (string) ($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $result = $this->authService->login($email, $password);
        $this->setWebAuthCookie($result['token']);
        header('Location: ' . $this->postAuthBack());
        exit();
    }

    private function handleAuthRegister(): void
    {
        $email = (string) ($_POST['email'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $nickname = (string) ($_POST['nickname'] ?? '');
        $result = $this->authService->register($email, $password, $nickname);
        $this->attachReferral((int) $result['user']['id']);
        $this->setWebAuthCookie($result['token']);
        header('Location: ' . $this->postAuthBack());
        exit();
    }

    /** Куда вернуть после входа из формы: только свой путь, иначе на главную. */
    private function postAuthBack(): string
    {
        $back = (string) ($_POST['back'] ?? '');
        return $back !== '' ? \Stain\Services\OAuthService::safeBack($back) : '/';
    }

    /** Новичок по ссылке друга: cookie ms_ref ставит /r/КОД. */
    private function attachReferral(int $userId): void
    {
        $code = (string) ($_COOKIE[\Stain\Services\ReferralService::COOKIE] ?? '');
        if ($code === '') {
            return;
        }
        try {
            $this->referralService?->attach($userId, $code);
        } catch (\Throwable $e) {
            Log::exception($e, 'приглашение: привязка');
        }
        setcookie(\Stain\Services\ReferralService::COOKIE, '', ['expires' => time() - 3600, 'path' => '/']);
    }

    private function handleReferralLink(string $code): void
    {
        if (\Stain\Services\ReferralService::validCode($code)) {
            setcookie(\Stain\Services\ReferralService::COOKIE, $code, array_merge($this->webAuthCookieOptions(), ['expires' => time() + 30 * 86400]));
        }
        header('Location: ' . ($this->getCurrentUser() !== null ? '/game/new' : '/#auth-popup'), true, 302);
        exit();
    }

    /** Переключение языка: cookie на год, у вошедшего — ещё и в профиль (для уведомлений). */
    private function handleLanguage(string $lang): void
    {
        \Stain\I18n::set($lang);
        setcookie(\Stain\I18n::COOKIE, $lang, array_merge($this->webAuthCookieOptions(), ['expires' => time() + 365 * 86400, 'httponly' => false]));
        $user = $this->getCurrentUser();
        if ($user !== null) {
            try {
                $this->userRepository?->setLang((int) $user['id'], $lang);
            } catch (\Throwable $e) {
                Log::exception($e, 'язык: сохранение');
            }
        }
        $back = (string) ($_GET['back'] ?? '/');
        if (!str_starts_with($back, '/') || str_starts_with($back, '//') || str_contains($back, "\\")) {
            $back = '/';
        }
        header('Location: ' . $back, true, 302);
        exit();
    }

    /** Вход или привязка через VK ID / Яндекс ID: уводим к провайдеру. */
    private function handleOAuthStart(string $provider): void
    {
        $viewer = $this->getCurrentUser();
        $link = ($_GET['link'] ?? '') === '1' && $viewer !== null ? (int) $viewer['sub'] : null;
        try {
            $r = $this->oauthService->start($provider, $link, (string) ($_GET['back'] ?? '/game/new'));
        } catch (\InvalidArgumentException $e) {
            header('Location: /auth?error=' . rawurlencode($e->getMessage()), true, 302);
            exit();
        }
        setcookie(\Stain\Services\OAuthService::COOKIE, $r['cookie'], array_merge($this->webAuthCookieOptions(), ['expires' => time() + 600, 'samesite' => 'Lax']));
        header('Location: ' . $r['url'], true, 302);
        exit();
    }

    private function handleOAuthCallback(string $provider): void
    {
        $cookie = (string) ($_COOKIE[\Stain\Services\OAuthService::COOKIE] ?? '');
        setcookie(\Stain\Services\OAuthService::COOKIE, '', array_merge($this->webAuthCookieOptions(), ['expires' => time() - 3600, 'samesite' => 'Lax']));
        try {
            $r = $this->oauthService->finish($provider, $_GET, $cookie);
        } catch (\InvalidArgumentException $e) {
            header('Location: /auth?error=' . rawurlencode($e->getMessage()), true, 302);
            exit();
        } catch (\Throwable $e) {
            Log::exception($e, 'oauth: вход');
            header('Location: /auth?error=' . rawurlencode('Не удалось войти — попробуйте ещё раз'), true, 302);
            exit();
        }
        if ($r['linked']) {
            header('Location: /profile?notice=' . rawurlencode('Аккаунт привязан'), true, 302);
            exit();
        }
        $this->setWebAuthCookie($this->authService->tokenFor($r['user']));
        if ($r['created']) {
            $this->attachReferral((int) $r['user']['id']);
        }
        header('Location: ' . \Stain\Services\OAuthService::safeBack($r['back']), true, 302);
        exit();
    }

    private function handleLogout(): void
    {
        setcookie('stain_auth', '', array_merge($this->webAuthCookieOptions(), [
            'expires' => time() - 3600,
        ]));
        header('Location: /');
        exit();
    }

    private function handleEditPost(int $postId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $data = [
            'title' => (string) ($_POST['title'] ?? ''),
            'category_id' => (int) ($_POST['category_id'] ?? 0),
            'created_at' => (string) ($_POST['created_at'] ?? ''),
            'preview_text' => (string) ($_POST['preview_text'] ?? ''),
            'full_text' => (string) ($_POST['full_text'] ?? ''),
            'status' => (string) ($_POST['status'] ?? 'draft'),
        ];
        $updated = $this->postService->update($actor, $postId, $data, 'post');
        $this->attachMediaToPost($postId, (string) ($updated['full_text'] ?? ''));
        header('Location: ' . PostService::postPublicPath($updated) . '?notice=' . rawurlencode('Пост отредактирован'));
        exit();
    }

    private function attachMediaToPost(int $postId, string $html): void
    {
        preg_match_all('#/media/([0-9]+)#', $html, $m);
        $ids = array_map('intval', $m[1] ?? []);
        if ($ids === []) {
            return;
        }
        $repo = new MediaRepository(Database::pdo());
        $repo->attachToPost($postId, $ids);
    }

    private function handleDeletePost(int $postId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $this->postService->delete($actor, $postId);
        header('Location: /?notice=' . rawurlencode('Пост удалён'));
        exit();
    }

    private function handleEditPage(int $pageId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $data = [
            'title' => (string) ($_POST['title'] ?? ''),
            'slug' => (string) ($_POST['slug'] ?? ''),
            'full_text' => (string) ($_POST['full_text'] ?? ''),
            'preview_text' => '',
        ];
        $updated = $this->postService->update($actor, $pageId, $data, 'page');
        header('Location: /' . $updated['slug'] . '?notice=' . rawurlencode('Страница обновлена'));
        exit();
    }

    private function handleDeletePage(int $pageId): void
    {
        $actor = $this->requireAuth();
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $this->postService->delete($actor, $pageId);
        header('Location: /panel/posts?notice=' . rawurlencode('Страница удалена'));
        exit();
    }

    private function renderProfile(): void
    {
        $actor = $this->requireAuth();
        $viewer = $actor;
        $user = $this->userRepository->findById((int) $actor['sub']);
        $gameStats = $this->gameService->profileStats($actor);
        $achievements = $this->gameService->achievementsView((int) $actor['sub']);
        $invite = $this->referralService?->view((int) $actor['sub'], Config::get('APP_URL', 'http://localhost:8080'));
        $linkedProviders = $this->oauthService?->linkedProviders((int) $actor['sub']) ?? [];
        $clubProgress = $this->clubService?->progressFor((int) $actor['sub']);
        $title = 'Профиль - Моностейн';
        $description = 'Управление профилем';
        require dirname(__DIR__) . '/templates/profile.php';
    }

    private function handleProfileUpdate(): void
    {
        $actor = $this->requireAuth();
        $userId = (int) $actor['sub'];
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $nickname = trim((string) ($_POST['nickname'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            header('Location: /profile?error=' . rawurlencode('Некорректный email'));
            exit();
        }
        $nickErr = $this->authService->validateNickname($nickname);
        if ($nickErr !== null) {
            header('Location: /profile?error=' . rawurlencode($nickErr));
            exit();
        }
        $userByEmail = $this->userRepository->findByEmail($email);
        if ($userByEmail !== null && (int) $userByEmail['id'] !== $userId) {
            header('Location: /profile?error=' . rawurlencode('Этот email уже занят'));
            exit();
        }
        $userByNick = $this->userRepository->findByNicknameIgnoreCase($nickname);
        if ($userByNick !== null && (int) $userByNick['id'] !== $userId) {
            header('Location: /profile?error=' . rawurlencode('Этот никнейм уже занят'));
            exit();
        }
        $this->userRepository->updateIdentity($userId, $email, $nickname);
        header('Location: /profile?notice=' . rawurlencode('Профиль обновлён'));
        exit();
    }

    private function handleProfilePasswordUpdate(): void
    {
        $actor = $this->requireAuth();
        $userId = (int) $actor['sub'];
        $password = trim((string) ($_POST['password'] ?? ''));
        $passwordConfirm = trim((string) ($_POST['password_confirm'] ?? ''));
        if (strlen($password) < 8) {
            header('Location: /profile?error=' . rawurlencode('Пароль не короче 8 символов'));
            exit();
        }
        if ($password !== $passwordConfirm) {
            header('Location: /profile?error=' . rawurlencode('Пароль и подтверждение не совпадают'));
            exit();
        }
        $this->userRepository->updatePasswordHash($userId, password_hash($password, PASSWORD_ARGON2ID));
        header('Location: /profile?notice=' . rawurlencode('Пароль обновлён'));
        exit();
    }

    private function renderNewGame(): void
    {
        $viewer = $this->requireAuth();
        $boardTemplates = $this->gameService->listBoardTemplatesForNewGame($viewer);
        $openGames = $this->gameService->listOpenGames((int) $viewer['sub']);
        $streak = $this->shopService->streakView((int) $viewer['sub']);
        $weeklyEvent = \Stain\Game\WeeklyEvent::current();
        if (!empty($weeklyEvent['holiday'])) {
            $weeklyEvent['progress'] = $this->shopService->holidayView((int) $viewer['sub'], $weeklyEvent);
        }
        $upcomingHoliday = \Stain\Game\Holiday::upcoming();
        $title = 'Лобби - Моностейн';
        $description = 'Быстрая игра, открытые столы и создание своей игры';
        require dirname(__DIR__) . '/templates/game_lobby.php';
    }

    private function renderInvites(): void
    {
        $viewer = $this->requireAuth();
        $invites = $this->gameService->listMyInvites($viewer);
        $title = 'Приглашения - Моностейн';
        $description = 'Активные приглашения';
        require dirname(__DIR__) . '/templates/game_invites.php';
    }

    private function renderGames(): void
    {
        $viewer = $this->requireAuth();
        $page = $this->gameService->myGamesPage($viewer);
        $title = 'Мои игры - Моностейн';
        $description = 'Список игр';
        require dirname(__DIR__) . '/templates/game_list.php';
    }

    private function renderFriends(): void
    {
        $viewer = $this->requireAuth();
        $friendsData = $this->friendService->list($viewer);
        $title = 'Друзья - Моностейн';
        $description = 'Друзья и приглашения за стол';
        require dirname(__DIR__) . '/templates/friends.php';
    }

    private function handleFriendsApi(string $method, ?int $id, ?string $sub): void
    {
        $actor = $this->requireAuth();
        $f = $this->friendService;
        if ($method === 'GET') {
            $this->respondJson($f->list($actor));
            return;
        }
        if ($method === 'POST' && $id === null) {
            $in = $this->jsonInput();
            $this->respondJson($f->request($actor, (string) ($in['nickname'] ?? ''), isset($in['user_id']) ? (int) $in['user_id'] : null), 201);
            return;
        }
        if ($method === 'POST' && $sub === 'accept') {
            $f->accept($actor, (int) $id);
            $this->respondJson(['ok' => true]);
            return;
        }
        if ($method === 'POST' && $sub === 'invite') {
            $this->respondJson($f->invite($actor, (int) $id));
            return;
        }
        if ($method === 'DELETE') {
            $f->remove($actor, (int) $id);
            $this->respondJson(['ok' => true]);
            return;
        }
        $this->respondJson(['error' => 'Not found', 'code' => 'NOT_FOUND'], 404);
    }

    private function renderRating(): void
    {
        $viewer = $this->requireAuth();
        $ratingData = $this->matchService->ratingPage($viewer);
        $title = 'Рейтинг - Моностейн';
        $description = 'Лиги, лидеры недели и рейтинговый поиск';
        require dirname(__DIR__) . '/templates/rating.php';
    }

    private function renderClubs(int $id = 0): void
    {
        $viewer = $this->requireAuth();
        try {
            $clubData = $id > 0 ? $this->clubService->clubPage($viewer, $id) : $this->clubService->listPage($viewer, (string) ($_GET['q'] ?? ''));
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'Not found') {
                throw $e;
            }
            http_response_code(404);
            $title = 'Клуб не найден - Моностейн';
            $description = 'Такого клуба нет или он распущен';
            require dirname(__DIR__) . '/templates/404.php';
            return;
        }
        $clubData['view'] = $id > 0 ? 'club' : 'list';
        $title = ($id > 0 ? $clubData['club']['name'] : 'Клубы') . ' - Моностейн';
        $description = 'Клубы: общий рейтинг, клубные столы и тег за игровым столом';
        require dirname(__DIR__) . '/templates/clubs.php';
    }

    private function handleClubApi(string $path): void
    {
        $actor = $this->requireAuth();
        $in = $this->jsonInput();
        $c = $this->clubService;
        $uid = (int) ($in['user_id'] ?? 0);
        $r = match (true) {
            $path === '' => $c->create($actor, (string) ($in['name'] ?? ''), (string) ($in['tag'] ?? ''), (string) ($in['about'] ?? ''), ($in['open'] ?? true) !== false),
            $path === 'leave' => $c->leave($actor),
            (bool) preg_match('#^(\d+)/(join|cancel|update|kick|role|request|delete)$#', $path, $m) => match ($m[2]) {
                'join' => $c->join($actor, (int) $m[1]),
                'cancel' => $c->cancelRequest($actor, (int) $m[1]),
                'update' => $c->update($actor, (int) $m[1], (string) ($in['about'] ?? ''), ($in['open'] ?? true) !== false),
                'kick' => $c->kick($actor, (int) $m[1], $uid),
                'role' => $c->setRole($actor, (int) $m[1], $uid, (string) ($in['role'] ?? '')),
                'request' => $c->decideRequest($actor, (int) $m[1], $uid, ($in['accept'] ?? false) === true),
                'delete' => $c->adminDelete($actor, (int) $m[1]),
            },
            default => null,
        };
        if ($r === null) {
            $this->respondJson(['error' => 'Not found', 'code' => 'NOT_FOUND'], 404);
            return;
        }
        $this->respondJson($r, $path === '' ? 201 : 200);
    }

    private function renderAnalytics(): void
    {
        $viewer = $this->requireAuth();
        if (($viewer['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $analytics = (new \Stain\Services\AnalyticsService(Database::pdo()))->report((int) ($_GET['days'] ?? 30));
        $title = 'Аналитика - Моностейн';
        $description = 'Удержание, воронка новичков и доходы магазина';
        require dirname(__DIR__) . '/templates/analytics.php';
    }

    private function renderStatus(): void
    {
        $viewer = $this->requireAuth();
        if (($viewer['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $statusData = (new \Stain\Services\StatusService(Database::pdo()))->snapshot();
        $title = 'Состояние сервиса - Моностейн';
        $description = 'Игроки, партии, фоновые процессы и ошибки';
        require dirname(__DIR__) . '/templates/status.php';
    }

    private function renderTournaments(): void
    {
        $viewer = $this->requireAuth();
        $tourData = $this->tournamentService->page($viewer);
        $title = 'Турниры - Моностейн';
        $description = 'Турниры выходного дня: столы по 3–4 игрока, двое лучших проходят дальше';
        require dirname(__DIR__) . '/templates/tournaments.php';
    }

    private function renderTrades(): void
    {
        $viewer = $this->requireAuth();
        $tradeData = $this->itemTradeService->page($viewer);
        $title = 'Обмен - Моностейн';
        $description = 'Обмен оформлением с друзьями: вещь на вещь';
        require dirname(__DIR__) . '/templates/trades.php';
    }

    private function renderModeration(): void
    {
        $viewer = $this->requireAuth();
        $modData = $this->moderationService->pageData($viewer);
        $title = 'Модерация - Моностейн';
        $description = 'Правила общения, журнал наказаний и апелляции';
        require dirname(__DIR__) . '/templates/moderation.php';
    }

    private function handleModerationApi(string $what, int $id = 0, string $sub = ''): void
    {
        $actor = $this->requireAuth();
        $in = $this->jsonInput();
        $m = $this->moderationService;
        if ($what === 'report') {
            $this->respondJson($m->report($actor, (string) ($in['game_id'] ?? ''), (int) ($in['player_id'] ?? 0), (string) ($in['reason'] ?? ''), (string) ($in['comment'] ?? '')), 201);
            return;
        }
        if ($what === 'decide') {
            $this->respondJson($m->decide($actor, $id, (string) ($in['decision'] ?? ''), (string) ($in['note'] ?? '')));
            return;
        }
        if ($what === 'sanction' && $sub === 'appeal') {
            $m->appeal($actor, $id, (string) ($in['text'] ?? ''));
            $this->respondJson(['ok' => true]);
            return;
        }
        if ($what === 'sanction' && $sub === 'appeal-decision') {
            $m->decideAppeal($actor, $id, ($in['accept'] ?? false) === true, (string) ($in['answer'] ?? ''));
            $this->respondJson(['ok' => true]);
            return;
        }
        $this->respondJson(['error' => 'Not found', 'code' => 'NOT_FOUND'], 404);
    }

    private function handleMatchApi(string $method): void
    {
        $actor = $this->requireAuth();
        header('Cache-Control: no-store');
        $m = $this->matchService;
        if ($method === 'POST') {
            $this->respondJson($m->join($actor, (string) ($this->jsonInput()['mode'] ?? 'classic')));
            return;
        }
        if ($method === 'DELETE') {
            $m->leave($actor);
            $this->respondJson(['state' => 'idle']);
            return;
        }
        $this->respondJson($m->status($actor));
    }

    private function renderWatch(): void
    {
        $viewer = $this->requireAuth();
        $watch = $this->gameService->watchList();
        $title = 'Смотреть партии - Моностейн';
        $description = 'Идущие партии';
        require dirname(__DIR__) . '/templates/game_watch.php';
    }

    private function renderGameRoom(string $gameId): void
    {
        $invite = trim((string) ($_GET['invite'] ?? ''));
        if ($invite !== '' && $this->getCurrentUser() === null) {
            $this->renderInviteLanding($gameId, $invite);
            return;
        }
        $viewer = $this->requireAuth();
        if ($invite !== '') {
            try {
                $this->gameService->joinByInvite($viewer, $invite);
            } catch (\Throwable $e) {
                $roomNotice = $this->translateErrorMessage($e->getMessage());
            }
        }
        $room = $this->gameService->getRoom($viewer, $gameId);
        $title = ($room['board_name'] !== '' ? $room['board_name'] : 'Игра') . ' - Моностейн';
        $description = 'Игровая комната';
        $bodyClass = 'is-game';
        require dirname(__DIR__) . '/templates/game_room.php';
    }

    /** Гость по ссылке-приглашению: превью стола (и og-теги для мессенджеров) + вход с возвратом. */
    private function renderInviteLanding(string $gameId, string $token): void
    {
        $preview = $this->gameService->invitePreview($gameId, $token);
        if ($preview === null) {
            throw new \RuntimeException('Unauthorized');
        }
        $viewer = null;
        $base = rtrim(\Stain\Config::get('APP_URL', 'http://localhost:8080'), '/');
        $authBack = '/game/' . rawurlencode($gameId) . '?invite=' . rawurlencode($token);
        $canonical = $base . $authBack;
        $title = __('Вас зовут за стол - Моностейн');
        $description = $preview['host'] !== ''
            ? __('{host} зовёт сыграть в Моностейн: поле «{board}», за столом {n} из {max}.', ['host' => $preview['host'], 'board' => __($preview['board_name']), 'n' => $preview['players'], 'max' => $preview['max_players']])
            : __('Вас зовут сыграть в Моностейн: поле «{board}», за столом {n} из {max}.', ['board' => __($preview['board_name']), 'n' => $preview['players'], 'max' => $preview['max_players']]);
        $hideAuthPopup = true;
        header('Cache-Control: no-store');
        require dirname(__DIR__) . '/templates/invite_landing.php';
    }

    private function handleCreateGameApi(): void
    {
        $actor = $this->requireAuth();
        $this->respondJson($this->gameService->createGame($actor, $this->jsonInput()), 201);
    }

    private function handleMyActiveGamesApi(): void
    {
        $actor = $this->requireAuth();
        header('Cache-Control: no-store');
        $this->friendService?->touch((int) $actor['sub']);
        $this->respondJson(['games' => $this->gameService->activeGamesFor($actor), 'invites' => $this->gameService->pendingInvitesFor($actor)]);
    }

    private function handleQuickPlayApi(): void
    {
        $actor = $this->requireAuth();
        $this->respondJson($this->gameService->quickPlay($actor));
    }

    private function handleOpenGamesApi(): void
    {
        $actor = $this->requireAuth();
        $this->respondJson(['games' => $this->gameService->listOpenGames((int) $actor['sub'])]);
    }

    private function handleGameJoinApi(string $gameId): void
    {
        $actor = $this->requireAuth();
        $this->respondJson($this->gameService->joinOpen($actor, $gameId));
    }

    private function handleGameStartApi(string $gameId): void
    {
        $actor = $this->requireAuth();
        $this->gameService->startGame($actor, $gameId);
        $this->respondJson(['ok' => true]);
    }

    private function handleGameLeaveApi(string $gameId): void
    {
        $actor = $this->requireAuth();
        $this->gameService->leaveWaiting($actor, $gameId);
        $this->respondJson(['ok' => true]);
    }

    private function handleGameInviteApi(string $gameId): void
    {
        $actor = $this->requireAuth();
        $data = $this->jsonInput();
        $nickname = isset($data['nickname']) ? (string) $data['nickname'] : null;
        $invite = $this->gameService->createInvite($actor, $gameId, $nickname);
        $invite['url'] = rtrim(Config::get('APP_URL', ''), '/') . '/game/' . $gameId . '?invite=' . rawurlencode((string) $invite['token']);
        $this->respondJson($invite, 201);
    }

    private function handleJoinByInviteApi(): void
    {
        $actor = $this->requireAuth();
        $data = $this->jsonInput();
        $token = trim((string) ($data['token'] ?? ''));
        if ($token === '') {
            throw new \InvalidArgumentException('Не указан токен приглашения');
        }
        $this->respondJson($this->gameService->joinByInvite($actor, $token));
    }

    private function handleGameChatApi(string $gameId): void
    {
        $actor = $this->requireAuth();
        $data = $this->jsonInput();
        $msg = (string) ($data['message'] ?? '');
        $toPlayerId = isset($data['to_player_id']) && (int) $data['to_player_id'] > 0 ? (int) $data['to_player_id'] : null;
        $this->respondJson($this->gameService->postChat($actor, $gameId, $msg, $toPlayerId), 201);
    }

    private function handleGameStateApi(string $gameId): void
    {
        $actor = $this->requireAuth();
        $this->friendService?->touch((int) $actor['sub']);
        $since = (int) ($_GET['v'] ?? -1);
        $chat = max(0, (int) ($_GET['chat'] ?? 0));
        header('Cache-Control: no-store');
        $res = $this->gameService->poll($actor, $gameId, $since, $chat);
        // После партии — сколько осталось до своего клуба (порог CLUB_MIN_GAMES).
        if (($res['status'] ?? '') === 'finished' && (int) ($res['state']['me'] ?? -1) >= 0 && $this->clubService !== null) {
            $cp = $this->clubService->progressFor((int) $actor['sub']);
            if (!$cp['in_club']) {
                $res['club'] = $cp;
            }
        }
        $this->respondJson($res);
    }

    private function handleGameCommandApi(string $gameId): void
    {
        $actor = $this->requireAuth();
        $this->respondJson($this->gameService->command($actor, $gameId, $this->jsonInput()));
    }

    private function renderBoardTemplatesAdmin(): void
    {
        $viewer = $this->requireAuth();
        $templates = $this->gameService->listBoardTemplates($viewer);
        $review = $this->gameService->boardsForReview($viewer);
        $title = 'Поля игры - Моностейн';
        $description = 'Конструктор полей';
        require dirname(__DIR__) . '/templates/game_boards.php';
    }

    private function handleBoardTemplateCreate(): void
    {
        header('Location: /panel/game-boards/new');
        exit();
    }

    private function renderPlayerBoards(): void
    {
        $viewer = $this->requireAuth();
        $canAuthor = $this->gameService->canAuthorBoards($viewer);
        $myBoards = $this->gameService->myBoards($viewer);
        $title = 'Мои поля - Моностейн';
        $description = 'Свои поля с развилками для «Моностейн+»';
        require dirname(__DIR__) . '/templates/player_boards.php';
    }

    private function renderBoardTemplateEditor(?int $templateId, string $editorBase = '/panel/game-boards'): void
    {
        $viewer = $this->requireAuth();
        $editor = $this->gameService->getBoardEditorData($viewer, $templateId);
        $title = ($templateId === null ? 'Новое поле' : 'Редактор поля') . ' - Моностейн';
        $description = 'Редактор поля';
        $bodyClass = 'is-editor';
        require dirname(__DIR__) . '/templates/game_board_editor.php';
    }

    private function handleBoardSaveApi(?int $templateId): void
    {
        $actor = $this->requireAuth();
        $this->respondJson($this->gameService->saveBoard($actor, $this->jsonInput(), $templateId));
    }

    private function handleBoardSimulateApi(): void
    {
        $actor = $this->requireAuth();
        $this->respondJson($this->gameService->simulateBoard($actor, $this->jsonInput()));
    }

    // ------------------------------------------------------------------ магазин и платежи

    private function renderShop(): void
    {
        $viewer = $this->requireAuth();
        $shop = $this->shopService->storefront($viewer);
        $title = 'Магазин - Моностейн';
        $description = 'Фишки, кубики, темы поля, подписка и сезонный пропуск';
        require dirname(__DIR__) . '/templates/shop.php';
    }

    private function handleShopApi(): void
    {
        $actor = $this->requireAuth();
        header('Cache-Control: no-store');
        $this->respondJson($this->shopService->storefront($actor));
    }

    private function handleShopOrderCreateApi(): void
    {
        $actor = $this->requireAuth();
        $data = $this->jsonInput();
        $this->respondJson($this->shopService->createOrder($actor, (string) ($data['item_code'] ?? ''), (string) ($data['idempotency_key'] ?? '')), 201);
    }

    private function handleShopOrderGetApi(string $orderId): void
    {
        $actor = $this->requireAuth();
        header('Cache-Control: no-store');
        $this->respondJson($this->shopService->getOrder($actor, $orderId));
    }

    private function handleShopEquipApi(): void
    {
        $actor = $this->requireAuth();
        $data = $this->jsonInput();
        $this->respondJson($this->shopService->equip($actor, (string) ($data['code'] ?? '')));
    }

    /** Вебхук провайдера: без JWT, доверие только подписи. */
    private function handlePaymentWebhook(string $provider): void
    {
        $raw = (string) file_get_contents('php://input');
        $sig = (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? '');
        $this->respondJson($this->shopService->handleWebhook($provider, $raw, $sig));
    }

    private function renderPaymentEmulator(string $orderId): void
    {
        $viewer = $this->requireAuth();
        $order = $this->shopService->findOrderForUser($viewer, $orderId);
        $title = 'Оплата (тестовый режим) - Моностейн';
        $description = 'Эмулятор платёжной страницы';
        require dirname(__DIR__) . '/templates/pay_emulator.php';
    }

    private function handlePaymentEmulatorApi(string $orderId): void
    {
        $actor = $this->requireAuth();
        $data = $this->jsonInput();
        $this->respondJson($this->shopService->emulatorComplete($actor, $orderId, $data));
    }

    private function renderReceipt(string $orderId, string $kind): void
    {
        $viewer = $this->requireAuth();
        $receipt = $this->shopService->receipt($viewer, $orderId, $kind);
        $title = 'Чек - Моностейн';
        $description = 'Чек по заказу в магазине';
        require dirname(__DIR__) . '/templates/receipt.php';
    }

    private function renderPaymentsAdmin(): void
    {
        $viewer = $this->requireAuth();
        $orders = $this->shopService->adminOrders($viewer);
        $flash = (string) ($_GET['done'] ?? '');
        $title = 'Платежи - Моностейн';
        $description = 'Заказы, оплаты и возвраты';
        require dirname(__DIR__) . '/templates/payments_admin.php';
    }

    private function handleRefundDecision(string $orderId): void
    {
        $viewer = $this->requireAuth();
        $approve = ($_POST['decision'] ?? '') === 'approve';
        $this->shopService->decideRefund($viewer, $orderId, $approve, (string) ($_POST['note'] ?? ''));
        header('Location: /panel/payments?done=' . ($approve ? 'refunded' : 'declined'));
        exit();
    }

    private function translateErrorMessage(string $message): string
    {
        return match ($message) {
            'Unauthorized' => 'Требуется авторизация',
            'Forbidden' => 'Недостаточно прав для выполнения действия',
            'Not found', 'Post not found', 'Page not found', 'Game not found', 'Invite not found' => 'Запрошенный ресурс не найден',
            'Invalid role' => 'Указана недопустимая роль',
            default => $message,
        };
    }
}
