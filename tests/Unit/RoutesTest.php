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
            if (strpos($route->pattern, '/api/v1/') !== 0) {
                self::assertNotContains(\App\Middleware\DeprecationMiddleware::class, $route->middleware);
            }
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

    /** @return array<string, array{string, class-string, class-string}> */
    public static function apiVersions(): array
    {
        return [
            'v1' => ['v1', \App\Controller\Api\V1\OrderControllerV1::class, \App\Middleware\ApiAuthMiddleware::class],
            'v2' => ['v2', \App\Controller\Api\V2\OrderControllerV2::class, \App\Middleware\ApiAuthMiddlewareV2::class],
        ];
    }

    /** @dataProvider apiVersions */
    public function testApiRoutesAreBearerProtectedWithoutSessionMiddlewares(string $version, string $controller, string $middleware): void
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

        $apiRoutes = 0;
        foreach ($router->getRoutes() as $route) {
            if (strpos($route->pattern, '/api/' . $version) !== 0) {
                continue;
            }
            $apiRoutes++;
            $methods = ['index' => 'GET', 'show' => 'GET', 'store' => 'POST', 'update' => 'PUT', 'destroy' => 'DELETE'];
            self::assertContains($methods[$route->callback[1]], $route->methods);
            self::assertSame($controller, $route->callback[0]);
            self::assertContains(SecurityHeadersMiddleware::class, $route->middleware);
            self::assertContains($middleware, $route->middleware);
            if ($version === 'v1') {
                self::assertContains(\App\Middleware\DeprecationMiddleware::class, $route->middleware);
                self::assertLessThan(
                    array_search($middleware, $route->middleware, true),
                    array_search(\App\Middleware\DeprecationMiddleware::class, $route->middleware, true)
                );
            } else {
                self::assertNotContains(\App\Middleware\DeprecationMiddleware::class, $route->middleware);
            }
            self::assertNotContains(AuthMiddleware::class, $route->middleware);
            self::assertNotContains(\App\Middleware\CsrfMiddleware::class, $route->middleware);
        }
        self::assertSame(5, $apiRoutes);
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
}
