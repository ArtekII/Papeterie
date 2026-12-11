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
        $app = $this->makeApp([]);

        $app->expects($this->once())
            ->method('render')
            ->with(
                'welcome',
                $this->callback(static function (array $data): bool {
                    return isset($data['message'], $data['env'], $data['debug'], $data['dashboard_orders'], $data['dashboard_orders_count'], $data['dashboard_revenue'], $data['pending_orders'], $data['chart_points'])
                        && $data['env'] === 'testing'
                        && $data['debug'] === true
                        && $data['period'] === 'today'
                        && $data['dashboard_orders'] === []
                        && $data['dashboard_orders_count'] === 0
                        && $data['dashboard_revenue'] === '0'
                        && $data['pending_orders'] === 0
                        && $data['chart_points'] === []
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
        $app = $this->makeApp([]);

        $today = date('Y-m-d');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'welcome',
                $this->callback(static function (array $data) use ($today): bool {
                    return $data['can_view_orders'] === true
                        && $data['period'] === 'today'
                        && $data['period_from'] === $today
                        && $data['period_to'] === $today
                        && $data['dashboard_orders_count'] === 1
                        && is_array($data['dashboard_orders'])
                        && (int) $data['dashboard_orders'][0]['id'] === 2
                        && $data['dashboard_orders'][0]['client_name'] === 'Rasoa'
                        && (float) $data['dashboard_revenue'] === 200.0
                        && (float) $data['dashboard_orders_total'] === 200.0
                        && $data['pending_orders'] === 2
                        && count($data['chart_points']) === 1
                        && $data['chart_points'][0]['day'] === $today
                        && (int) $data['chart_points'][0]['orders_count'] === 1
                        && (float) $data['chart_points'][0]['revenue'] === 200.0;
                })
            );

        $config = new Config(['app' => ['env' => 'testing', 'debug' => false]]);
        $db = $this->dashboardDb();
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $session->method('get')->with('user_id')->willReturn(1);

        $controller = new HomeController($app, $config, $db, $session, new Permissions());
        $controller->index();
    }

    public function testIndexUsesCustomPeriod(): void
    {
        $app = $this->makeApp(['period' => 'custom', 'from' => '2020-01-01', 'to' => '2020-01-03']);
        $app->expects($this->once())
            ->method('render')
            ->with(
                'welcome',
                $this->callback(static function (array $data): bool {
                    $ids = array_map(static function ($order): int {
                        return (int) $order['id'];
                    }, is_array($data['dashboard_orders']) ? $data['dashboard_orders'] : []);
                    $points = is_array($data['chart_points']) ? $data['chart_points'] : [];
                    return $data['period'] === 'custom'
                        && $data['period_from'] === '2020-01-01'
                        && $data['period_to'] === '2020-01-03'
                        && $data['dashboard_orders_count'] === 3
                        && $ids === [5, 4, 1]
                        && (float) $data['dashboard_revenue'] === 400.0
                        && $data['pending_orders'] === 2
                        && count($points) === 3
                        && $points[0]['day'] === '2020-01-01'
                        && (int) $points[0]['orders_count'] === 3
                        && (float) $points[0]['revenue'] === 400.0
                        && $points[1]['day'] === '2020-01-02'
                        && (int) $points[1]['orders_count'] === 0
                        && (float) $points[1]['revenue'] === 0.0;
                })
            );

        $config = new Config(['app' => ['env' => 'testing', 'debug' => false]]);
        $controller = new HomeController($app, $config, $this->dashboardDb(), $this->userSession(), new Permissions());
        $controller->index();
    }

    public function testIndexFallsBackToTodayOnInvalidPeriod(): void
    {
        $app = $this->makeApp(['period' => 'custom', 'from' => 'bad', 'to' => '2026-01-31']);
        $today = date('Y-m-d');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'welcome',
                $this->callback(static function (array $data) use ($today): bool {
                    return $data['period'] === 'today'
                        && $data['period_from'] === $today
                        && $data['period_to'] === $today;
                })
            );

        $config = new Config(['app' => ['env' => 'testing', 'debug' => false]]);
        $controller = new HomeController($app, $config, $this->dashboardDb(), $this->userSession(), new Permissions());
        $controller->index();
    }

    /**
     * @param array<string, string> $query
     * @return Engine&\PHPUnit\Framework\MockObject\MockObject
     */
    private function makeApp(array $query)
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request'])
            ->getMock();
        $request = new class($query) {
            /** @var object */
            public $query;
            /** @param array<string, string> $query */
            public function __construct(array $query)
            {
                $this->query = (object) $query;
            }
        };
        $app->method('request')->willReturn($request);
        return $app;
    }

    private function dashboardDb(): SimplePdo
    {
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
        return $db;
    }

    private function userSession(): Session
    {
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $session->method('get')->with('user_id')->willReturn(1);
        return $session;
    }
}
