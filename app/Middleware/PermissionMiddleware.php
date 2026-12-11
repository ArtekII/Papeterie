<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Model\User;
use App\Utils\Config;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class PermissionMiddleware
{
    /** @var Engine */
    private $app;
    /** @var Session */
    private $session;
    /** @var SimplePdo */
    private $db;
    /** @var Config */
    private $config;
    /** @var Permissions */
    private $permissions;
    /** @var string */
    private $permission = '';

    public function __construct(Engine $app, Session $session, SimplePdo $db, Config $config, Permissions $permissions)
    {
        $this->app = $app;
        $this->session = $session;
        $this->db = $db;
        $this->config = $config;
        $this->permissions = $permissions;
    }

    public function requiring(string $permission): self
    {
        $guard = clone $this;
        $guard->permission = $permission;
        return $guard;
    }

    /** @param array<string, mixed> $params */
    public function before(array $params): bool
    {
        $this->app->response()->header('Cache-Control', 'no-store');
        $id = $this->session->get('user_id');
        $user = is_int($id) ? (new User($this->db))->activeById($id) : null;
        if ($user === null) {
            $this->session->delete('user_id');
        }
        $role = $user !== null ? $user->role : 'guest';
        if ($user !== null && $user->email_verified_at === null
            && strpos($this->permission, 'auth.') !== 0 && strpos($this->permission, 'profile.') !== 0) {
            $this->app->response()->header('Location', $this->config->baseUrl() . 'email/verification');
            $this->app->halt(303);
            return false;
        }
        if ($this->permissions->allows($role, $this->permission)) {
            return true;
        }
        if ($user === null || in_array($this->permission, ['auth.login', 'auth.register'], true)) {
            $path = $user === null ? 'connexion' : 'compte';
            $this->app->response()->header('Location', $this->config->baseUrl() . $path);
            $this->app->halt(303);
            return false;
        }
        $this->app->halt(403, 'Accès interdit.');
        return false;
    }

    /** @param array<string, mixed> $params */
    public function __invoke(array $params): bool
    {
        return $this->before($params);
    }
}
