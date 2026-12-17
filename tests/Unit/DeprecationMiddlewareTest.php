<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\DeprecationMiddleware;
use App\Utils\Config;
use flight\Engine;
use flight\net\Response;
use PHPUnit\Framework\TestCase;

class DeprecationMiddlewareTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function baseUrls(): array
    {
        return ['root' => ['/', '/api/v2/commandes'], 'subdirectory' => ['/papeterie', '/papeterie/api/v2/commandes']];
    }

    /** @dataProvider baseUrls */
    public function testAddsHeadersWithoutChangingExistingResponse(string $baseUrl, string $successor): void
    {
        $response = new Response();
        $response->status(404);
        $response->write('{"erreur":"Commande introuvable"}');
        $response->header('Content-Type', 'application/json');
        $app = new Engine();
        $app->map('response', static function () use ($response): Response { return $response; });
        $middleware = new DeprecationMiddleware($app, new Config(['app' => ['base_url' => $baseUrl]]));

        $middleware->before([]);

        self::assertSame('true', $response->getHeader('Deprecation'));
        self::assertSame('Wed, 30 Jun 2027 23:59:59 GMT', $response->getHeader('Sunset'));
        self::assertSame('<' . $successor . '>; rel="successor-version"', $response->getHeader('Link'));
        self::assertSame(404, $response->status());
        self::assertSame('{"erreur":"Commande introuvable"}', $response->getBody());
        self::assertSame('application/json', $response->getHeader('Content-Type'));
    }
}
