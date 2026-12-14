<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\HomeController;
use App\Utils\Config;
use App\Utils\Dashboard;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use PHPUnit\Framework\TestCase;

class HomeControllerTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var array<string, mixed> */
    private $data = [];

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $schema = file_get_contents(__DIR__ . '/../../schema.sql');
        self::assertIsString($schema);
        $this->db->exec($schema);
        $this->db->exec("INSERT INTO users (id, name, email, password_hash, role, email_verified_at) VALUES
            (1, 'Admin', 'admin@test.example', 'unused', 'admin', CURRENT_TIMESTAMP),
            (2, 'Manager', 'manager@test.example', 'unused', 'manager', CURRENT_TIMESTAMP),
            (3, 'Vendeur', 'seller@test.example', 'unused', 'user', CURRENT_TIMESTAMP),
            (4, 'Non vérifié', 'pending@test.example', 'unused', 'admin', NULL),
            (5, 'Inconnu', 'unknown@test.example', 'unused', 'unknown', CURRENT_TIMESTAMP)");
        $this->db->exec("INSERT INTO clients (id, name, deleted_at) VALUES (1, 'Rasoa', NULL), (2, 'Client archivé', '2020-01-02')");
        $today = date('Y-m-d');
        $this->db->runQuery("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at, deleted_at) VALUES
            (1, 1, 3, 'draft', 100, '2020-01-01 10:00:00', NULL),
            (2, 1, 3, 'validated', 200, ?, NULL),
            (3, 1, 3, 'draft', 300, ?, '2026-12-11'),
            (4, 2, 3, 'delivered', 400, '2020-01-01 10:00:00', NULL),
            (5, 1, 3, 'cancelled', 500, '2020-01-01 10:00:00', NULL),
            (6, 1, 3, 'delivered', 50, ?, NULL)", [$today . ' 00:00:00', $today . ' 12:00:00', $today . ' 23:59:59']);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $config
     */
    private function show(array $query = [], ?int $actorId = 1, ?Dashboard $dashboard = null, array $config = []): void
    {
        $session = $this->createMock(Session::class);
        $session->method('get')->willReturnCallback(static function (string $key) use ($actorId) { return $key === 'user_id' ? $actorId : null; });
        $app = new Engine();
        $app->map('request', static function () use ($query): object { return (object) ['query' => new \flight\util\Collection($query)]; });
        $app->map('render', function (string $template, array $data): void { self::assertSame('welcome', $template); $this->data = $data; });
        $configBag = new Config(array_replace_recursive(['dashboard' => ['low_stock_threshold' => 10, 'late_order_days' => 7]], $config));
        (new HomeController($app, $this->db, $session, new Permissions(), $dashboard ?? new Dashboard($this->db), $configBag))->index();
    }

    public function testVerifiedManagersAndAdminsGetConsistentIndicatorsAndCharts(): void
    {
        foreach ([1, 2] as $actorId) {
            $this->show([], $actorId);
            self::assertTrue($this->data['can_view_indicators']);
            self::assertTrue($this->data['can_view_charts']);
            self::assertSame(2, $this->data['dashboard_orders_count']);
            self::assertSame([6, 2], array_column($this->data['dashboard_orders'], 'id'));
            self::assertSame(250.0, (float) $this->data['dashboard_revenue']);
            self::assertSame(2, $this->data['pending_orders']);
            self::assertSame(2, $this->data['chart_points'][0]['orders_count']);
            self::assertSame(250.0, (float) $this->data['chart_points'][0]['revenue']);
        }
    }

    public function testLowStockAlertUsesSqlThresholdAndIgnoresArchivedProducts(): void
    {
        $this->db->exec("INSERT INTO categories (id, name) VALUES (1, 'Papeterie')");
        $this->db->exec("INSERT INTO products (category_id, name, price, stock, deleted_at) VALUES
            (1, 'Rupture', 100, 0, NULL),
            (1, 'Presque', 100, 5, NULL),
            (1, 'Limite', 100, 10, NULL),
            (1, 'Au-dessus', 100, 11, NULL),
            (1, 'Archive', 100, 3, '2026-01-01 00:00:00')");

        $this->show();
        self::assertTrue($this->data['can_view_indicators']);
        self::assertSame(3, $this->data['low_stock_count'], 'stock 0, 5 and 10 are included; 11 and archived are not');
        self::assertSame(10, $this->data['low_stock_threshold']);
        self::assertSame('produits?sort=stock&direction=asc&stock_max=10', $this->data['low_stock_path']);

        $this->show([], 1, null, ['dashboard' => ['low_stock_threshold' => 5]]);
        self::assertSame(2, $this->data['low_stock_count'], 'the configured threshold is applied');
        self::assertSame(5, $this->data['low_stock_threshold']);

        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $context = ['base_url' => '/shop/', 'csp_nonce' => 'nonce', 'authenticated' => true,
            'current_user' => ['name' => 'Admin', 'role' => 'admin'], 'permissions' => (new Permissions())->forRole('admin')];
        $html = $twig->render('welcome.twig', $this->data + $context);
        self::assertStringContainsString('Stock bas', $html);
        self::assertStringContainsString('2 produits ont un stock inférieur ou égal à 5', $html);
        self::assertStringContainsString('href="/shop/produits?sort=stock&amp;direction=asc&amp;stock_max=5"', $html);
        self::assertStringContainsString('alert-icon', $html);
    }

    public function testLateOrdersAlertUsesSqlCutoffAndBuildsFilteredLink(): void
    {
        $today = date('Y-m-d');
        $at = static function (int $days) use ($today): string {
            $ts = strtotime($today . ' -' . $days . ' days');
            return date('Y-m-d', $ts === false ? time() : $ts) . ' 12:00:00';
        };
        $this->db->runQuery("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at, deleted_at) VALUES
            (7, 1, 3, 'validated', 10, ?, NULL),
            (8, 1, 3, 'validated', 10, ?, NULL),
            (9, 1, 3, 'validated', 10, ?, NULL),
            (10, 1, 3, 'validated', 10, ?, NULL),
            (11, 1, 3, 'delivered', 10, ?, NULL),
            (12, 1, 3, 'cancelled', 10, ?, NULL),
            (13, 1, 3, 'draft', 10, ?, NULL),
            (14, 1, 3, 'validated', 10, ?, '2026-12-11')",
            [$at(7), $at(8), $at(6), $at(20), $at(30), $at(30), $at(30), $at(30)]);

        $this->show();
        self::assertTrue($this->data['can_view_indicators']);
        self::assertSame(7, $this->data['late_order_days']);
        self::assertSame(3, $this->data['late_order_count'], 'boundary, 8-day-old and 20-day-old validated orders count; recent, delivered, cancelled, draft and archived do not');
        $cutoffTs = strtotime($today . ' -7 days');
        $cutoff = date('Y-m-d', $cutoffTs === false ? time() : $cutoffTs);
        self::assertSame('commandes?status=validated&date_to=' . $cutoff, $this->data['late_orders_path']);

        $this->show([], 1, null, ['dashboard' => ['late_order_days' => 14]]);
        self::assertSame(14, $this->data['late_order_days']);
        self::assertSame(1, $this->data['late_order_count'], 'a longer delay flags fewer orders');
        $cutoffTs14 = strtotime($today . ' -14 days');
        $cutoff14 = date('Y-m-d', $cutoffTs14 === false ? time() : $cutoffTs14);
        self::assertSame('commandes?status=validated&date_to=' . $cutoff14, $this->data['late_orders_path']);

        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $context = ['base_url' => '/shop/', 'csp_nonce' => 'nonce', 'authenticated' => true,
            'current_user' => ['name' => 'Admin', 'role' => 'admin'], 'permissions' => (new Permissions())->forRole('admin')];
        $html = $twig->render('welcome.twig', $this->data + $context);
        self::assertStringContainsString('Commandes en retard', $html);
        self::assertStringContainsString('1 commande validée depuis 14 jours ou plus n’est pas livrée', $html);
        self::assertStringContainsString('href="/shop/' . str_replace('&', '&amp;', (string) $this->data['late_orders_path']) . '"', $html);
        self::assertStringContainsString('alert error', $html);
        self::assertStringContainsString('alert-icon', $html);
    }

    public function testSellerGetsRecentOrdersWithoutQueryingIndicatorsOrCharts(): void
    {
        $dashboard = $this->getMockBuilder(Dashboard::class)->setConstructorArgs([$this->db])->onlyMethods(['indicators', 'dailyStats', 'lowStockCount', 'lateOrderCount'])->getMock();
        $dashboard->expects($this->never())->method('indicators');
        $dashboard->expects($this->never())->method('dailyStats');
        $dashboard->expects($this->never())->method('lowStockCount');
        $dashboard->expects($this->never())->method('lateOrderCount');
        $this->show([], 3, $dashboard);
        self::assertTrue($this->data['can_view_orders']);
        self::assertFalse($this->data['can_view_indicators']);
        self::assertFalse($this->data['can_view_charts']);
        self::assertCount(2, $this->data['dashboard_orders']);
        self::assertSame('0', $this->data['dashboard_revenue']);
        self::assertSame([], $this->data['chart_points']);
    }

    public function testGuestsUnverifiedUnknownAndArchivedAccountsCannotLoadBusinessData(): void
    {
        $this->db->exec("UPDATE users SET deleted_at = '2026-12-11' WHERE id = 2");
        foreach ([null, 4, 5, 2, 999] as $actorId) {
            $dashboard = $this->createMock(Dashboard::class);
            foreach (['recentOrders', 'countOrders', 'indicators', 'dailyStats', 'lowStockCount', 'lateOrderCount'] as $method) $dashboard->expects($this->never())->method($method);
            $this->show([], $actorId, $dashboard);
            self::assertFalse($this->data['can_view_orders']);
            self::assertFalse($this->data['can_view_indicators']);
            self::assertFalse($this->data['can_view_charts']);
            self::assertSame([], $this->data['dashboard_orders']);
            self::assertSame($actorId === 4, $this->data['verification_required']);
        }
    }

    public function testCustomDatesIncludeWholeDaysAndFillEmptyDays(): void
    {
        $this->show(['period' => 'custom', 'from' => '2020-01-01', 'to' => '2020-01-03']);
        self::assertSame('custom', $this->data['period']);
        self::assertSame(3, $this->data['dashboard_orders_count']);
        self::assertSame([5, 4, 1], array_column($this->data['dashboard_orders'], 'id'));
        self::assertSame(400.0, (float) $this->data['dashboard_revenue']);
        self::assertCount(3, $this->data['chart_points']);
        self::assertSame(3, $this->data['chart_points'][0]['orders_count']);
        self::assertSame(0, $this->data['chart_points'][1]['orders_count']);
        self::assertSame('0', $this->data['chart_points'][1]['revenue']);
        self::assertSame('commandes?date_from=2020-01-01&date_to=2020-01-03', $this->data['orders_path']);
        $this->show(['period' => 'custom', 'date_from' => '2020-01-01', 'date_to' => '2020-01-03']);
        self::assertSame(3, $this->data['dashboard_orders_count']);
    }

    public function testPresetPeriodsAndMalformedFiltersAreBounded(): void
    {
        foreach (['today' => 1, '7d' => 7, '30d' => 30] as $period => $days) {
            $this->show(['period' => $period]);
            self::assertCount($days, $this->data['chart_points']);
        }
        foreach ([
            ['from' => 'bad', 'to' => '2026-01-31'],
            ['from' => '2020-01-31', 'to' => '2020-01-01'],
            ['from' => '0001-01-01', 'to' => '9999-12-31'],
            ['from' => [], 'to' => []],
            ['from' => '2020-02-30', 'to' => '2020-03-01'],
        ] as $dates) {
            $this->show(['period' => 'custom'] + $dates);
            self::assertSame('today', $this->data['period']);
            self::assertNotSame('', $this->data['period_error']);
            self::assertCount(1, $this->data['chart_points']);
        }
        $this->show(['period' => []]);
        self::assertSame('today', $this->data['period']);
        $this->show(['period' => 'custom', 'from' => '2020-01-01', 'to' => '2020-12-31']);
        self::assertCount(366, $this->data['chart_points']);
    }

    public function testRecentListIsLimitedButIndicatorsUseTheWholePeriod(): void
    {
        for ($i = 0; $i < 50; $i++) $this->db->runQuery("INSERT INTO orders (client_id, user_id, status, total, ordered_at) VALUES (1, 3, 'draft', 10, ?)", [date('Y-m-d') . ' 23:59:59']);
        $this->show();
        self::assertCount(10, $this->data['dashboard_orders']);
        self::assertSame(52, $this->data['dashboard_orders_count']);
        self::assertSame(250.0, (float) $this->data['dashboard_revenue']);
        self::assertSame(52, $this->data['chart_points'][0]['orders_count']);
        self::assertSame(56, (int) $this->data['dashboard_orders'][0]['id']);
    }

    public function testDashboardRendersChartsWithoutInlineStylesAndKeepsReturnFilters(): void
    {
        $this->show();
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $context = ['base_url' => '/shop/', 'csp_nonce' => 'nonce', 'authenticated' => true, 'current_user' => ['name' => '<Admin>', 'role' => 'admin'], 'permissions' => (new Permissions())->forRole('admin')];
        $html = $twig->render('welcome.twig', $this->data + $context);
        self::assertStringContainsString('&lt;Admin&gt;', $html);
        self::assertStringContainsString('<svg', $html);
        self::assertStringNotContainsString(' style=', $html);
        self::assertStringContainsString('return_to=commandes%3Fdate_from', $html);
        self::assertStringContainsString('role="listitem"', $html);
        $this->show([], 3);
        $html = $twig->render('welcome.twig', $this->data + $context);
        self::assertStringNotContainsString('dashboard-metrics', $html);
        self::assertStringNotContainsString('dashboard-charts', $html);
        self::assertStringContainsString('Commandes récentes', $html);
        $this->show([], 4);
        $html = $twig->render('welcome.twig', $this->data + $context);
        self::assertStringContainsString('Vérifier mon adresse', $html);
        self::assertStringNotContainsString('order-list-table', $html);
    }
}
