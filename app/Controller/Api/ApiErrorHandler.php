<?php

declare(strict_types=1);

namespace App\Controller\Api;

use flight\Engine;
use flight\net\Route;
use App\Controller\Api\V2\ApiResponderV2;

class ApiErrorHandler
{
    /** @var Engine */
    private $app;
    /** @var ApiResponder */
    private $responder;
    /** @var ApiResponderV2 */
    private $v2Responder;

    public function __construct(Engine $app, ApiResponder $responder, ApiResponderV2 $v2Responder)
    {
        $this->app = $app;
        $this->responder = $responder;
        $this->v2Responder = $v2Responder;
    }

    public function notFound(): bool
    {
        if (!$this->isApiRequest()) {
            return false;
        }
        $this->responder()->error('Route introuvable', 404);
        return true;
    }

    public function methodNotFound(Route $route): bool
    {
        if (!$this->isApiRequest()) {
            return false;
        }
        $this->app->response()->header('Allow', implode(', ', $route->methods));
        $this->responder()->error('Méthode non autorisée', 405);
        return true;
    }

    public function serverError(): void
    {
        $this->responder()->error('Erreur interne', 500);
    }

    private function responder(): ApiResponder
    {
        return preg_match('~^/api/v2(?:/|\?|$)~', (string) $this->app->request()->url) === 1
            ? $this->v2Responder : $this->responder;
    }

    private function isApiRequest(): bool
    {
        return strpos((string) $this->app->request()->url, '/api') === 0;
    }
}
