<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ClientController;
use App\Middleware\AuthMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use flight\net\Router;
use PHPUnit\Framework\TestCase;

class RoutesTest extends TestCase
{
    public function testAllClientRoutesRequireAuthentication(): void
    {
        $app = new \flight\Engine();
        $guard = new \App\Middleware\PermissionMiddleware(
            $app, $this->createMock(\flight\Session::class),
            new \flight\database\SimplePdo('sqlite::memory:'),
            new \App\Utils\Config([]), new \App\Utils\Permissions()
        );
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->with(\App\Middleware\PermissionMiddleware::class)->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';

        $clientRoutes = 0;
        $orderRoutes = 0;
        foreach ($router->getRoutes() as $route) {
            self::assertContains(SecurityHeadersMiddleware::class, $route->middleware);
            if (strpos($route->pattern, '/clients') === 0) {
                $clientRoutes++;
                self::assertContains(AuthMiddleware::class, $route->middleware);
                self::assertContains(\App\Middleware\CsrfMiddleware::class, $route->middleware);
                self::assertInstanceOf(\App\Middleware\PermissionMiddleware::class, end($route->middleware));
                self::assertSame(ClientController::class, $route->callback[0]);
            }
            if (strpos($route->pattern, '/commandes') === 0) {
                $orderRoutes++;
                if ($route->callback[1] === 'changeStatus') {
                    self::assertContains('POST', $route->methods);
                    self::assertNotContains('GET', $route->methods);
                    self::assertNotContains('HEAD', $route->methods);
                }
                self::assertContains(AuthMiddleware::class, $route->middleware);
                self::assertContains(\App\Middleware\CsrfMiddleware::class, $route->middleware);
                self::assertInstanceOf(\App\Middleware\PermissionMiddleware::class, end($route->middleware));
            }
            if (in_array($route->pattern, ['/', '/connexion', '/inscription'], true)) {
                self::assertNotContains(AuthMiddleware::class, $route->middleware);
            }
        }
        self::assertSame(8, $clientRoutes);
        self::assertSame(7, $orderRoutes);
    }

    public function testAllProductRoutesRequireAuthentication(): void
    {
        $app = new \flight\Engine();
        $guard = new \App\Middleware\PermissionMiddleware(
            $app, $this->createMock(\flight\Session::class),
            new \flight\database\SimplePdo('sqlite::memory:'),
            new \App\Utils\Config([]), new \App\Utils\Permissions()
        );
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->with(\App\Middleware\PermissionMiddleware::class)->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';

        $productRoutes = 0;
        foreach ($router->getRoutes() as $route) {
            if (strpos($route->pattern, '/produits') !== 0) {
                continue;
            }
            $productRoutes++;
            self::assertContains(AuthMiddleware::class, $route->middleware);
            self::assertContains(\App\Middleware\CsrfMiddleware::class, $route->middleware);
            self::assertInstanceOf(\App\Middleware\PermissionMiddleware::class, end($route->middleware));
            self::assertSame(\App\Controller\ProductController::class, $route->callback[0]);
        }
        self::assertSame(6, $productRoutes);
    }

