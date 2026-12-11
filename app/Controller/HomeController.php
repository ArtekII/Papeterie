<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Order;
use App\Model\User;
use App\Utils\Config;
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

    /** @var Config */
    private $config;

    /** @var SimplePdo */
    private $db;

    /** @var Session */
    private $session;

    /** @var Permissions */
    private $permissions;

    public function __construct(Engine $app, Config $config, SimplePdo $db, Session $session, Permissions $permissions)
    {
        $this->app = $app;
        $this->config = $config;
        $this->db = $db;
        $this->session = $session;
        $this->permissions = $permissions;
    }

    public function index(): void
    {
        $today = date('Y-m-d');
        [$period, $from, $to, $periodLabel] = $this->resolvePeriod($today);
        $orders = [];
        $revenue = '0';
        $pendingOrders = 0;
        $chartPoints = [];
        $chartMaxRevenue = 0.0;
        $chartMaxOrders = 0;
        $role = 'guest';
        $userId = $this->session->get('user_id');
        if (is_int($userId)) {
            $user = (new User($this->db))->activeById($userId);
            if ($user !== null) {
                $role = $user->role;
            }
        }
        $canViewOrders = $this->permissions->allows($role, 'orders.view');

        $ordersTotal = 0.0;
        if ($canViewOrders) {
            $orderModel = new Order($this->db);
            $orders = $orderModel->activeBetween($from, $to);
            $revenue = $orderModel->revenueBetween($from, $to);
            $pendingOrders = $orderModel->countPending();
            $chartPoints = $this->buildChartPoints($from, $to, $orderModel->dailyStatsBetween($from, $to));
            foreach ($chartPoints as $point) {
                $chartMaxRevenue = max($chartMaxRevenue, (float) $point['revenue']);
                $chartMaxOrders = max($chartMaxOrders, (int) $point['orders_count']);
            }
            foreach ($orders as $order) {
                $total = $order['total'] ?? 0;
                $ordersTotal += is_numeric($total) ? (float) $total : 0.0;
            }
        }

        $this->app->render('welcome', [
            'message' => 'You are gonna do great things!',
            'env' => $this->config->env(),
            'debug' => $this->config->isDebug(),
            'today' => $today,
            'period' => $period,
            'period_from' => $from,
            'period_to' => $to,
            'period_label' => $periodLabel,
            'dashboard_orders' => $orders,
            'dashboard_orders_count' => count($orders),
            'dashboard_orders_total' => $ordersTotal,
            'dashboard_revenue' => $revenue,
            'pending_orders' => $pendingOrders,
            'chart_points' => $chartPoints,
            'chart_max_revenue' => $chartMaxRevenue,
            'chart_max_orders' => $chartMaxOrders,
            'can_view_orders' => $canViewOrders,
            'status_labels' => OrderWorkflow::LABELS,
        ]);
    }

    /**
     * @return array{0:string,1:string,2:string,3:string}
     */
    private function resolvePeriod(string $today): array
    {
        $query = $this->app->request()->query;
        $period = $this->queryValue($query, 'period', 'today');

        $from = $today;
        $to = $today;
        $label = "Aujourd'hui";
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
            $rawFrom = $this->queryValue($query, 'from', $today);
            $rawTo = $this->queryValue($query, 'to', $today);
            if ($this->isValidDate($rawFrom) && $this->isValidDate($rawTo) && $rawFrom <= $rawTo) {
                $from = $rawFrom;
                $to = $rawTo;
                $label = 'Période personnalisée';
            } else {
                $period = 'today';
            }
        } elseif ($period !== 'today') {
            $period = 'today';
        }

        return [$period, $from, $to, $label];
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
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    public function hello(string $name): void
    {
        $this->app->render('hello', [
            'name' => $name,
        ]);
    }
}
