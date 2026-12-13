<?php
declare(strict_types=1);

namespace Stain;

use Stain\Http\Router;
use Stain\Http\SeoCrawlerHints;
use Stain\Config;
use Stain\Repositories\UserRepository;

trait AppRouteRegistration
{
    private function registerHttpRoutes(Router $r): void
    {
        $r->map('GET', '#^/$#', function (): void {
            $this->renderHome();
        });
        $r->map('POST', '#^/panel/posts$#', function (): void {
            $this->createPostFromHome();
        });
        $r->map('POST', '#^/panel/pages$#', function (): void {
            $this->createPageFromAdmin();
        });
        $r->map('GET', '#^/auth$#', function (): void {
            $this->renderAuth();
        });
        $r->map('GET', '#^/profile$#', function (): void {
            $this->renderProfile();
        });
        $r->map('POST', '#^/profile$#', function (): void {
            $this->handleProfileUpdate();
        });
        $r->map('POST', '#^/profile/password$#', function (): void {
            $this->handleProfilePasswordUpdate();
        });
        $r->map('GET', '#^/game/new$#', function (): void {
            $this->renderNewGame();
        });
        $r->map('GET', '#^/game/invites$#', function (): void {
            $this->renderInvites();
        });
        $r->map('GET', '#^/game$#', function (): void {
            $this->renderGames();
        });
        $r->map('GET', '#^/friends$#', function (): void {
            $this->renderFriends();
        });
        $r->map('GET', '#^/api/v1/friends$#', function (): void {
            $this->handleFriendsApi('GET', null, null);
        });
        $r->map('POST', '#^/api/v1/friends$#', function (): void {
            $this->handleFriendsApi('POST', null, null);
        });
        $r->map('POST', '#^/api/v1/friends/([0-9]+)/(accept|invite)$#', function (array $m): void {
            $this->handleFriendsApi('POST', (int) $m[1], (string) $m[2]);
        });
        $r->map('DELETE', '#^/api/v1/friends/([0-9]+)$#', function (array $m): void {
            $this->handleFriendsApi('DELETE', (int) $m[1], null);
        });
        $r->map('POST', '#^/api/v1/friends/from-game/([a-f0-9-]{36})$#', function (array $m): void {
            $actor = $this->requireAuth();
            $this->respondJson(['sent' => $this->friendService->requestFromGame($actor, (string) $m[1])]);
        });
        $r->map('POST', '#^/api/v1/push/(subscribe|unsubscribe)$#', function (array $m): void {
            $actor = $this->requireAuth();
            $in = $this->jsonInput();
            if ($m[1] === 'subscribe') {
                $keys = (array) ($in['keys'] ?? []);
                $this->pushService->subscribe($actor, (string) ($in['endpoint'] ?? ''), (string) ($keys['p256dh'] ?? ''), (string) ($keys['auth'] ?? ''));
            } else {
                $this->pushService->unsubscribe($actor, (string) ($in['endpoint'] ?? ''));
            }
            $this->respondJson(['ok' => true]);
        });
        $r->map('GET', '#^/auth/oauth/(vk|yandex)$#', function (array $m): void {
            $this->handleOAuthStart((string) $m[1]);
        });
        $r->map('GET', '#^/auth/oauth/(vk|yandex)/callback$#', function (array $m): void {
            $this->handleOAuthCallback((string) $m[1]);
        });
        $r->map('GET', '#^/lang/(ru|en)$#', function (array $m): void {
            $this->handleLanguage((string) $m[1]);
        });
        $r->map('GET', '#^/r/([a-z2-9]{6,12})$#', function (array $m): void {
            $this->handleReferralLink((string) $m[1]);
        });
        $r->map('GET', '#^/clubs$#', function (): void {
            $this->renderClubs();
        });
        $r->map('GET', '#^/clubs/([0-9]+)$#', function (array $m): void {
            $this->renderClubs((int) $m[1]);
        });
        $r->map('POST', '#^/api/v1/clubs(?:/(leave|[0-9]+/[a-z]+))?$#', function (array $m): void {
            $this->handleClubApi((string) ($m[1] ?? ''));
        });
        $r->map('GET', '#^/tournaments$#', function (): void {
            $this->renderTournaments();
        });
        $r->map('GET', '#^/api/v1/tournaments$#', function (): void {
            header('Cache-Control: no-store');
            $this->respondJson($this->tournamentService->page($this->requireAuth()));
        });
        $r->map('POST', '#^/api/v1/tournaments$#', function (): void {
            $actor = $this->requireAuth();
            $in = $this->jsonInput();
            $this->respondJson($this->tournamentService->create($actor, (string) ($in['title'] ?? ''), (string) ($in['mode'] ?? 'classic'), (int) ($in['starts_at'] ?? 0), (int) ($in['max_players'] ?? 32)), 201);
        });
        $r->map('POST', '#^/api/v1/tournaments/([0-9]+)/(register|unregister)$#', function (array $m): void {
            $actor = $this->requireAuth();
            $this->respondJson($m[2] === 'register' ? $this->tournamentService->register($actor, (int) $m[1]) : $this->tournamentService->unregister($actor, (int) $m[1]));
        });
        $r->map('GET', '#^/trades$#', function (): void {
            $this->renderTrades();
        });
        $r->map('GET', '#^/api/v1/trades/items/([0-9]+)$#', function (array $m): void {
            $actor = $this->requireAuth();
            $this->respondJson(['items' => $this->itemTradeService->friendItems($actor, (int) $m[1])]);
        });
        $r->map('POST', '#^/api/v1/trades$#', function (): void {
            $actor = $this->requireAuth();
            $in = $this->jsonInput();
            $this->respondJson($this->itemTradeService->offer($actor, (int) ($in['to'] ?? 0), (array) ($in['give'] ?? []), (array) ($in['get'] ?? [])), 201);
        });
        $r->map('POST', '#^/api/v1/trades/([0-9]+)/(accept|decline|cancel)$#', function (array $m): void {
            $actor = $this->requireAuth();
            $this->respondJson($this->itemTradeService->decide($actor, (int) $m[1], (string) $m[2]));
        });
        $r->map('GET', '#^/moderation$#', function (): void {
            $this->renderModeration();
        });
        $r->map('POST', '#^/api/v1/reports$#', function (): void {
            $this->handleModerationApi('report');
        });
        $r->map('POST', '#^/api/v1/moderation/reports/([0-9]+)$#', function (array $m): void {
            $this->handleModerationApi('decide', (int) $m[1]);
        });
        $r->map('POST', '#^/api/v1/moderation/sanctions/([0-9]+)/(appeal|appeal-decision)$#', function (array $m): void {
            $this->handleModerationApi('sanction', (int) $m[1], (string) $m[2]);
        });
        $r->map('GET', '#^/rating$#', function (): void {
            $this->renderRating();
        });
        foreach (['GET', 'POST', 'DELETE'] as $method) {
            $r->map($method, '#^/api/v1/match$#', function () use ($method): void {
                $this->handleMatchApi($method);
            });
        }
        $r->map('GET', '#^/watch$#', function (): void {
            $this->renderWatch();
        });
        $r->map('GET', '#^/game/([a-f0-9-]+)$#', function (array $m): void {
            $this->renderGameRoom((string) $m[1]);
        });
        // legacy redirects
        $r->map('GET', '#^/games/new$#', function (): void { header('Location: /game/new', true, 301); exit(); });
        $r->map('GET', '#^/games/invites$#', function (): void { header('Location: /game/invites', true, 301); exit(); });
        $r->map('GET', '#^/games$#', function (): void { header('Location: /game', true, 301); exit(); });
        $r->map('GET', '#^/games/([a-f0-9-]+)$#', function (array $m): void { header('Location: /game/' . $m[1], true, 301); exit(); });
        $r->map('GET', '#^/(offer|refunds|privacy)$#', function (array $m): ?bool {
            return $this->renderLegal((string) $m[1]);
        });
        $r->map('GET', '#^/feedback$#', function (): void {
            $this->renderFeedback();
        });
        $r->map('GET', '#^/auth/logout$#', function (): void {
            $this->handleLogout();
        });
        $r->map('POST', '#^/auth/login$#', function (): void {
            $this->handleAuthLogin();
        });
        $r->map('POST', '#^/auth/register$#', function (): void {
            $this->handleAuthRegister();
        });
        $r->map('GET', '#^/panel$#', function (): void {
            $this->renderPanel('posts');
        });
        $r->map('GET', '#^/panel/posts$#', function (): void {
            $this->renderPanel('posts');
        });
        $r->map('GET', '#^/panel/pages$#', function (): void {
            $this->renderPanel('pages');
        });
        $r->map('GET', '#^/panel/games$#', function (): void {
            $this->renderPanel('games');
        });
        $r->map('GET', '#^/panel/users$#', function (): void {
            $this->renderUsers();
        });
        $r->map('GET', '#^/panel/users/new$#', function (): void {
            $this->renderNewUser();
        });
        $r->map('POST', '#^/panel/users/new$#', function (): void {
            $this->handleCreateUser();
        });
        $r->map('POST', '#^/panel/users/([0-9]+)/delete$#', function (array $m): void {
            $this->handleDeleteUser((int) $m[1]);
        });
        $r->map('GET', '#^/panel/media$#', function (): void {
            $this->renderMediaLibrary();
        });
        $r->map('GET', '#^/boards$#', function (): void {
            $this->renderPlayerBoards();
        });
        $r->map('GET', '#^/boards/new$#', function (): void {
            $this->renderBoardTemplateEditor(null, '/boards');
        });
        $r->map('GET', '#^/boards/([0-9]+)/edit$#', function (array $m): void {
            $this->renderBoardTemplateEditor((int) $m[1], '/boards');
        });
        $r->map('POST', '#^/api/v1/boards/([0-9]+)/review$#', function (array $m): void {
            $actor = $this->requireAuth();
            $in = $this->jsonInput();
            $this->gameService->reviewBoard($actor, (int) $m[1], ($in['approve'] ?? false) === true, (string) ($in['note'] ?? ''));
            $this->respondJson(['ok' => true]);
        });
        $r->map('GET', '#^/panel/game-boards$#', function (): void {
            $this->renderBoardTemplatesAdmin();
        });
        $r->map('POST', '#^/panel/game-boards$#', function (): void {
            $this->handleBoardTemplateCreate();
        });
        $r->map('GET', '#^/panel/game-boards/new$#', function (): void {
            $this->renderBoardTemplateEditor(null);
        });
        $r->map('GET', '#^/panel/game-boards/([0-9]+)/edit$#', function (array $m): void {
            $this->renderBoardTemplateEditor((int) $m[1]);
        });
        $r->map('GET', '#^/panel/categories$#', function (): void {
            $this->renderCategories();
        });
        $r->map('GET', '#^/panel/categories/new$#', function (): void {
            $this->renderNewCategory();
        });
        $r->map('POST', '#^/panel/categories$#', function (): void {
            $this->handleCreateCategory();
        });
        $r->map('POST', '#^/panel/categories/([0-9]+)/delete$#', function (array $m): void {
            $this->handleDeleteCategory((int) $m[1]);
        });
        $r->map('GET', '#^/panel/categories/([0-9]+)/edit$#', function (array $m): void {
            $this->renderEditCategory((int) $m[1]);
        });
        $r->map('POST', '#^/panel/categories/([0-9]+)/edit$#', function (array $m): void {
            $this->handleEditCategory((int) $m[1]);
        });
        $r->map('POST', '#^/panel/users/([0-9]+)/role$#', function (array $m): void {
            $this->handleUserRoleUpdate((int) $m[1]);
        });
        $r->map('GET', '#^/panel/posts/new$#', function (): void {
            $this->renderNewPost();
        });
        $r->map('GET', '#^/panel/pages/new$#', function (): void {
            $this->renderNewPage();
        });
        $r->map('GET', '#^/panel/pages/([0-9]+)/edit$#', function (array $m): void {
            $this->renderEditPage((int) $m[1]);
        });
        $r->map('POST', '#^/panel/pages/([0-9]+)/edit$#', function (array $m): void {
            $this->handleEditPage((int) $m[1]);
        });
        $r->map('POST', '#^/panel/pages/([0-9]+)/delete$#', function (array $m): void {
            $this->handleDeletePage((int) $m[1]);
        });
        $r->map('POST', '#^/panel/posts/([0-9]+)/media$#', function (array $m): void {
            $this->handlePostMediaUpload((int) $m[1]);
        });
        $r->map('GET', '#^/post/([a-z0-9\.-]+\.html)$#', function (array $m): void {
            $this->redirectLegacyPostSlug($m[1]);
        });
        $r->map('GET', '#^/([a-z0-9\.-]+\.html)$#', function (array $m): ?bool {
            $reserved = ['services.html', 'contacts.html', 'about.html'];
            if (in_array($m[1], $reserved, true) || !str_starts_with($m[1], 'panel')) {
                $this->renderPage($m[1]);

                return true;
            }

            return false;
        });
        $r->map('GET', '#^/([a-z0-9-]+)/([a-z0-9\.-]+\.html)$#', function (array $m): ?bool {
            $reserved = ['panel', 'auth', 'api', 'page', 'post', 'assets', 'media'];
            if (!in_array($m[1], $reserved, true)) {
                $this->renderPostInCategory($m[1], $m[2]);

                return true;
            }

            return false;
        });
        $r->map('GET', '#^/panel/posts/([0-9]+)/edit$#', function (array $m): void {
            $this->renderEditPost((int) $m[1]);
        });
        $r->map('POST', '#^/panel/posts/([0-9]+)/edit$#', function (array $m): void {
            $this->handleEditPost((int) $m[1]);
        });
        $r->map('POST', '#^/panel/posts/([0-9]+)/delete$#', function (array $m): void {
            $this->handleDeletePost((int) $m[1]);
        });
        $r->map('GET', '#^/sitemap\.xml$#', function (): void {
            $this->renderSitemap();
        });
        $r->map('GET', '#^/robots\.txt$#', function (): void {
            $this->respondText(SeoCrawlerHints::robotsTxtBody(Config::get('APP_URL', 'http://localhost:8080')));
        });
        $r->map('GET', '#^/site-map$#', function (): void {
            $this->renderHtmlSitemap();
        });
        $r->map('GET', '#^/media/([0-9]+)$#', function (array $m): void {
            $this->serveMedia((int) $m[1]);
        });

        $r->map('GET', '#^/api/v1/auth/availability$#', function (): void {
            $email = (string) ($_GET['email'] ?? '');
            $nickname = (string) ($_GET['nickname'] ?? '');
            $this->respondJson($this->authService->checkRegistrationAvailability($email, $nickname));
        });
        $r->map('POST', '#^/api/v1/auth/register$#', function (): void {
            $data = $this->jsonInput();
            $res = $this->authService->register(
                (string) ($data['email'] ?? ''),
                (string) ($data['password'] ?? ''),
                (string) ($data['nickname'] ?? '')
            );
            $this->attachReferral((int) $res['user']['id']);
            $this->respondJson($res, 201);
        });
        $r->map('POST', '#^/api/v1/auth/login$#', function (): void {
            $data = $this->jsonInput();
            $result = $this->authService->login((string) ($data['email'] ?? ''), (string) ($data['password'] ?? ''));
            $this->setWebAuthCookie($result['token']);
            $this->respondJson($result);
        });
        $r->map('GET', '#^/api/v1/public/posts$#', function (): void {
            $offset = max(0, (int) ($_GET['offset'] ?? 0));
            $limit = max(1, min(10, (int) ($_GET['limit'] ?? 10)));
            $category = trim((string) ($_GET['category'] ?? ''));
            if ($category !== '' && $this->categoryRepository->findBySlug($category) !== null) {
                $items = $this->postService->listPublishedInCategory($category, $limit, $offset);
                $this->respondJson([
                    'items' => $items,
                    'has_more' => $this->postService->hasMorePublishedInCategory($category, $offset + count($items)),
                ]);
            } else {
                $items = $this->postService->listPublished($limit, $offset);
                $this->respondJson(['items' => $items, 'has_more' => $this->postService->hasMorePublished($offset + count($items))]);
            }
        });
        $r->map('GET', '#^/api/v1/posts$#', function (): void {
            $actor = $this->requireAuth();
            $offset = max(0, (int) ($_GET['offset'] ?? 0));
            $limit = max(1, min(50, (int) ($_GET['limit'] ?? 50)));
            $items = $this->postService->listForActor($actor, 'post', $limit, $offset);
            $this->respondJson([
                'items' => $items,
                'has_more' => count($items) === $limit,
            ]);
        });
        $r->map('GET', '#^/api/v1/pages$#', function (): void {
            $actor = $this->requireAuth();
            if (($actor['role'] ?? '') !== 'admin') {
                throw new \RuntimeException('Forbidden');
            }
            $this->respondJson(['items' => $this->postService->listForActor($actor, 'page')]);
        });
        $r->map('GET', '#^/api/v1/users$#', function (): void {
            $actor = $this->requireAuth();
            if (($actor['role'] ?? '') !== 'admin') {
                throw new \RuntimeException('Forbidden');
            }
            $usersRepo = new UserRepository(Database::pdo());
            $this->respondJson(['items' => $usersRepo->listAll()]);
        });
        $r->map(['PUT', 'PATCH'], '#^/api/v1/users/([0-9]+)$#', function (array $m): void {
            $actor = $this->requireAuth();
            if (($actor['role'] ?? '') !== 'admin') {
                throw new \RuntimeException('Forbidden');
            }
            $data = $this->jsonInput();
            $role = (string) ($data['role'] ?? '');
            if (!in_array($role, ['admin', 'author', 'player'], true)) {
                throw new \InvalidArgumentException('Invalid role');
            }
            $usersRepo = new UserRepository(Database::pdo());
            $usersRepo->updateRole((int) $m[1], $role);
            $this->respondJson(['ok' => true]);
        });
        $r->map('POST', '#^/api/v1/posts$#', function (): void {
            $actor = $this->requireAuth();
            $data = $this->jsonInput();
            $this->respondJson($this->postService->create($actor, $data, 'post'), 201);
        });
        $r->map('POST', '#^/api/v1/pages$#', function (): void {
            $actor = $this->requireAuth();
            if (($actor['role'] ?? '') !== 'admin') {
                throw new \RuntimeException('Forbidden');
            }
            $data = $this->jsonInput();
            $this->respondJson($this->postService->create($actor, $data, 'page'), 201);
        });
        $r->map(['PUT', 'PATCH'], '#^/api/v1/posts/([0-9]+)$#', function (array $m): void {
            $actor = $this->requireAuth();
            $data = $this->jsonInput();
            $this->respondJson($this->postService->update($actor, (int) $m[1], $data, 'post'));
        });
        $r->map(['PUT', 'PATCH'], '#^/api/v1/pages/([0-9]+)$#', function (array $m): void {
            $actor = $this->requireAuth();
            $data = $this->jsonInput();
            $this->respondJson($this->postService->update($actor, (int) $m[1], $data, 'page'));
        });
        $r->map('GET', '#^/api/v1/media$#', function (): void {
            $actor = $this->requireAuth();
            $offset = max(0, (int) ($_GET['offset'] ?? 0));
            $limit = max(1, min(100, (int) ($_GET['limit'] ?? 10)));
            $slice = $this->mediaService->listSliceForAdmin($actor, $offset, $limit);
            $this->respondJson($slice);
        });
        $r->map('POST', '#^/api/v1/media$#', function (): void {
            $actor = $this->requireAuth();
            $file = $_FILES['file'] ?? [];
            $media = $this->mediaService->store($actor, is_array($file) ? $file : []);
            $this->respondJson([
                'id' => (int) $media['id'],
                'url' => '/media/' . $media['id'],
                'kind' => (string) $media['kind'],
                'mime_type' => $media['mime_type'],
                'size_bytes' => (int) $media['size_bytes'],
                'original_name' => (string) ($media['original_name'] ?? ''),
            ], 201);
        });
        $r->map('DELETE', '#^/api/v1/media/([0-9]+)$#', function (array $m): void {
            $actor = $this->requireAuth();
            $this->mediaService->delete($actor, (int) $m[1]);
            $this->respondJson(['ok' => true]);
        });
        $r->map('POST', '#^/api/v1/feedback$#', function (): void {
            $this->handleFeedbackApi();
        });
        $r->map('POST', '#^/api/v1/game$#', function (): void {
            $this->handleCreateGameApi();
        });
        $r->map('GET', '#^/shop$#', function (): void {
            $this->renderShop();
        });
        $r->map('GET', '#^/pay/emulator/([a-f0-9-]{36})$#', function (array $m): void {
            $this->renderPaymentEmulator($m[1]);
        });
        $r->map('GET', '#^/api/v1/shop$#', function (): void {
            $this->handleShopApi();
        });
        $r->map('POST', '#^/api/v1/shop/orders$#', function (): void {
            $this->handleShopOrderCreateApi();
        });
        $r->map('GET', '#^/api/v1/shop/orders/([a-f0-9-]{36})$#', function (array $m): void {
            $this->handleShopOrderGetApi($m[1]);
        });
        $r->map('POST', '#^/api/v1/shop/streak$#', function (): void {
            $actor = $this->requireAuth();
            $this->respondJson($this->shopService->claimStreak($actor));
        });
        $r->map('POST', '#^/api/v1/shop/equip$#', function (): void {
            $this->handleShopEquipApi();
        });
        $r->map('POST', '#^/api/v1/payments/webhook/([a-z]+)$#', function (array $m): void {
            $this->handlePaymentWebhook($m[1]);
        });
        $r->map('POST', '#^/api/v1/pay/emulator/([a-f0-9-]{36})$#', function (array $m): void {
            $this->handlePaymentEmulatorApi($m[1]);
        });
        $r->map('POST', '#^/api/v1/shop/orders/([a-f0-9-]{36})/refund$#', function (array $m): void {
            $actor = $this->requireAuth();
            $data = $this->jsonInput();
            $this->respondJson($this->shopService->requestRefund($actor, $m[1], (string) ($data['reason'] ?? '')));
        });
        $r->map('GET', '#^/shop/receipt/([a-f0-9-]{36})/(income|income_return)$#', function (array $m): void {
            $this->renderReceipt($m[1], $m[2]);
        });
        $r->map('GET', '#^/panel/payments$#', function (): void {
            $this->renderPaymentsAdmin();
        });
        $r->map('POST', '#^/panel/payments/([a-f0-9-]{36})/refund$#', function (array $m): void {
            $this->handleRefundDecision($m[1]);
        });
        $r->map('GET', '#^/panel/analytics$#', function (): void {
            $this->renderAnalytics();
        });
        $r->map('GET', '#^/panel/status$#', function (): void {
            $this->renderStatus();
        });
        $r->map('GET', '#^/api/v1/admin/status$#', function (): void {
            $actor = $this->requireAuth();
            if (($actor['role'] ?? '') !== 'admin') {
                throw new \RuntimeException('Forbidden');
            }
            header('Cache-Control: no-store');
            $this->respondJson((new \Stain\Services\StatusService(\Stain\Database::pdo()))->snapshot());
        });
        $r->map('GET', '#^/api/v1/health$#', function (): void {
            $this->handleHealthApi();
        });
        $r->map('GET', '#^/api/v1/game/mine$#', function (): void {
            $this->handleMyActiveGamesApi();
        });
        $r->map('POST', '#^/api/v1/game/quick$#', function (): void {
            $this->handleQuickPlayApi();
        });
        $r->map('GET', '#^/api/v1/game/open$#', function (): void {
            $this->handleOpenGamesApi();
        });
        $r->map('POST', '#^/api/v1/game/join$#', function (): void {
            $this->handleJoinByInviteApi();
        });
        $r->map('POST', '#^/api/v1/game/([a-f0-9-]{36})/join$#', function (array $m): void {
            $this->handleGameJoinApi((string) $m[1]);
        });
        $r->map('POST', '#^/api/v1/game/([a-f0-9-]{36})/start$#', function (array $m): void {
            $this->handleGameStartApi((string) $m[1]);
        });
        $r->map('POST', '#^/api/v1/game/([a-f0-9-]{36})/leave$#', function (array $m): void {
            $this->handleGameLeaveApi((string) $m[1]);
        });
        $r->map('POST', '#^/api/v1/game/([a-f0-9-]{36})/invites$#', function (array $m): void {
            $this->handleGameInviteApi((string) $m[1]);
        });
        $r->map('GET', '#^/api/v1/game/([a-f0-9-]{36})/dice$#', function (array $m): void {
            $actor = $this->requireAuth();
            header('Cache-Control: private, max-age=60');
            $this->respondJson($this->gameService->diceCheck($actor, (string) $m[1]));
        });
        $r->map('GET', '#^/api/v1/game/([a-f0-9-]{36})/state$#', function (array $m): void {
            $this->handleGameStateApi((string) $m[1]);
        });
        $r->map('POST', '#^/api/v1/game/([a-f0-9-]{36})/commands$#', function (array $m): void {
            $this->handleGameCommandApi((string) $m[1]);
        });
        $r->map('POST', '#^/api/v1/game/([a-f0-9-]{36})/react$#', function (array $m): void {
            $actor = $this->requireAuth();
            $this->respondJson($this->gameService->postReaction($actor, (string) $m[1], (string) ($this->jsonInput()['code'] ?? '')));
        });
        $r->map('POST', '#^/api/v1/game/([a-f0-9-]{36})/chat$#', function (array $m): void {
            $this->handleGameChatApi((string) $m[1]);
        });
        $r->map('POST', '#^/api/v1/boards$#', function (): void {
            $this->handleBoardSaveApi(null);
        });
        $r->map('POST', '#^/api/v1/boards/simulate$#', function (): void {
            $this->handleBoardSimulateApi();
        });
        $r->map('POST', '#^/api/v1/boards/([0-9]+)$#', function (array $m): void {
            $this->handleBoardSaveApi((int) $m[1]);
        });

        $r->map('GET', '#^/([a-z0-9-]+)$#', function (array $m): ?bool {
            $seg = $m[1];
            $reservedSingle = ['panel', 'auth', 'api', 'assets', 'media', 'feedback', 'post', 'page', 'sitemap', 'robots', 'txt', 'games', 'game', 'profile', 'shop', 'pay', 'watch', 'friends', 'rating', 'moderation', 'boards', 'trades', 'tournaments', 'clubs', 'r'];
            if (in_array($seg, $reservedSingle, true)) {
                return false;
            }
            $catRow = $this->categoryRepository->findBySlug($seg);
            if ($catRow !== null) {
                $this->renderCategoryArchive($seg, $catRow);

                return true;
            }

            return false;
        });
    }
}
