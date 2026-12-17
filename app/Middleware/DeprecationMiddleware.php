<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\Config;
use flight\Engine;

class DeprecationMiddleware
{
    /** @var Engine */
    private $app;
    /** @var Config */
    private $config;

    public function __construct(Engine $app, Config $config)
    {
        $this->app = $app;
        $this->config = $config;
    }

    /** @param array<string, mixed> $params */
    public function before(array $params): void
    {
        $response = $this->app->response();
        $response->header('Deprecation', 'true');
        $response->header('Sunset', 'Wed, 30 Jun 2027 23:59:59 GMT');
        $response->header('Link', '<' . $this->config->baseUrl() . 'api/v2/commandes>; rel="successor-version"');
    }
}
