<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Controller\Api\ApiResponder;
use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\User;
use flight\database\SimplePdo;

class OrderControllerV1
{
    private const PER_PAGE = 20;

    /** @var SimplePdo */
    private $db;
    /** @var ApiResponder */
    private $responder;

    public function __construct(SimplePdo $db, ApiResponder $responder)
    {
        $this->db = $db;
        $this->responder = $responder;
    }

    public function index(): void
    {
        $orders = (new Order($this->db))->activePage(self::PER_PAGE, 0);
        $this->responder->ok(OrderPresenterV1::many($orders));
    }

    public function show(string $id): void
    {
        $orderId = (int) $id;
        $order = $orderId > 0 ? (new Order($this->db))->activeById($orderId) : null;
        if ($order === null) {
            $this->responder->error('Commande introuvable', 404);
            return;
        }

        $client = (new Client($this->db))->activeById((int) $order->client_id);
        $author = (new User($this->db))->activeById((int) $order->user_id);
        $lines = (new OrderLine($this->db))->forOrder($orderId);

        $this->responder->ok(OrderPresenterV1::one(
            $order,
            $lines,
            $client !== null ? (string) $client->name : null,
            $author !== null ? (string) $author->name : null
        ));
    }
}
