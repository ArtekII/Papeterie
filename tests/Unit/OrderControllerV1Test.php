<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\Api\ApiResponder;
use App\Controller\Api\V1\OrderControllerV1;
use flight\database\SimplePdo;
use flight\Engine;
use PDO;
use PHPUnit\Framework\TestCase;

class OrderControllerV1Test extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var Engine */
    private $app;
    /** @var mixed */
    private $payload;
    /** @var int|null */
    private $status;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = file_get_contents(__DIR__ . '/../../schema.sql');
        self::assertIsString($schema);
        $this->db->exec($schema);
        $this->db->exec("INSERT INTO users (name, email, password_hash, role) VALUES
            ('Hery', 'hery@example.com', 'x', 'manager'), ('Vendeur', 'user@example.com', 'x', 'user')");
        $this->db->exec("INSERT INTO categories (name) VALUES ('Cahiers')");
        $this->db->exec("INSERT INTO clients (name, email) VALUES ('Rasoa', 'rasoa@mail.mg'), ('Andry', NULL), ('Ancien', NULL)");
        $this->db->exec("UPDATE clients SET deleted_at = '2026-01-01 00:00:00' WHERE name = 'Ancien'");
        $this->db->exec("INSERT INTO products (category_id, name, price, stock) VALUES
            (1, 'Stylo', 300, 10), (1, 'Cahier', 500, 10)");
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (1, 1, 2, 'draft', 1100, '2026-12-01 09:00:00'),
            (2, 3, 1, 'validated', 300, '2026-12-02 09:00:00'),
            (3, 2, 1, 'draft', 0, '2026-12-03 09:00:00')");
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-04 00:00:00' WHERE id = 3");
        $this->db->exec("INSERT INTO order_lines (order_id, product_id, quantity, unit_price, line_total) VALUES
            (1, 2, 2, 400, 800), (1, 1, 1, 300, 300), (2, 1, 1, 300, 300)");

        $this->payload = null;
        $this->status = null;
        $this->app = new Engine();
        $this->app->map('json', function ($payload, int $status = 200): void {
            $this->payload = $payload;
            $this->status = $status;
        });
    }

    private function controller(): OrderControllerV1
    {
        return new OrderControllerV1($this->db, new ApiResponder($this->app));
    }

    public function testIndexReturnsActiveOrdersWithV1Fields(): void
    {
        $this->controller()->index();

        self::assertSame(200, $this->status);
        self::assertIsArray($this->payload);
        $orders = $this->payload;
        self::assertSame([2, 1], array_map(static function (array $order): int {
            return (int) $order['id'];
        }, $orders));
        self::assertSame(['id', 'client', 'auteur', 'date_cmd', 'statut', 'lignes', 'montant'], array_keys($orders[0]));
        self::assertSame('Ancien', $orders[0]['client']);
        self::assertSame('Hery', $orders[0]['auteur']);
        self::assertSame('2026-12-02 09:00:00', $orders[0]['date_cmd']);
        self::assertSame('validated', $orders[0]['statut']);
        self::assertSame(300, $orders[0]['montant']);
        self::assertSame(1100, $orders[1]['montant']);
    }

    public function testIndexReturnsEmptyJsonArrayWhenNoActiveOrder(): void
    {
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-05 00:00:00'");

        $this->controller()->index();

        self::assertSame(200, $this->status);
        self::assertSame([], $this->payload);
    }

    public function testShowReturnsOneOrderWithItsLines(): void
    {
        $this->controller()->show('1');

        self::assertSame(200, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame(1, $this->payload['id']);
        self::assertSame('Rasoa', $this->payload['client']);
        self::assertSame('Vendeur', $this->payload['auteur']);
        self::assertSame(2, count($this->payload['lignes']));
        self::assertSame('Cahier', $this->payload['lignes'][0]['produit']);
        self::assertSame(2, $this->payload['lignes'][0]['quantite']);
        self::assertSame(1100, $this->payload['montant']);
    }

    public function testShowReturnsJson404ForMissingOrder(): void
    {
        $this->controller()->show('999');

        self::assertSame(404, $this->status);
        self::assertSame(['erreur' => 'Commande introuvable'], $this->payload);
    }
}