    /**
     * Flight hands URL parameters such as @id to controllers as strings. With
     * strict_types an `int $id` signature turns every such page into a TypeError.
     */
    public function testRouteHandlersAcceptStringParameters(): void
    {
        $app = new \flight\Engine();
        $guard = new \App\Middleware\PermissionMiddleware(
            $app, $this->createMock(\flight\Session::class),
            new \flight\database\SimplePdo('sqlite::memory:'),
            new \App\Utils\Config([]), new \App\Utils\Permissions()
        );
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';

        $checked = 0;
        foreach ($router->getRoutes() as $route) {
            if (strpos($route->pattern, '@') === false || !is_array($route->callback)) {
                continue;
            }
            $method = new \ReflectionMethod($route->callback[0], $route->callback[1]);
            $type = $method->getParameters()[0]->getType();
            $accepts = $type === null || ($type instanceof \ReflectionNamedType ? $type->getName() === 'string' : strpos((string) $type, 'string') !== false);
            self::assertTrue($accepts, $route->pattern . ' → ' . $route->callback[0] . '::' . $route->callback[1]);
            $checked++;
        }
        self::assertGreaterThan(10, $checked);
    }
    public function testEveryBusinessRouteEnforcesItsPermissionForEachRole(): void
    {
        $db = \Tests\Support\ArchiveFixture::database();
        $app = new \flight\Engine();
        $response = new \flight\net\Response();
        $app->map('response', static function () use ($response) { return $response; });
        $app->map('halt', static function (int $status = 200): void { });
        $actor = null;
        $session = $this->createMock(\flight\Session::class);
        $session->method('get')->willReturnCallback(static function (string $key) use (&$actor) { return $key === 'user_id' ? $actor : null; });
        $session->method('delete')->willReturn($session);
        $permissions = new \App\Utils\Permissions();
        $guard = new \App\Middleware\PermissionMiddleware($app, $session, $db, new \App\Utils\Config([]), $permissions);
        $container = $this->createMock(\Dice\Dice::class);
        $container->method('create')->willReturn($guard);
        $router = new Router();
        require __DIR__ . '/../../app/config/routes.php';
        $expected = [
            'ClientController' => ['index' => 'clients.view', 'show' => 'clients.view', 'create' => 'clients.create', 'store' => 'clients.create', 'edit' => 'clients.update', 'update' => 'clients.update', 'deleteConfirm' => 'clients.delete', 'destroy' => 'clients.delete'],
            'ProductController' => ['index' => 'products.view', 'show' => 'products.view', 'create' => 'products.create', 'store' => 'products.create', 'edit' => 'products.update', 'update' => 'products.update'],
            'OrderController' => ['index' => 'orders.view', 'show' => 'orders.view', 'create' => 'orders.create', 'store' => 'orders.create', 'edit' => 'orders.update_own', 'update' => 'orders.update_own', 'changeStatus' => 'orders.update_own'],
            'ArchiveController' => ['index' => 'archives.view', 'confirmArchive' => 'archives.view', 'archive' => 'archives.view', 'confirmPurge' => 'archives.purge', 'purge' => 'archives.purge', 'restore' => 'archives.restore'],
            'AdminController' => ['journal' => 'audit.view', 'users' => 'roles.assign', 'changeRole' => 'roles.assign'],
            'AuthController' => ['updateProfile' => 'profile.update', 'changePassword' => 'profile.change_password', 'logout' => 'auth.logout'],
        ];
        $property = new \ReflectionProperty(\App\Middleware\PermissionMiddleware::class, 'permission');
        $property->setAccessible(true);
        $checked = 0;
        foreach ($router->getRoutes() as $route) {
            $controller = (new \ReflectionClass($route->callback[0]))->getShortName();
            $method = $route->callback[1];
            if (!isset($expected[$controller][$method])) {
                self::assertFalse((bool) preg_match('~^/(clients|produits|commandes|archives|admin)(/|$)~', $route->pattern), 'New business route needs a permission expectation: ' . $route->pattern);
                continue;
            }
            $checked++;
            self::assertContains(AuthMiddleware::class, $route->middleware);
            self::assertContains(\App\Middleware\CsrfMiddleware::class, $route->middleware);
            $routeGuard = end($route->middleware);
            self::assertInstanceOf(\App\Middleware\PermissionMiddleware::class, $routeGuard);
            $permission = $expected[$controller][$method];
            self::assertSame($permission, $property->getValue($routeGuard), $route->pattern);
            foreach (['guest' => null, 'user' => 3, 'manager' => 2, 'admin' => 1] as $role => $id) {
                $actor = $id;
                self::assertSame($permissions->allows($role, $permission), $routeGuard->before([]), $role . ': ' . $route->pattern);
            }
        }
        self::assertSame(33, $checked);
    }

}
