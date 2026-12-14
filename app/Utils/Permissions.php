<?php

declare(strict_types=1);

namespace App\Utils;

final class Permissions
{
    private const MEMBERS = ['user', 'manager', 'admin'];
    private const MANAGERS = ['manager', 'admin'];
    private const MATRIX = [
        'auth.register' => ['guest'],
        'auth.login' => ['guest'],
        'auth.forgot_password' => ['guest'],
        'auth.logout' => self::MEMBERS,
        'auth.reset_password' => ['guest', 'user', 'manager', 'admin'],
        'clients.view' => self::MEMBERS,
        'clients.create' => self::MEMBERS,
        'clients.update' => self::MEMBERS,
        'clients.delete' => self::MANAGERS,
        'products.view' => self::MEMBERS,
        'products.create' => self::MANAGERS,
        'products.update' => self::MANAGERS,
        'products.delete' => self::MANAGERS,
        'categories.manage' => self::MANAGERS,
        'orders.view' => self::MEMBERS,
        'orders.create' => self::MEMBERS,
        'orders.update_own' => self::MEMBERS,
        'orders.update_all' => self::MANAGERS,
        'orders.delete' => self::MANAGERS,
        'orders.cancel' => self::MANAGERS,
        'dashboard.indicators' => self::MANAGERS,
        'dashboard.charts' => self::MANAGERS,
        'profile.update' => self::MEMBERS,
        'profile.change_password' => self::MEMBERS,
        'users.view' => ['admin'],
        'users.manage' => ['admin'],
        'roles.assign' => ['admin'],
        'permissions.manage' => ['admin'],
        'archives.view' => self::MANAGERS,
        'archives.purge' => ['admin'],
        'archives.restore' => ['admin', 'manager'],
        'audit.view' => ['admin'],
    ];

    public function allows(string $role, string $permission): bool
    {
        return in_array($role, self::MATRIX[$permission] ?? [], true);
    }

    /** @return array<string, bool> */
    public function forRole(string $role): array
    {
        $permissions = [];
        foreach (self::MATRIX as $permission => $roles) {
            $permissions[$permission] = in_array($role, $roles, true);
        }
        return $permissions;
    }

    public function canUpdateOrder(string $role, int $userId, int $ownerId): bool
    {
        return $userId > 0 && ($this->allows($role, 'orders.update_all')
            || ($userId === $ownerId && $this->allows($role, 'orders.update_own')));
    }
}
