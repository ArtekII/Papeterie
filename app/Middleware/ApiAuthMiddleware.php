<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Controller\Api\ApiResponder;
use App\Utils\Config;
use flight\Engine;

class ApiAuthMiddleware
{
    /** @var Engine */
    private $app;
    /** @var Config */
    private $config;
    /** @var ApiResponder */
    private $responder;

    public function __construct(Engine $app, Config $config, ApiResponder $responder)
    {
        $this->app = $app;
        $this->config = $config;
        $this->responder = $responder;
    }

    /** @param array<string, mixed> $params */
    public function before(array $params): bool
    {
        $expected = $this->config->get('api.token', '');
        if (!is_string($expected) || $expected === '') {
            $this->responder->haltError('API non configurée', 503);
            return false;
        }

        $header = $this->app->request()->header('Authorization');
        if (preg_match('/\ABearer (.+)\z/', $header, $matches) !== 1 || !hash_equals($expected, $matches[1])) {
            $this->app->response()->header('WWW-Authenticate', 'Bearer');
            $this->responder->haltError('Jeton Bearer invalide', 401);
            return false;
        }

        return true;
    }
}
