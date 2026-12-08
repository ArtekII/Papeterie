<?php

declare(strict_types=1);

namespace App\Middleware;

use flight\Engine;
use flight\Session;

class CsrfMiddleware
{
    /** @var Engine */
    private $app;
    /** @var Session */
    private $session;

    public function __construct(Engine $app, Session $session)
    {
        $this->app = $app;
        $this->session = $session;
    }

    /** @param array<string, mixed> $params */
    public function before(array $params): bool
    {
        if ($this->app->request()->method !== 'POST') {
            return true;
        }
        $token = $this->app->request()->data['csrf_token'];
        $expected = $this->session->get('auth_csrf');
        if (is_string($token) && is_string($expected) && hash_equals($expected, $token)) {
            return true;
        }
        $this->app->halt(403, 'Le formulaire a expiré. Rechargez la page avant de réessayer.');
        return false;
    }
}
