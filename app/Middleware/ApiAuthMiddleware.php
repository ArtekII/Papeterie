<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\Config;
use flight\Engine;

class ApiAuthMiddleware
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
    public function before(array $params): bool
    {
        $expected = $this->config->get('api.token', '');
        if (!is_string($expected) || $expected === '') {
            $this->app->jsonHalt(['erreur' => 'API non configurée'], 503);
            return false;
        }

        $header = $this->app->request()->header('Authorization');
        if (preg_match('/\ABearer (.+)\z/', $header, $matches) !== 1 || !hash_equals($expected, $matches[1])) {
            $this->app->response()->header('WWW-Authenticate', 'Bearer');
            $this->app->jsonHalt(['erreur' => 'Jeton Bearer invalide'], 401);
            return false;
        }

        return true;
    }
}
