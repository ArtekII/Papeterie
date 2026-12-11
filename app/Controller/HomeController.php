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
        $todayOrders = [];
        $todayRevenue = '0';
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
            $todayOrders = $orderModel->activeForDate($today);
            $todayRevenue = $orderModel->revenueForDate($today);
            $pendingOrders = $orderModel->countPending();
        }

        $this->app->render('welcome', [
            'message' => 'You are gonna do great things!',
            'env' => $this->config->env(),
            'debug' => $this->config->isDebug(),
            'today' => $today,
            'today_orders' => $todayOrders,
            'today_orders_count' => count($todayOrders),
            'today_revenue' => $todayRevenue,
            'pending_orders' => $pendingOrders,
            'can_view_orders' => $canViewOrders,
            'status_labels' => OrderWorkflow::LABELS,
        ]);
    }

    public function hello(string $name): void
    {
        $this->app->render('hello', [
            'name' => $name,
        ]);
    }
}
