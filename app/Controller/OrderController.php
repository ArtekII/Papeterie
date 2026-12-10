<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\Product;
use App\Model\User;
use App\Utils\Config;
use DomainException;
use App\Utils\OrderCreator;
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
    /** @var OrderCreator */
    private $creator;

    public function __construct(Engine $app, SimplePdo $db, Session $session, Config $config, OrderCreator $creator)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->config = $config;
        $this->creator = $creator;
    }

    public function create(): void
    {
        $this->form('', [['product_id' => '', 'quantity' => '1']]);
    }

    public function store(): void
    {
        $data = $this->app->request()->data;
        $clientId = is_string($data['client_id']) ? $data['client_id'] : '';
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

    public function show(int $id): void
    {
        $order = new Order($this->db);
        $order->find($id);
        if (!$order->isHydrated() || $order->deleted_at !== null) {
            $this->app->halt(404, 'Commande introuvable.');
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
        $this->app->render('orders/show', [
            'order' => $order, 'client_name' => $client->isHydrated() ? $client->name : 'Client indisponible',
            'lines' => $rows, 'created' => $created, 'viewer' => $this->viewer(),
        ]);
    }

    /** @param list<array{product_id:string,quantity:string}> $rows
     * @param list<string> $errors
     */
    private function form(string $clientId, array $rows, array $errors = []): void
    {
        $this->app->render('orders/create', [
            'clients' => (new Client($this->db))->isNull('deleted_at')->findAll(),
            'products' => (new Product($this->db))->isNull('deleted_at')->findAll(),
            'client_id' => $clientId, 'lines' => $rows !== [] ? $rows : [['product_id' => '', 'quantity' => '1']], 'errors' => $errors, 'viewer' => $this->viewer(),
        ]);
    }

    private function viewer(): ?User
    {
        $id = $this->session->get('user_id');
        return is_int($id) ? (new User($this->db))->activeById($id) : null;
    }
}
