<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Controller\Api\V2\ApiResponderV2;
use App\Utils\Config;
use flight\Engine;

class ApiAuthMiddlewareV2 extends ApiAuthMiddleware
{
    public function __construct(Engine $app, Config $config, ApiResponderV2 $responder)
    {
        parent::__construct($app, $config, $responder);
    }
}
