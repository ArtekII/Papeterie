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
        $role = 'guest';
        $userId = $this->session->get('user_id');
        if (is_int($userId)) {
            $user = (new User($this->db))->activeById($userId);
            if ($user !== null) {
                $role = $user->role;
            }
        }
        $canViewOrders = $this->permissions->allows($role, 'orders.view');

        if ($canViewOrders) {
            $orderModel = new Order($this->db);
            $orders = $orderModel->activeBetween($from, $to);
            $revenue = $orderModel->revenueBetween($from, $to);
            $pendingOrders = $orderModel->countPending();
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
            'dashboard_revenue' => $revenue,
            'pending_orders' => $pendingOrders,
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
