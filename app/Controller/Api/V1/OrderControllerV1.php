<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Controller\Api\ApiResponder;
use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\User;
use App\Utils\ArchiveManager;
use App\Utils\Config;
use App\Utils\OrderCreator;
use App\Utils\OrderValidationException;
use DomainException;
use flight\database\SimplePdo;
use flight\Engine;
use stdClass;

class OrderControllerV1
{
    private const PER_PAGE = 20;

    /** @var SimplePdo */
    protected $db;
    /** @var ApiResponder */
    private $responder;
    /** @var Engine */
    protected $app;
    /** @var Config */
    private $config;
    /** @var OrderCreator */
    private $creator;
    /** @var ArchiveManager */
    private $archives;

    public function __construct(
        SimplePdo $db,
        ApiResponder $responder,
        Engine $app,
        Config $config,
        OrderCreator $creator,
        ArchiveManager $archives
    ) {
        $this->db = $db;
        $this->responder = $responder;
        $this->app = $app;
        $this->config = $config;
        $this->creator = $creator;
        $this->archives = $archives;
    }

    public function index(): void
    {
        $orders = (new Order($this->db))->activePage(self::PER_PAGE, 0);
        $this->responder->ok(OrderPresenterV1::many($orders));
    }

    public function show(string $id): void
    {
        $this->respondOrder((int) $id);
    }

    public function store(): void
    {
        $actor = $this->actor();
        if ($actor === null) { return; }
        $data = $this->input(true);
        if ($data === null) { return; }

        try {
            $id = $this->creator->create((int) $actor->id, $data['client_id'], $data['lines']);
        } catch (DomainException $exception) {
            $this->writeError($exception);
            return;
        }
        $this->app->response()->header('Location', $this->config->baseUrl() . 'api/' . $this->version() . '/commandes/' . $id);
        $this->respondOrder($id, 201);
    }

    public function update(string $id): void
    {
        $actor = $this->actor();
        if ($actor === null) { return; }

        try {
            $this->creator->editable((int) $actor->id, (int) $id);
            $data = $this->input(false);
            if ($data === null) { return; }
            $this->creator->update((int) $actor->id, (int) $id, $data['lines']);
        } catch (DomainException $exception) {
            $this->writeError($exception);
            return;
        }
        $this->respondOrder((int) $id);
    }

    public function destroy(string $id): void
    {
        $actor = $this->actor();
        if ($actor === null) { return; }

        try {
            $this->archives->archive((int) $actor->id, 'orders', (int) $id);
        } catch (DomainException $exception) {
            $this->writeError($exception);
            return;
        }
        $this->app->response()->clearBody()->status(204);
    }

    private function actor(): ?User
    {
        $id = $this->config->get('api.user_id');
        if (!is_int($id) || $id < 1) {
            $this->responder->error('Compte API non configuré', 503);
            return null;
        }
        $actor = (new User($this->db))->activeById($id);
        if ($actor === null || $actor->email_verified_at === null) {
            $this->responder->error('Accès interdit.', 403);
            return null;
        }
        return $actor;
    }

    /** @return array{client_id: string, lines: list<array{product_id: string, quantity: string}>}|null */
    private function input(bool $creating): ?array
    {
        $data = json_decode($this->app->request()->getBody());
        if (!$data instanceof stdClass) {
            $this->responder->error('Corps JSON invalide', 400);
            return null;
        }
        $allowed = $creating ? ['client_id', 'lines'] : ['lines'];
        if (array_diff(array_keys(get_object_vars($data)), $allowed) !== []) {
            $this->responder->error('Champs non autorisés', 400);
            return null;
        }
        $clientId = $data->client_id ?? '';
        if ((!is_int($clientId) && !is_string($clientId)) || !isset($data->lines) || !is_array($data->lines)) {
            $this->responder->error('client_id et lines : format invalide', 400);
            return null;
        }
        $rows = [];
        foreach ($data->lines as $line) {
            if (!$line instanceof stdClass
                || array_diff(array_keys(get_object_vars($line)), ['product_id', 'quantity']) !== []) {
                $this->responder->error('lines : format invalide', 400);
                return null;
            }
            $productId = $line->product_id ?? '';
            $quantity = $line->quantity ?? '';
            if ((!is_int($productId) && !is_string($productId)) || (!is_int($quantity) && !is_string($quantity))) {
                $this->responder->error('lines : produit ou quantité invalide', 400);
                return null;
            }
            $rows[] = ['product_id' => (string) $productId, 'quantity' => (string) $quantity];
        }
        return ['client_id' => (string) $clientId, 'lines' => $rows];
    }

    protected function writeError(DomainException $exception): void
    {
        if ($exception instanceof OrderValidationException) {
            $this->responder->error(implode(' ', $exception->errors()), 400);
            return;
        }
        $code = $exception->getCode();
        if (!in_array($code, [403, 404, 409], true)) {
            throw $exception;
        }
        $this->responder->error($exception->getMessage(), $code);
    }

    private function respondOrder(int $orderId, int $code = 200): void
    {
        $order = $orderId > 0 ? (new Order($this->db))->activeById($orderId) : null;
        if ($order === null) {
            $this->responder->error('Commande introuvable', 404);
            return;
        }

        $client = (new Client($this->db))->activeById((int) $order->client_id);
        $author = (new User($this->db))->activeById((int) $order->user_id);
        $lines = (new OrderLine($this->db))->forOrder($orderId);

        $this->responder->ok($this->presentOrder(
            $order,
            $lines,
            $client !== null ? (string) $client->name : null,
            $author !== null ? (string) $author->name : null
        ), $code);
    }

    protected function version(): string
    {
        return 'v1';
    }

    /**
     * @param list<OrderLine> $lines
     * @return array<string, mixed>
     */
    protected function presentOrder(Order $order, array $lines, ?string $client, ?string $author): array
    {
        return OrderPresenterV1::one($order, $lines, $client, $author);
    }
}
