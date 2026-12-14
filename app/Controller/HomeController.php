<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\User;
use App\Utils\Config;
use App\Utils\Dashboard;
use App\Utils\OrderWorkflow;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

/**
 * Dashboard and demo pages.
 */
class HomeController
{
    /** @var Engine */
    private $app;

    /** @var Dashboard */
    private $dashboard;

    /** @var SimplePdo */
    private $db;

    /** @var Session */
    private $session;

    /** @var Permissions */
    private $permissions;

    /** @var Config */
    private $config;

    public function __construct(Engine $app, SimplePdo $db, Session $session, Permissions $permissions, Dashboard $dashboard, Config $config)
    {
        $this->app = $app;
        $this->dashboard = $dashboard;
        $this->db = $db;
        $this->session = $session;
        $this->permissions = $permissions;
        $this->config = $config;
    }

    public function index(): void
    {
        $today = date('Y-m-d');
        [$period, $from, $to, $periodLabel, $periodError] = $this->resolvePeriod($today);
        $orders = [];
        $revenue = '0';
        $pendingOrders = 0;
        $chartPoints = [];
        $chartMaxRevenue = 0.0;
        $chartMaxOrders = 0;
        $role = 'guest';
        $user = null;
        $userId = $this->session->get('user_id');
        if (is_int($userId)) {
            $user = (new User($this->db))->activeById($userId);
            if ($user !== null && $user->email_verified_at !== null) {
                $role = $user->role;
            }
        }
        $canViewOrders = $this->permissions->allows($role, 'orders.view');
        $canViewIndicators = $this->permissions->allows($role, 'dashboard.indicators');
        $canViewCharts = $this->permissions->allows($role, 'dashboard.charts');

        $lowStockThreshold = $this->lowStockThreshold();
        $lowStockCount = 0;
        $lowStockPath = '';
        $lateOrderDays = $this->lateOrderDays();
        $lateOrderCount = 0;
        $lateOrdersPath = '';
        if ($canViewIndicators) {
            $lowStockCount = $this->dashboard->lowStockCount($lowStockThreshold);
            $lowStockPath = 'produits?' . http_build_query(
                ['sort' => 'stock', 'direction' => 'asc', 'stock_max' => $lowStockThreshold],
                '',
                '&',
                PHP_QUERY_RFC3986
            );
            $lateOrderCutoffTs = strtotime($today . ' -' . $lateOrderDays . ' days');
            $lateOrderCutoff = date('Y-m-d', $lateOrderCutoffTs === false ? time() : $lateOrderCutoffTs);
            $lateOrderCount = $this->dashboard->lateOrderCount($lateOrderCutoff);
            $lateOrdersPath = 'commandes?' . http_build_query(
                ['status' => 'validated', 'date_to' => $lateOrderCutoff],
                '',
                '&',
                PHP_QUERY_RFC3986
            );
        }

        $ordersCount = 0;
        if ($canViewOrders) {
            $orders = $this->dashboard->recentOrders($from, $to);
            $ordersCount = $this->dashboard->countOrders($from, $to);
        }
        if ($canViewIndicators) {
            $indicators = $this->dashboard->indicators($from, $to);
            $revenue = $indicators['revenue'];
            $pendingOrders = $indicators['pending'];
        }
        if ($canViewCharts) {
            $chartPoints = $this->buildChartPoints($from, $to, $this->dashboard->dailyStats($from, $to));
            foreach ($chartPoints as $point) {
                $chartMaxRevenue = max($chartMaxRevenue, (float) $point['revenue']);
                $chartMaxOrders = max($chartMaxOrders, (int) $point['orders_count']);
            }
        }

        $this->app->render('welcome', [
            'today' => $today,
            'period' => $period,
            'period_from' => $from,
            'period_to' => $to,
            'period_label' => $periodLabel,
            'dashboard_orders' => $orders,
            'dashboard_orders_count' => $ordersCount,
            'dashboard_revenue' => $revenue,
            'pending_orders' => $pendingOrders,
            'chart_points' => $chartPoints,
            'chart_max_revenue' => $chartMaxRevenue,
            'chart_max_orders' => $chartMaxOrders,
            'can_view_orders' => $canViewOrders,
            'can_view_indicators' => $canViewIndicators, 'can_view_charts' => $canViewCharts,
            'low_stock_count' => $lowStockCount,
            'low_stock_threshold' => $lowStockThreshold,
            'low_stock_path' => $lowStockPath,
            'late_order_count' => $lateOrderCount,
            'late_order_days' => $lateOrderDays,
            'late_orders_path' => $lateOrdersPath,
            'verification_required' => $user !== null && $user->email_verified_at === null,
            'period_error' => $canViewOrders ? $periodError : '',
            'orders_path' => 'commandes?' . http_build_query(['date_from' => $from, 'date_to' => $to], '', '&', PHP_QUERY_RFC3986),
            'status_labels' => OrderWorkflow::LABELS,
        ]);
    }

