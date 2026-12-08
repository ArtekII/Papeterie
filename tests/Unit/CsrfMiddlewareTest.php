<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\CsrfMiddleware;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\Session;
use flight\util\Collection;
use PHPUnit\Framework\TestCase;

class CsrfMiddlewareTest extends TestCase
{
    public function testPostRequiresValidSessionToken(): void
    {
        $app = new Engine();
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->method = 'POST';
        $response = new Response();
        $app->map('request', static function () use ($request): Request { return $request; });
        $app->map('halt', static function (int $status) use ($response): void { $response->status($status); });
        $session = $this->createMock(Session::class);
        $session->method('get')->with('auth_csrf')->willReturn('valid');
        $middleware = new CsrfMiddleware($app, $session);
        foreach ([null, [], 'incorrect'] as $token) {
            $request->data = new Collection(['csrf_token' => $token]);
            self::assertFalse($middleware->before([]));
            self::assertSame(403, $response->status());
        }
        $request->data = new Collection(['csrf_token' => 'valid']);
        self::assertTrue($middleware->before([]));
        $request->method = 'GET';
        $request->data = new Collection();
        self::assertTrue($middleware->before([]));
    }
}
