<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\User;
use flight\database\SimplePdo;
use flight\Engine;

class OrderControllerV1
{
    private const PER_PAGE = 20;

    /** @var Engine */
    private $app;
    /** @var SimplePdo */
    private $db;

    public function __construct(Engine $app, SimplePdo $db)
    {
        $this->app = $app;
        $this->db = $db;
    }

    public function index(): void
    {
        $orders = (new Order($this->db))->activePage(self::PER_PAGE, 0);
        $this->app->json(OrderPresenterV1::many($orders), 200);
    }

    public function show(string $id): void
    {
        $orderId = (int) $id;
        $order = $orderId > 0 ? (new Order($this->db))->activeById($orderId) : null;
        if ($order === null) {
            $this->app->json(['erreur' => 'Commande introuvable'], 404);
            return;
        }

        $client = (new Client($this->db))->activeById((int) $order->client_id);
        $author = (new User($this->db))->activeById((int) $order->user_id);
        $lines = (new OrderLine($this->db))->forOrder($orderId);

        $this->app->json(OrderPresenterV1::one(
            $order,
            $lines,
            $client !== null ? (string) $client->name : null,
            $author !== null ? (string) $author->name : null
        ), 200);
    }
}
