<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Model\OrderStatusHistory;
use flight\database\SimplePdo;
use PDO;
use PHPUnit\Framework\TestCase;

class OrderStatusHistoryTest extends TestCase
{
    /** @var SimplePdo */
    private $db;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = file_get_contents(__DIR__ . '/../../schema.sql');
        self::assertIsString($schema);
        $this->db->exec($schema);
        $this->db->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES
            (1, 'Hery', 'hery@example.com', 'x', 'manager'),
            (2, 'Vendeur', 'user@example.com', 'x', 'user'),
            (3, 'Ancien', 'ancien@example.com', 'x', 'user')");
        $this->db->exec("UPDATE users SET deleted_at = '2026-01-01 00:00:00' WHERE id = 3");
        $this->db->exec("INSERT INTO clients (id, name) VALUES (1, 'Rasoa')");
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (1, 1, 1, 'draft', 100, '2026-12-01 09:00:00'),
            (2, 1, 1, 'draft', 100, '2026-12-01 09:00:00')");
        $this->db->exec("INSERT INTO order_status_history (order_id, old_status, new_status, user_id, created_at) VALUES
            (1, 'draft', 'validated', 2, '2026-12-11 10:00:00'),
            (1, 'validated', 'delivered', 1, '2026-12-11 11:00:00'),
            (1, 'delivered', 'cancelled', 3, '2026-12-11 09:00:00'),
            (2, null, 'draft', 1, '2026-12-10 09:00:00')");
    }

    public function testForOrderReturnsOnlyThatOrderInChronologicalOrder(): void
    {
        $history = (new OrderStatusHistory($this->db))->forOrder(1);

        self::assertCount(3, $history);
        self::assertSame([1, 1, 1], array_column($history, 'order_id'));
        self::assertSame(
            ['2026-12-11 09:00:00', '2026-12-11 10:00:00', '2026-12-11 11:00:00'],
            array_column($history, 'created_at')
        );
        self::assertSame(['Ancien', 'Vendeur', 'Hery'], array_column($history, 'user_name'));
        self::assertSame(['cancelled', 'validated', 'delivered'], array_column($history, 'new_status'));
        self::assertSame(['delivered', 'draft', 'validated'], array_column($history, 'old_status'));
    }

    public function testForOrderReturnsAnEmptyListWhenThereIsNoHistory(): void
    {
        self::assertSame([], (new OrderStatusHistory($this->db))->forOrder(999));
    }
}
