<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\Api\ApiErrorHandler;
use App\Controller\Api\ApiResponder;
use App\Controller\Api\V2\ApiResponderV2;
use flight\Engine;
use flight\net\Response;
use flight\net\Route;
use PHPUnit\Framework\TestCase;

class ApiErrorHandlerTest extends TestCase
{
    /** @var Engine */
    private $app;
    /** @var Response */
    private $response;
    /** @var mixed */
    private $payload;
    /** @var int|null */
    private $status;

    protected function setUp(): void
    {
        $this->payload = null;
        $this->status = null;
        $this->response = new Response();
        $this->app = new Engine();
        $this->app->map('response', function (): Response {
            return $this->response;
        });
        $this->app->map('json', function ($payload, int $status = 200): void {
            $this->payload = $payload;
            $this->status = $status;
        });
        $this->requestWithUrl('/api/v1/commandes');
    }

    private function requestWithUrl(string $url): void
    {
        $request = new class ($url) {
            /** @var string */
            public $url;

            public function __construct(string $url)
            {
                $this->url = $url;
            }
        };
        $this->app->map('request', static function () use ($request) {
            return $request;
        });
    }

    private function handler(): ApiErrorHandler
    {
        return new ApiErrorHandler($this->app, new ApiResponder($this->app), new ApiResponderV2($this->app));
    }

    public function testNotFoundReturnsJson404ForApiUrls(): void
    {
        self::assertTrue($this->handler()->notFound());
        self::assertSame(404, $this->status);
        self::assertSame(['erreur' => 'Route introuvable'], $this->payload);
    }

    public function testNotFoundLeavesWebUrlsToTheHtmlHandler(): void
    {
        $this->requestWithUrl('/inconnu');

        self::assertFalse($this->handler()->notFound());
        self::assertNull($this->status);
    }

    public function testMethodNotFoundReturnsJson405WithAllowHeaderForApiUrls(): void
    {
        $route = new Route('/api/v1/commandes', static function (): void {
        }, ['GET', 'POST'], false);

        self::assertTrue($this->handler()->methodNotFound($route));
        self::assertSame(405, $this->status);
        self::assertSame('GET, POST', $this->response->getHeader('Allow'));
        self::assertSame(['erreur' => 'Méthode non autorisée'], $this->payload);
    }

    public function testMethodNotFoundLeavesWebUrlsToFlight(): void
    {
        $this->requestWithUrl('/commandes');
        $route = new Route('/commandes', static function (): void {
        }, ['GET'], false);

        self::assertFalse($this->handler()->methodNotFound($route));
        self::assertNull($this->status);
    }

    public function testServerErrorReturnsJson500(): void
    {
        $this->handler()->serverError();

        self::assertSame(500, $this->status);
        self::assertSame(['erreur' => 'Erreur interne'], $this->payload);
    }

    public function testV2GlobalErrorsUseStructuredFormat(): void
    {
        $this->requestWithUrl('/api/v2/inconnu');
        $this->handler()->notFound();
        self::assertSame(404, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame('NOT_FOUND', $this->payload['erreur']['code']);
        self::assertInstanceOf(\stdClass::class, $this->payload['erreur']['champs']);

        $this->handler()->methodNotFound(new Route('/api/v2/commandes', static function (): void {}, ['GET'], false));
        self::assertSame(405, $this->status);
        self::assertSame('METHOD_NOT_ALLOWED', $this->payload['erreur']['code']);
        self::assertSame('GET', $this->response->getHeader('Allow'));

        $this->handler()->serverError();
        self::assertSame(500, $this->status);
        self::assertSame('INTERNAL_ERROR', $this->payload['erreur']['code']);
        self::assertSame('Erreur interne', $this->payload['erreur']['message']);
    }

    public function testOtherVersionsDoNotAccidentallyUseV2Format(): void
    {
        $this->requestWithUrl('/api/v20/inconnu');
        $this->handler()->notFound();
        self::assertSame(['erreur' => 'Route introuvable'], $this->payload);
    }
}
