<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\Api\ApiResponder;
use App\Middleware\ApiAuthMiddleware;
use App\Utils\Config;
use flight\Engine;
use flight\net\Response;
use PHPUnit\Framework\TestCase;

class ApiAuthMiddlewareTest extends TestCase
{
    /** @var Engine */
    private $app;
    /** @var array<string, mixed>|null */
    private $payload;
    /** @var int|null */
    private $status;

    protected function setUp(): void
    {
        $this->payload = null;
        $this->status = null;
        $this->app = new Engine();
        $this->app->map('jsonHalt', function (array $payload, int $status): void {
            $this->payload = $payload;
            $this->status = $status;
        });
        $this->app->map('response', function (): Response {
            return new Response();
        });
    }

    private function middleware(string $token): ApiAuthMiddleware
    {
        return new ApiAuthMiddleware(
            $this->app,
            new Config(['api' => ['token' => $token]]),
            new ApiResponder($this->app)
        );
    }

    private function requestWithHeader(string $header): void
    {
        $request = new class ($header) {
            /** @var string */
            private $header;

            public function __construct(string $header)
            {
                $this->header = $header;
            }

            public function header(string $name): string
            {
                return $this->header;
            }
        };
        $this->app->map('request', static function () use ($request) {
            return $request;
        });
    }

    public function testValidBearerTokenPasses(): void
    {
        $this->requestWithHeader('Bearer secret');

        self::assertTrue($this->middleware('secret')->before([]));
        self::assertNull($this->status);
    }

    public function testWrongBearerTokenReturnsJson401(): void
    {
        $this->requestWithHeader('Bearer wrong');

        self::assertFalse($this->middleware('secret')->before([]));
        self::assertSame(401, $this->status);
        self::assertSame(['erreur' => 'Jeton Bearer invalide'], $this->payload);
    }

    public function testMissingBearerTokenReturnsJson401(): void
    {
        $this->requestWithHeader('');

        self::assertFalse($this->middleware('secret')->before([]));
        self::assertSame(401, $this->status);
    }

    public function testUnconfiguredApiTokenReturnsJson503(): void
    {
        $middleware = new ApiAuthMiddleware($this->app, new Config([]), new ApiResponder($this->app));

        self::assertFalse($middleware->before([]));
        self::assertSame(503, $this->status);
        self::assertSame(['erreur' => 'API non configurée'], $this->payload);
    }

    public function testV2RejectsInvalidTokensWithStructuredErrors(): void
    {
        $middleware = new \App\Middleware\ApiAuthMiddlewareV2(
            $this->app, new Config(['api' => ['token' => 'secret']]),
            new \App\Controller\Api\V2\ApiResponderV2($this->app)
        );
        foreach (['', 'Bearer wrong'] as $header) {
            $this->requestWithHeader($header);
            self::assertFalse($middleware->before([]));
            self::assertSame(401, $this->status);
            self::assertIsArray($this->payload);
            self::assertSame('UNAUTHORIZED', $this->payload['erreur']['code']);
        }
        $this->requestWithHeader('Bearer secret');
        self::assertTrue($middleware->before([]));
    }
}
