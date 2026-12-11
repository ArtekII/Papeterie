<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\HomeController;
use App\Utils\Config;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use PDO;
use PHPUnit\Framework\TestCase;

class HomeControllerTest extends TestCase
{
    public function testIndexRendersWelcomeViaEngine(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'welcome',
                $this->callback(static function (array $data): bool {
                    return isset($data['message'], $data['env'], $data['debug'], $data['today_orders'], $data['today_orders_count'], $data['today_revenue'], $data['pending_orders'])
                        && $data['env'] === 'testing'
                        && $data['debug'] === true
                        && $data['today_orders'] === []
                        && $data['today_orders_count'] === 0
                        && $data['today_revenue'] === '0'
                        && $data['pending_orders'] === 0
                        && $data['can_view_orders'] === false;
                })
            );

        $config = new Config([
            'app' => [
                'env' => 'testing',
                'debug' => true,
            ],
        ]);
        $db = $this->createMock(SimplePdo::class);
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $session->method('get')->with('user_id')->willReturn(null);

        $controller = new HomeController($app, $config, $db, $session, new Permissions());
        $controller->index();
    }

    public function testIndexLoadsTodayOrdersForUser(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $today = date('Y-m-d');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'welcome',
                $this->callback(static function (array $data) use ($today): bool {
                    return $data['can_view_orders'] === true
                        && $data['today'] === $today
                        && $data['today_orders_count'] === 1
                        && is_array($data['today_orders'])
                        && (int) $data['today_orders'][0]['id'] === 2
                        && $data['today_orders'][0]['client_name'] === 'Rasoa'
                        && (float) $data['today_revenue'] === 200.0
                        && $data['pending_orders'] === 2;
                })
            );

        $config = new Config(['app' => ['env' => 'testing', 'debug' => false]]);
        $db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = file_get_contents(__DIR__ . '/../../migrations/20261208092844_create_papeterie_schema.sql');
        self::assertIsString($schema);
        $db->exec($schema);
        $db->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES (1, 'Hery', 'hery@example.com', 'x', 'user')");
        $db->exec("INSERT INTO clients (id, name, email) VALUES (1, 'Rasoa', 'rasoa@example.com')");
        $db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at, deleted_at) VALUES (1, 1, 1, 'draft', 100, '2020-01-01 10:00:00', NULL)");
        $db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at, deleted_at) VALUES (2, 1, 1, 'validated', 200, '" . date('Y-m-d H:i:s') . "', NULL)");
        $db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at, deleted_at) VALUES (3, 1, 1, 'draft', 300, '" . date('Y-m-d H:i:s') . "', '" . date('Y-m-d H:i:s') . "')");
        $db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at, deleted_at) VALUES (4, 1, 1, 'delivered', 400, '2020-01-01 10:00:00', NULL)");
        $db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at, deleted_at) VALUES (5, 1, 1, 'cancelled', 500, '2020-01-01 10:00:00', NULL)");

        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $session->method('get')->with('user_id')->willReturn(1);

        $controller = new HomeController($app, $config, $db, $session, new Permissions());
        $controller->index();
    }
}
