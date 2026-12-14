<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Permissions;
use PHPUnit\Framework\TestCase;

class PermissionsTest extends TestCase
{
    public function testRoleMatrix(): void
    {
        $permissions = new Permissions();
        $guest = ['auth.register', 'auth.login', 'auth.forgot_password', 'auth.reset_password'];
        $user = ['auth.logout', 'auth.reset_password', 'clients.view', 'clients.create', 'clients.update',
            'products.view', 'orders.view', 'orders.create', 'orders.update_own', 'profile.update', 'profile.change_password'];
        $manager = array_merge($user, ['clients.delete', 'products.create', 'products.update', 'products.delete',
            'categories.manage', 'orders.update_all', 'orders.delete', 'orders.cancel', 'dashboard.indicators', 'dashboard.charts', 'archives.view', 'archives.restore']);
        $admin = array_merge($manager, ['users.view', 'users.manage', 'roles.assign', 'permissions.manage', 'archives.purge', 'audit.view']);
        foreach (['guest' => $guest, 'user' => $user, 'manager' => $manager, 'admin' => $admin, 'unknown' => []] as $role => $allowed) {
            foreach ($permissions->forRole($role) as $permission => $value) {
                self::assertSame(in_array($permission, $allowed, true), $value, $role . ': ' . $permission);
                self::assertSame($value, $permissions->allows($role, $permission));
            }
            self::assertFalse($permissions->allows($role, 'unknown.permission'));
        }
    }

    public function testOrderOwnership(): void
    {
        $permissions = new Permissions();
        self::assertTrue($permissions->canUpdateOrder('user', 1, 1));
        self::assertFalse($permissions->canUpdateOrder('user', 1, 2));
        foreach (['manager', 'admin'] as $role) {
            self::assertTrue($permissions->canUpdateOrder($role, 1, 2));
        }
        foreach (['guest', 'unknown'] as $role) {
            self::assertFalse($permissions->canUpdateOrder($role, 1, 1));
        }
        self::assertFalse($permissions->canUpdateOrder('admin', 0, 2));
    }

    public function testClientActionsMatchRoleInTemplates(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        foreach (['guest', 'user', 'manager', 'admin', 'unknown'] as $role) {
            $context = [
                'base_url' => '/shop/', 'csp_nonce' => 'nonce', 'authenticated' => $role !== 'guest',
                'logout_csrf' => 'token', 'form_csrf' => 'token', 'permissions' => (new Permissions())->forRole($role),
                'client' => ['id' => 1, 'name' => 'Alice', 'email' => null, 'phone' => null, 'address' => null, 'created_at' => null],
                'clients' => [], 'total' => 0, 'totalPages' => 1, 'page' => 1,
                'q' => '', 'first' => 0, 'last' => 0, 'sort' => 'name', 'direction' => 'asc',
            ];
            $html = $twig->render('clients/show.twig', $context);
            self::assertSame(in_array($role, ['manager', 'admin'], true), strpos($html, '/supprimer') !== false, $role);
            self::assertSame(in_array($role, ['user', 'manager', 'admin'], true), strpos($html, '/modifier') !== false, $role);
            $html = $twig->render('clients/index.twig', $context);
            self::assertSame(in_array($role, ['user', 'manager', 'admin'], true), strpos($html, '/nouveau') !== false, $role);
        }
        $context['mode'] = 'create';
        $context['errors'] = [];
        foreach (['clients/form.twig', 'clients/delete.twig'] as $template) {
            self::assertStringContainsString('name="csrf_token" value="token"', $twig->render($template, $context));
        }
    }
}
