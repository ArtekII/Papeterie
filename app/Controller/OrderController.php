<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\Product;
use App\Model\User;
use App\Utils\Config;
use App\Utils\Navigation;
use App\Utils\Permissions;
use DomainException;
use App\Utils\OrderCreator;
use App\Utils\OrderWorkflow;
use App\Utils\OrderValidationException;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

/**
 * Orders: reads the request, checks rights and renders the page. Database
 * access goes through the models; business rules (totals, stock, statuses)
 * live in OrderCreator and OrderWorkflow.
 */
class OrderController
{
    private const PER_PAGE = 10;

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
        $rawStatus = $this->app->request()->query['status'] ?? '';

        $status = is_string($rawStatus)
        && array_key_exists($rawStatus, OrderWorkflow::LABELS)
        ? $rawStatus
        : null;

        $dateFrom = $this->readDateFilter('date_from');
        $dateTo = $this->readDateFilter('date_to');

        $rawSearch = $this->app->request()->query['q'] ?? '';
        $search = is_string($rawSearch) ? trim($rawSearch) : '';
        $search = mb_substr($search, 0, 100);

        $rawSort = $this->app->request()->query['sort'] ?? 'ordered_at';

        $sort = is_string($rawSort)
            && array_key_exists($rawSort, Order::SORT_COLUMNS)
            ? $rawSort
            : 'ordered_at';

        $rawDirection = $this->app->request()->query['direction'] ?? 'desc';
        $direction = $rawDirection === 'asc' ? 'asc' : 'desc';

