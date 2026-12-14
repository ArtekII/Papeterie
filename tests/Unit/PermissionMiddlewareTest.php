<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\PermissionMiddleware;
use App\Utils\Config;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use flight\net\Router;
use flight\Session;
use PHPUnit\Framework\TestCase;

class PermissionMiddlewareTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var Engine */
    private $app;
    /** @var Session */
    private $session;
    /** @var int|null */
    private $userId = 1;
    /** @var Response */
    private $response;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $sql = file_get_contents(__DIR__ . '/../../migrations/20261208092844_create_papeterie_schema.sql');
        self::assertIsString($sql);
        $this->db->exec($sql);
        $this->db->runQuery('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)',
            ['Alice', 'alice@example.com', 'unused', 'user']);
        $migration = file_get_contents(__DIR__ . '/../../migrations/20261211000001_email_verification_and_request_limits.sql');
        self::assertIsString($migration);
        $this->db->exec($migration);
        $this->session = $this->createMock(Session::class);
        $this->session->method('get')->willReturnCallback(function (string $key) {
            return $key === 'user_id' ? $this->userId : null;
        });
        $this->session->method('delete')->willReturnCallback(function (string $key): Session {
            if ($key === 'user_id') { $this->userId = null; }
            return $this->session;
        });
        $this->app = new Engine();
        $this->response = new Response();
        $this->app->map('response', function (): Response { return $this->response; });
        $this->app->map('halt', function (int $status): void { $this->response->status($status); });
    }

    private function guard(): PermissionMiddleware
    {
        return new PermissionMiddleware($this->app, $this->session, $this->db,
            new Config(['app' => ['base_url' => '/shop']]), new Permissions());
    }

    public function testClientRoutesEnforceRolesForGetAndPost(): void
    {
        $app = $this->app;
        $guard = $this->guard();
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->with(\App\Middleware\PermissionMiddleware::class)->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';
        foreach (['user', 'manager', 'admin', 'unknown'] as $role) {
            $this->db->runQuery('UPDATE users SET role = ?', [$role]);
            foreach ($router->getRoutes() as $route) {
                if (strpos($route->pattern, '/clients') !== 0 && strpos($route->pattern, '/commandes') !== 0) { continue; }
                $middleware = end($route->middleware);
                self::assertInstanceOf(PermissionMiddleware::class, $middleware);
                $canDelete = in_array($role, ['manager', 'admin'], true);
                $allowed = $role !== 'unknown' && (strpos($route->pattern, '/supprimer') === false || $canDelete);
                $this->response->status(200);
                self::assertSame($allowed, $middleware->before([]), $role . ': ' . $route->pattern);
                if (!$allowed) { self::assertSame(403, $this->response->status()); }
            }
        }
    }

    public function testGuestRedirectAndDeletedAccounts(): void
    {
        $guard = $this->guard()->requiring('clients.view');
        $this->userId = null;
        self::assertFalse($guard->before([]));
        self::assertSame(303, $this->response->status());
        self::assertSame('/shop/connexion', $this->response->getHeader('Location'));
        $this->userId = 1;
        $this->db->exec("UPDATE users SET deleted_at = '2026-12-08'");
        self::assertFalse($guard->before([]));
        self::assertNull($this->userId);
    }

    public function testRoleChangesApplyToExistingSession(): void
    {
        $guard = $this->guard()->requiring('clients.delete');
        self::assertFalse($guard->before([]));
        $this->db->exec("UPDATE users SET role = 'manager'");
        self::assertTrue($guard->before([]));
        $this->db->exec("UPDATE users SET role = 'user'");
        self::assertFalse($guard->before([]));
    }

    public function testGuestOnlyPagesRedirectMembers(): void
    {
        foreach (['auth.login', 'auth.register'] as $permission) {
            self::assertFalse($this->guard()->requiring($permission)->before([]));
            self::assertSame('/shop/compte', $this->response->getHeader('Location'));
            self::assertSame(303, $this->response->status());
        }
        $this->userId = null;
        self::assertTrue($this->guard()->requiring('auth.login')->before([]));
        self::assertTrue($this->guard()->requiring('auth.register')->before([]));
    }

    public function testArchiveRoutesProtectEveryActionWithAuthenticationCsrfAndTheCorrectRole(): void
    {
        $app = $this->app;
        $guard = $this->guard();
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->with(PermissionMiddleware::class)->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';
        foreach (['user', 'manager', 'admin', 'unknown'] as $role) {
            $this->db->runQuery('UPDATE users SET role = ?', [$role]);
            $checked = 0;
            foreach ($router->getRoutes() as $route) {
                if (strpos($route->pattern, '/archives') !== 0) continue;
                $checked++;
                self::assertContains(\App\Middleware\AuthMiddleware::class, $route->middleware);
                self::assertContains(\App\Middleware\CsrfMiddleware::class, $route->middleware);
                $middleware = end($route->middleware);
                self::assertInstanceOf(PermissionMiddleware::class, $middleware);
                $purge = strpos($route->pattern, '/supprimer') !== false;
                $allowed = $purge ? $role === 'admin' : in_array($role, ['manager', 'admin'], true);
                self::assertSame($allowed, $middleware->before([]), $role . ' ' . $route->pattern);
                if (in_array($route->callback[1], ['archive', 'purge', 'restore'], true)) {
                    self::assertContains('POST', $route->methods);
                    self::assertNotContains('GET', $route->methods);
                    self::assertNotContains('HEAD', $route->methods);
                }
            }
            self::assertSame(6, $checked);
        }
    }

    public function testProfileWritesRequirePostAuthenticationCsrfAndProfilePermissions(): void
    {
        $app = $this->app;
        $guard = $this->guard();
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->with(PermissionMiddleware::class)->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';
        $checked = 0;
        foreach ($router->getRoutes() as $route) {
            if (!in_array($route->callback[1], ['updateProfile', 'changePassword'], true)) continue;
            $checked++;
            self::assertContains('POST', $route->methods);
            self::assertNotContains('GET', $route->methods);
            self::assertNotContains('HEAD', $route->methods);
            self::assertContains(\App\Middleware\AuthMiddleware::class, $route->middleware);
            self::assertContains(\App\Middleware\CsrfMiddleware::class, $route->middleware);
            $middleware = end($route->middleware);
            self::assertInstanceOf(PermissionMiddleware::class, $middleware);
            foreach (['user', 'manager', 'admin', 'unknown'] as $role) {
                $this->db->runQuery('UPDATE users SET role = ?', [$role]);
                self::assertSame($role !== 'unknown', $middleware->before([]));
            }
            $this->userId = null;
            self::assertFalse($middleware->before([]));
            $this->userId = 1;
        }
        self::assertSame(2, $checked);
    }

    public function testMissingAndUnknownPermissionsAreDenied(): void
    {
        self::assertFalse($this->guard()->before([]));
        self::assertFalse($this->guard()->requiring('typo')->before([]));
        self::assertSame(403, $this->response->status());
    }

    public function testEveryAdminRouteRejectsOtherRolesAndRoleWritesRequirePostAndCsrf(): void
    {
        $app = $this->app;
        $guard = $this->guard();
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';
        $checked = 0;
        foreach ($router->getRoutes() as $route) {
            if (strpos($route->pattern, '/admin/') !== 0) continue;
            $checked++;
            self::assertContains(\App\Middleware\AuthMiddleware::class, $route->middleware);
            self::assertContains(\App\Middleware\CsrfMiddleware::class, $route->middleware);
            $middleware = end($route->middleware);
            self::assertInstanceOf(PermissionMiddleware::class, $middleware);
            foreach (['user', 'manager', 'admin', 'unknown'] as $role) {
                $this->db->runQuery('UPDATE users SET role = ?', [$role]);
                self::assertSame($role === 'admin', $middleware->before([]), $route->pattern . ' ' . $role);
            }
            $this->db->exec('UPDATE users SET email_verified_at = NULL');
            self::assertFalse($middleware->before([]));
            $this->db->exec('UPDATE users SET email_verified_at = CURRENT_TIMESTAMP');
            if ($route->callback[1] === 'changeRole') {
                self::assertContains('POST', $route->methods);
                self::assertNotContains('GET', $route->methods);
            }
        }
        self::assertSame(3, $checked);
    }

    public function testUnverifiedAccountsCannotAccessAnyBusinessRouteEvenWithAnAdminRole(): void
    {
        $this->db->exec("UPDATE users SET role = 'admin', email_verified_at = NULL");
        $app = $this->app;
        $guard = $this->guard();
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';
        $checked = 0;
        foreach ($router->getRoutes() as $route) {
            if (preg_match('~^/(clients|produits|commandes|archives)(/|$)~', $route->pattern) !== 1) continue;
            $middleware = end($route->middleware);
            self::assertInstanceOf(PermissionMiddleware::class, $middleware);
            self::assertFalse($middleware->before([]), $route->pattern);
            self::assertSame(303, $this->response->status());
            self::assertSame('/shop/email/verification', $this->response->getHeader('Location'));
            $checked++;
        }
        self::assertGreaterThan(20, $checked);
        self::assertTrue($guard->requiring('profile.update')->before([]));
        self::assertTrue($guard->requiring('auth.logout')->before([]));
        $this->db->exec("UPDATE users SET email_verified_at = CURRENT_TIMESTAMP");
        self::assertTrue($guard->requiring('orders.view')->before([]));
    }
}