    /** Read the configured threshold, falling back to 10 when invalid. */
    private function lowStockThreshold(): int
    {
        $raw = $this->config->get('dashboard.low_stock_threshold', 10);
        if (!is_numeric($raw)) {
            return 10;
        }

        return max(0, (int) $raw);
    }

    /** Read the configured late-order delay, falling back to 7 days when invalid. */
    private function lateOrderDays(): int
    {
        $raw = $this->config->get('dashboard.late_order_days', 7);
        if (!is_numeric($raw)) {
            return 7;
        }

        return max(1, (int) $raw);
    }

    /**
     * @return array{0:string,1:string,2:string,3:string,4:string}
     */
    private function resolvePeriod(string $today): array
    {
        $query = $this->app->request()->query;
        $period = $this->queryValue($query, 'period', 'today');

        $from = $today;
        $to = $today;
        $label = "Aujourd'hui";
        $error = '';
        $baseTs = strtotime($today);
        $baseTs = $baseTs === false ? time() : $baseTs;

        if ($period === '7d') {
            $ts = strtotime($today . ' -6 days');
            $from = date('Y-m-d', $ts === false ? $baseTs : $ts);
            $label = '7 derniers jours';
        } elseif ($period === '30d') {
            $ts = strtotime($today . ' -29 days');
            $from = date('Y-m-d', $ts === false ? $baseTs : $ts);
            $label = '30 derniers jours';
        } elseif ($period === 'month') {
            $from = date('Y-m-01', $baseTs);
            $label = 'Mois en cours';
        } elseif ($period === 'custom') {
            $rawFrom = $this->queryValue($query, 'date_from', $this->queryValue($query, 'from', ''));
            $rawTo = $this->queryValue($query, 'date_to', $this->queryValue($query, 'to', ''));
            if ($this->isValidDate($rawFrom) && $this->isValidDate($rawTo) && $rawFrom <= $rawTo
                && (new \DateTimeImmutable($rawFrom))->diff(new \DateTimeImmutable($rawTo))->days <= 365) {
                $from = $rawFrom;
                $to = $rawTo;
                $label = 'Période personnalisée';
            } else {
                $period = 'today';
                $error = 'Choisissez des dates valides, dans l’ordre, sur 366 jours maximum. La période affichée est aujourd’hui.';
            }
        } elseif ($period !== 'today') {
            $period = 'today';
        }

        return [$period, $from, $to, $label, $error];
    }

    /**
     * @param mixed $query
     */
    private function queryValue($query, string $key, string $default): string
    {
        $value = $default;
        if (is_array($query) && isset($query[$key]) && is_string($query[$key])) {
            $value = $query[$key];
        } elseif (is_object($query) && isset($query->$key) && is_string($query->$key)) {
            $value = $query->$key;
        }

        return $value;
    }

    /**
     * @param list<array{day:string,revenue:string,orders_count:int}> $rows
     * @return list<array{day:string,label:string,revenue:string,orders_count:int}>
     */
    private function buildChartPoints(string $from, string $to, array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[$row['day']] = $row;
        }

        $points = [];
        $start = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);
        for ($current = $start; $current <= $end; $current = $current->modify('+1 day')) {
            $day = $current->format('Y-m-d');
            $row = $indexed[$day] ?? null;
            $points[] = [
                'day' => $day,
                'label' => $current->format('d/m'),
                'revenue' => $row !== null ? $row['revenue'] : '0',
                'orders_count' => $row !== null ? $row['orders_count'] : 0,
            ];
        }

        return $points;
    }

    private function isValidDate(string $value): bool
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1 || substr($value, 0, 4) === '0000') return false;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    public function hello(string $name): void
    {
        $this->app->render('hello', [
            'name' => $name,
        ]);
    }
}