        $rawPage = $this->app->request()->query['page'] ?? 1;
        $requested = filter_var($rawPage, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = $requested !== false ? $requested : 1;
        $total = (new Order($this->db))->countActive($status, $dateFrom, $dateTo, $search);
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $totalPages);
        $orders = (new Order($this->db))->activePage(self::PER_PAGE, ($page - 1) * self::PER_PAGE, $status, $dateFrom, $dateTo, $search, $sort, $direction);
        $this->app->render('orders/index', [
            'orders' => $this->forView($orders), 'total' => $total, 'page' => $page, 'total_pages' => $totalPages,
            'first' => $total > 0 ? ($page - 1) * self::PER_PAGE + 1 : 0, 'last' => min($page * self::PER_PAGE, $total),
            'status_labels' => OrderWorkflow::LABELS,
            'status' => $status,
            'date_from' => $dateFrom, 'date_to' => $dateTo,
            'q' => $search,
            'sort' => $sort,
            'direction' => $direction,
        ]);
    }

    private function readDateFilter(string $key): ?string
{
    $raw = $this->app->request()->query[$key] ?? '';

    if (
        !is_string($raw)
        || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $raw) !== 1
    ) {
        return null;
    }

    $year = (int) substr($raw, 0, 4);
    $month = (int) substr($raw, 5, 2);
    $day = (int) substr($raw, 8, 2);

    return checkdate($month, $day, $year) ? $raw : null;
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
        $requestKey = $data['request_key'];
        if (!is_string($requestKey) || preg_match('/^[a-f0-9]{64}$/D', $requestKey) !== 1) {
            $errors = ['Le formulaire est incomplet ou a expiré. Rechargez-le avant de réessayer.'];
            if ($this->jsonCreation()) {
                $this->app->json(['ok' => false, 'errors' => $errors, 'field_errors' => []], 422);
            } else {
                $this->app->response()->status(422);
                $this->form($clientId, $rows, $errors);
            }
            return;
        }
        try {
            $id = $this->creator->create($userId, $clientId, $rows, $requestKey);
        } catch (OrderValidationException $exception) {
            if ($this->jsonCreation()) {
                $this->app->json(['ok' => false, 'errors' => $exception->errors(), 'field_errors' => $exception->fieldErrors()], 422);
                return;
            }
            $this->app->response()->status(422);
            $this->form($clientId, $rows, $exception->errors(), null, $exception->fieldErrors());
            return;
        } catch (DomainException $exception) {
            $status = in_array($exception->getCode(), [403, 409, 422], true) ? $exception->getCode() : 403;
            if ($this->jsonCreation()) {
                $this->app->json(['ok' => false, 'errors' => [$exception->getMessage()]], $status);
            } else {
                $this->app->halt($status, $exception->getMessage());
            }
            return;
        }
        $this->session->set('order_created', $id);
        if ($this->jsonCreation()) {
            $this->app->json(['ok' => true, 'order_id' => $id, 'redirect' => $this->orderUrl($id)]);
            return;
        }
        $this->app->response()->status(303);
        $this->app->response()->header('Location', $this->orderUrl($id));
    }

    private function jsonCreation(): bool
    {
        return $this->app->request()->data['_response'] === 'json';
    }

    private function creationKey(): string
    {
        $key = $this->app->request()->data['request_key'];
        return is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) === 1 ? $key : bin2hex(random_bytes(32));
    }

    /** @param string|int $id Route parameter */
    public function edit($id): void
    {
        $id = (int) $id;
        $order = $this->editable($id);
        if ($order === null) { return; }
        $rows = [];
        foreach ((new OrderLine($this->db))->forOrder($id) as $line) {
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
            $this->form((string) $order->client_id, $rows, $exception->errors(), $order, $exception->fieldErrors());
            return;
        } catch (DomainException $exception) {
            $this->app->halt($exception->getCode(), $exception->getMessage());
            return;
        }
        $this->session->set('order_updated', $id);
        $this->app->response()->status(303);
        $this->app->response()->header('Location', $this->orderUrl($id));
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
        $this->app->response()->header('Location', $this->orderUrl($id));
    }

    /** @param string|int $id Route parameter */
    public function show($id): void
    {
        $this->renderOrder((int) $id);
    }

    private function renderOrder(int $id, string $statusError = ''): void
    {
        $order = (new Order($this->db))->activeById($id);
        if ($order === null) {
            $this->app->response()->status(404);
            $this->app->render('errors/not_found', [
                'message' => "La commande n° {$id} n’existe pas ou a été supprimée. Le lien est peut-être erroné.",
                'back_path' => 'commandes',
                'back_label' => 'Retour à la liste des commandes',
                'section' => 'orders',
            ]);
            return;
        }
        $client = (new Client($this->db))->byIdIncludingDeleted((int) $order->client_id);
        $rows = [];
        foreach ((new OrderLine($this->db))->forOrder($id) as $line) {
            $rows[] = ['product_name' => $line->product_name ?? 'Produit indisponible',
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
            'status_history' => $this->db->runQuery('SELECT h.*, u.name AS user_name FROM order_status_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.order_id = ? ORDER BY h.created_at ASC, h.id ASC', [$id])->fetchAll(\PDO::FETCH_ASSOC),
            'status_actions' => $statusActions, 'status_labels' => OrderWorkflow::LABELS,
            'status_error' => $statusError, 'status_changed' => $statusChanged,
            'client_info' => $client !== null ? [
                'id' => $client->id, 'email' => $client->email, 'phone' => $client->phone,
                'address' => $client->address, 'archived' => $client->deleted_at !== null,
            ] : null,
            'order' => $order->toArray(), 'client_name' => $client !== null ? $client->name : 'Client indisponible',
            'lines' => $rows, 'created' => $created, 'updated' => $updated, 'can_edit' => $canEdit,
        ]);
    }

    /** @param list<array{product_id:string,quantity:string}> $rows
     * @param list<string> $errors
     * @param array<string, string> $fieldErrors
     */
    private function form(string $clientId, array $rows, array $errors = [], ?Order $order = null, array $fieldErrors = []): void
    {
        $products = (new Product($this->db))->activeList();
        $snapshots = [];
        if ($order !== null) {
            $known = [];
            foreach ($products as $product) {
                $known[(int) $product->id] = true;
            }
            // Keep the price stored in each line, and keep products deleted
            // since the order was taken so the line can still be shown.
            foreach ((new OrderLine($this->db))->forOrder((int) $order->id) as $line) {
                $snapshots[(int) $line->product_id] = (string) $line->unit_price;
                if (!isset($known[(int) $line->product_id])) {
                    $product = (new Product($this->db))->byIdIncludingDeleted((int) $line->product_id);
                    if ($product !== null) {
                        $products[] = $product;
                    }
                }
            }
        }
        $client = $order !== null ? (new Client($this->db))->byIdIncludingDeleted((int) $order->client_id) : null;
        $this->app->render('orders/create', [
            'clients' => $this->forView((new Client($this->db))->activeList()),
            'products' => $this->forView($products), 'editing' => $order !== null, 'order_id' => $order !== null ? $order->id : null,
            'client_name' => $client !== null ? $client->name : 'Client indisponible',
            'price_snapshots' => $snapshots,
            'client_id' => $clientId, 'lines' => $rows !== [] ? $rows : [['product_id' => '', 'quantity' => '1']], 'errors' => $errors,
            'field_errors' => $fieldErrors,
            'request_key' => $order === null ? $this->creationKey() : '',
            'request_owner' => (int) $this->session->get('user_id'),
        ]);
    }

    /**
     * Views get plain arrays: Twig would otherwise call ActiveRecord's query
     * methods when a column is empty.
     *
     * @param list<Order>|list<Client>|list<Product> $records
     * @return list<array<string, mixed>>
     */
    private function forView(array $records): array
    {
        return array_map(static function ($record): array {
            return $record->toArray();
        }, $records);
    }

    private function orderUrl(int $id): string
    {
        $candidate = $this->app->request()->data['return_to'] ?? $this->session->get('navigation.commandes');
        $path = Navigation::returnPath('commandes', $candidate);
        $query = $path === 'commandes' ? '' : '?' . http_build_query(['return_to' => $path], '', '&', PHP_QUERY_RFC3986);
        return $this->config->baseUrl() . 'commandes/' . $id . $query;
    }

    private function viewer(): ?User
    {
        $id = $this->session->get('user_id');
        return is_int($id) ? (new User($this->db))->activeById($id) : null;
    }
}
