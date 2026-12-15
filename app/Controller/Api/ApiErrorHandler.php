<?php

declare(strict_types=1);

namespace App\Controller\Api;

use flight\Engine;
use flight\net\Route;

class ApiErrorHandler
{
    /** @var Engine */
    private $app;
    /** @var ApiResponder */
    private $responder;

    public function __construct(Engine $app, ApiResponder $responder)
    {
        $this->app = $app;
        $this->responder = $responder;
    }

    public function notFound(): bool
    {
        if (!$this->isApiRequest()) {
            return false;
        }
        $this->responder->error('Route introuvable', 404);
        return true;
    }

    public function methodNotFound(Route $route): bool
    {
        if (!$this->isApiRequest()) {
            return false;
        }
        $this->app->response()->header('Allow', implode(', ', $route->methods));
        $this->responder->error('Méthode non autorisée', 405);
        return true;
    }

    public function serverError(): void
    {
        $this->responder->error('Erreur interne', 500);
    }

    private function isApiRequest(): bool
    {
        return strpos((string) $this->app->request()->url, '/api') === 0;
    }
}
