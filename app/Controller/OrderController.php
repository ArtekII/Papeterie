<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\Product;
use App\Model\User;
use App\Utils\Config;
use App\Utils\Permissions;
use DomainException;
use App\Utils\OrderCreator;
use App\Utils\OrderWorkflow;
use App\Utils\OrderValidationException;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class OrderController
{
    /** @var Engine */
    private $app;
    /** @var SimplePdo */
    private $db;
    /** @var Session */
    private $session;
    /** @var Config */
    private $config;
    /** @var Permissions */
    private $permissions;
    /** @var OrderWorkflow */
    private $workflow;
    /** @var OrderCreator */
    private $creator;

    public function __construct(Engine $app, SimplePdo $db, Session $session, Config $config, OrderCreator $creator, Permissions $permissions, OrderWorkflow $workflow)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->config = $config;
        $this->creator = $creator;
        $this->permissions = $permissions;
        $this->workflow = $workflow;
    }

    public function index(): void
    {
        $rawPage = $this->app->request()->query['page'];
        $requested = filter_var($rawPage, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = $requested !== false ? $requested : 1;
        $count = $this->db->fetchRow('SELECT COUNT(*) AS total FROM orders WHERE deleted_at IS NULL');
        $total = $count !== null ? (int) $count['total'] : 0;
        $totalPages = max(1, (int) ceil($total / 10));
        $page = min($page, $totalPages);
        $orders = $this->db->fetchAll(
            'SELECT o.id, o.ordered_at, o.status, o.total, c.name AS client_name, '
            . 'u.name AS author_name, COALESCE(l.line_count, 0) AS line_count '
            . 'FROM orders o LEFT JOIN clients c ON c.id = o.client_id '
            . 'LEFT JOIN users u ON u.id = o.user_id '
            . 'LEFT JOIN (SELECT order_id, COUNT(*) AS line_count FROM order_lines GROUP BY order_id) l ON l.order_id = o.id '
            . 'WHERE o.deleted_at IS NULL ORDER BY o.ordered_at DESC, o.id DESC LIMIT ? OFFSET ?',
            [10, ($page - 1) * 10]
        );
        $this->app->render('orders/index', [
            'orders' => $orders, 'total' => $total, 'page' => $page, 'total_pages' => $totalPages,
            'first' => $total > 0 ? ($page - 1) * 10 + 1 : 0, 'last' => min($page * 10, $total),
            'status_labels' => OrderWorkflow::LABELS, 'viewer' => $this->viewer(),
        ]);
    }

    public function create(): void
    {
        $this->form('', [['product_id' => '', 'quantity' => '1']]);
    }

    public function store(): void
    {
        $data = $this->app->request()->data;
        $clientId = is_string($data['client_id']) ? $data['client_id'] : '';
        $rows = $this->inputRows();
        if ($data['action'] === 'add_line' && count($rows) < 100) {
            $rows[] = ['product_id' => '', 'quantity' => '1'];
            $this->form($clientId, $rows);
            return;
        }
        $userId = $this->session->get('user_id');
        if (!is_int($userId) || (new User($this->db))->activeById($userId) === null) {
            $this->app->halt(403, 'Accès interdit.');
            return;
        }
        try {
            $id = $this->creator->create($userId, $clientId, $rows);
        } catch (OrderValidationException $exception) {
            $this->app->response()->status(422);
            $this->form($clientId, $rows, $exception->errors());
            return;
        } catch (DomainException $exception) {
            $this->app->halt(403, 'Accès interdit.');
            return;
        }
        $this->session->set('order_created', $id);
        $this->app->response()->status(303);
        $this->app->response()->header('Location', $this->config->baseUrl() . 'commandes/' . $id);
    }

    /** @param string|int $id Route parameter */
    public function edit($id): void
    {
        $id = (int) $id;
        $order = $this->editable($id);
        if ($order === null) { return; }
        $rows = [];
        /** @var list<OrderLine> $lines */
        $lines = (new OrderLine($this->db))->eq('order_id', $id)->findAll();
        foreach ($lines as $line) {
            $rows[] = ['product_id' => (string) $line->product_id, 'quantity' => (string) $line->quantity];
        }
        $this->form((string) $order->client_id, $rows, [], $order);
    }

    /** @param string|int $id Route parameter */
    public function update($id): void
    {
        $id = (int) $id;
        $order = $this->editable($id);
        if ($order === null) { return; }
        $rows = $this->inputRows();
        $data = $this->app->request()->data;
        if ($data['action'] === 'add_line' && count($rows) < 100) {
            $rows[] = ['product_id' => '', 'quantity' => '1'];
            $this->form((string) $order->client_id, $rows, [], $order);
            return;
        }
        $remove = $data['remove_line'];
        if (is_string($remove) && ctype_digit($remove) && isset($rows[(int) $remove]) && count($rows) > 1) {
            unset($rows[(int) $remove]);
            $this->form((string) $order->client_id, array_values($rows), [], $order);
            return;
        }
        try {
            $this->creator->update((int) $this->session->get('user_id'), $id, $rows);
        } catch (OrderValidationException $exception) {
            $this->app->response()->status(422);
            $this->form((string) $order->client_id, $rows, $exception->errors(), $order);
            return;
        } catch (DomainException $exception) {
            $this->app->halt($exception->getCode(), $exception->getMessage());
            return;
        }
        $this->session->set('order_updated', $id);
        $this->app->response()->status(303);
        $this->app->response()->header('Location', $this->config->baseUrl() . 'commandes/' . $id);
    }

    private function editable(int $id): ?Order
    {
        $userId = $this->session->get('user_id');
        if (!is_int($userId)) {
            $this->app->halt(403, 'Accès interdit.');
            return null;
        }
        try {
            return $this->creator->editable($userId, $id);
        } catch (DomainException $exception) {
            $this->app->halt($exception->getCode(), $exception->getMessage());
            return null;
        }
    }

    /** @return list<array{product_id:string,quantity:string}> */
    private function inputRows(): array
    {
        $data = $this->app->request()->data;
        $rawRows = $data['lines'];
        $rows = [];
        if (is_array($rawRows)) {
            foreach (array_slice(array_values($rawRows), 0, 101) as $row) {
                $rows[] = [
                    'product_id' => is_array($row) && is_string($row['product_id'] ?? null) ? $row['product_id'] : '',
                    'quantity' => is_array($row) && is_string($row['quantity'] ?? null) ? $row['quantity'] : '',
                ];
            }
        }
        return $rows;
    }

    /** @param string|int $id Route parameter */
    public function changeStatus($id): void
    {
        $id = (int) $id;
        $userId = $this->session->get('user_id');
        if (!is_int($userId)) {
            $this->app->halt(403, 'Accès interdit.');
            return;
        }
        $target = $this->app->request()->data['status'];
        try {
            $this->workflow->transition($userId, $id, is_string($target) ? $target : '');
        } catch (DomainException $exception) {
            if (in_array($exception->getCode(), [403, 404], true)) {
                $this->app->halt($exception->getCode(), $exception->getMessage());
            } else {
                $this->app->response()->status($exception->getCode());
                $this->renderOrder($id, $exception->getMessage());
            }
            return;
        }
        $this->session->set('order_status_changed', $id);
        $this->app->response()->status(303);
        $this->app->response()->header('Location', $this->config->baseUrl() . 'commandes/' . $id);
    }

    /** @param string|int $id Route parameter */
    public function show($id): void
    {
        $this->renderOrder((int) $id);
    }

    private function renderOrder(int $id, string $statusError = ''): void
    {
        $order = new Order($this->db);
        $order->find($id);
        if (!$order->isHydrated() || $order->deleted_at !== null) {
            $this->app->response()->status(404);
            $this->app->render('errors/not_found', [
                'message' => "La commande n° {$id} n’existe pas ou a été supprimée. Le lien est peut-être erroné.",
                'back_path' => 'commandes',
                'back_label' => 'Retour à la liste des commandes',
                'section' => 'orders',
            ]);
            return;
        }
        $client = new Client($this->db);
        $client->find($order->client_id);
        $rows = [];
        /** @var list<OrderLine> $orderLines */
        $orderLines = (new OrderLine($this->db))->eq('order_id', $id)->findAll();
        foreach ($orderLines as $line) {
            $product = new Product($this->db);
            $product->find($line->product_id);
            $rows[] = ['product_name' => $product->isHydrated() ? $product->name : 'Produit indisponible',
                'quantity' => $line->quantity, 'unit_price' => $line->unit_price, 'line_total' => $line->line_total];
        }
        $created = $this->session->get('order_created') === $id;
        if ($created) { $this->session->delete('order_created'); }
        $viewer = $this->viewer();
        $canEdit = $viewer !== null && $order->status === 'draft'
            && $this->permissions->canUpdateOrder($viewer->role, (int) $viewer->id, (int) $order->user_id);
        $updated = $this->session->get('order_updated') === $id;
        if ($updated) { $this->session->delete('order_updated'); }
        $statusChanged = $this->session->get('order_status_changed') === $id;
        if ($statusChanged) { $this->session->delete('order_status_changed'); }
        $statusActions = $viewer !== null
            ? $this->workflow->available($viewer->role, (int) $viewer->id, (int) $order->user_id, $order->status) : [];
        $this->app->render('orders/show', [
            'status_actions' => $statusActions, 'status_labels' => OrderWorkflow::LABELS,
            'status_error' => $statusError, 'status_changed' => $statusChanged,
            'client_info' => $client->isHydrated() ? [
                'id' => $client->id, 'email' => $client->email, 'phone' => $client->phone,
                'address' => $client->address, 'archived' => $client->deleted_at !== null,
            ] : null,
            'order' => $order, 'client_name' => $client->isHydrated() ? $client->name : 'Client indisponible',
            'lines' => $rows, 'created' => $created, 'updated' => $updated, 'can_edit' => $canEdit, 'viewer' => $viewer,
        ]);
    }

    /** @param list<array{product_id:string,quantity:string}> $rows
     * @param list<string> $errors
     */
    private function form(string $clientId, array $rows, array $errors = [], ?Order $order = null): void
    {
        $products = (new Product($this->db))->isNull('deleted_at')->findAll();
        $snapshots = [];
        if ($order !== null) {
            /** @var list<OrderLine> $storedLines */
            $storedLines = (new OrderLine($this->db))->eq('order_id', $order->id)->findAll();
            $known = [];
            /** @var Product $product */
            foreach ($products as $product) { $known[(int) $product->id] = true; }
            foreach ($storedLines as $line) {
                $snapshots[(int) $line->product_id] = (string) $line->unit_price;
                if (!isset($known[(int) $line->product_id])) {
                    $product = new Product($this->db);
                    $product->find($line->product_id);
                    if ($product->isHydrated()) { $products[] = $product; }
                }
            }
        }
        $client = new Client($this->db);
        if ($order !== null) { $client->find($order->client_id); }
        $this->app->render('orders/create', [
            'clients' => (new Client($this->db))->isNull('deleted_at')->findAll(),
            'products' => $products, 'editing' => $order !== null, 'order_id' => $order !== null ? $order->id : null,
            'client_name' => $client->isHydrated() ? $client->name : 'Client indisponible',
            'price_snapshots' => $snapshots,
            'client_id' => $clientId, 'lines' => $rows !== [] ? $rows : [['product_id' => '', 'quantity' => '1']], 'errors' => $errors, 'viewer' => $this->viewer(),
        ]);
    }

    private function viewer(): ?User
    {
        $id = $this->session->get('user_id');
        return is_int($id) ? (new User($this->db))->activeById($id) : null;
    }
}
