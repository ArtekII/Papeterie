<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Model\User;
use App\Utils\Config;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class AuthMiddleware
{
    /** @var Engine */
    private $app;
    /** @var Session */
    private $session;
    /** @var SimplePdo */
    private $db;
    /** @var Config */
    private $config;

    public function __construct(Engine $app, Session $session, SimplePdo $db, Config $config)
    {
        $this->app = $app;
        $this->session = $session;
        $this->db = $db;
        $this->config = $config;
    }

    /** @param array<string, mixed> $params */
    public function before(array $params): bool
    {
        $this->app->response()->header('Cache-Control', 'no-store');
        $id = $this->session->get('user_id');
        if (!is_int($id) || (new User($this->db))->activeById($id) === null) {
            $this->session->delete('user_id');
            $this->app->response()->header('Location', $this->config->baseUrl() . 'connexion');
            $this->app->halt(303);
            return false;
        }
        return true;
    }
}
