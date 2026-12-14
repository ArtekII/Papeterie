<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\Order;
use flight\database\SimplePdo;
use PDO;

class Dashboard
{
    /** @var SimplePdo */
    private $db;

    public function __construct(SimplePdo $db)
    {
        $this->db = $db;
    }

    /** @return list<array<string, mixed>> */
    public function recentOrders(string $from, string $to): array
    {
        return array_map(static function (Order $order): array { return $order->toArray(); },
            (new Order($this->db))->activePage(10, 0, null, $from, $to));
    }

    public function countOrders(string $from, string $to): int
    {
        return (new Order($this->db))->countActive(null, $from, $to);
    }

    /**
     * Number of active products whose stock is at or below the threshold.
     * The comparison runs in SQL so the database does the filtering.
     */
    public function lowStockCount(int $threshold): int
    {
        return (int) $this->db->fetchField(
            'SELECT COUNT(*) FROM products WHERE deleted_at IS NULL AND stock <= ?',
            [$threshold]
        );
    }

    /**
     * Number of active validated orders placed on or before the cutoff date.
     * Reuses the order list filter so the alert matches the linked list.
     */
    public function lateOrderCount(string $cutoffDate): int
    {
        return (new Order($this->db))->countActive('validated', null, $cutoffDate);
    }

    /** @return array{revenue: string, pending: int} */
    public function indicators(string $from, string $to): array
    {
        $revenue = $this->db->fetchField(
            "SELECT COALESCE(SUM(total), 0) FROM orders WHERE deleted_at IS NULL
             AND ordered_at >= ? AND ordered_at <= ? AND status IN ('validated', 'delivered')",
            [$from . ' 00:00:00', $to . ' 23:59:59']
        );
        $pending = $this->db->fetchField("SELECT COUNT(*) FROM orders WHERE deleted_at IS NULL AND status IN ('draft', 'validated')");
        return ['revenue' => (string) $revenue, 'pending' => (int) $pending];
    }

    /** @return list<array{day: string, revenue: string, orders_count: int}> */
    public function dailyStats(string $from, string $to): array
    {
        $rows = $this->db->runQuery(
            "SELECT date(ordered_at) AS day,
             COALESCE(SUM(CASE WHEN status IN ('validated', 'delivered') THEN total ELSE 0 END), 0) AS revenue,
             COUNT(*) AS orders_count FROM orders
             WHERE deleted_at IS NULL AND ordered_at >= ? AND ordered_at <= ?
             GROUP BY date(ordered_at) ORDER BY day ASC",
            [$from . ' 00:00:00', $to . ' 23:59:59']
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            return ['day' => (string) $row['day'], 'revenue' => (string) $row['revenue'], 'orders_count' => (int) $row['orders_count']];
        }, $rows);
    }
}
