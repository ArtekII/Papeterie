<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property string|null $updated_at
 * @property int $id
 * @property int $client_id
 * @property int $user_id
 * @property string $status
 * @property string $total
 * @property string $ordered_at
 * @property string|null $deleted_at
 * @property string|null $client_name Only filled by activePage()
 * @property string|null $author_name Only filled by activePage()
 * @property int|null    $line_count  Only filled by activePage()
 *
 * Query parts declared here so static analysis follows the chained calls:
 * @method self select(string $fields)
 * @method self order(string $fields)
 */
class Order extends ActiveRecord
{
    /** @var SimplePdo */
    private $db;

    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'orders');
        $this->db = $db;
    }

    public function activeById(int $id): ?self
    {
        $this->isNull('deleted_at')->find($id);
        return $this->isHydrated() ? $this : null;
    }

    public function countActive(): int
    {
        return $this->isNull('deleted_at')->count();
    }

    /**
     * One page of active orders, newest first, with the client name, the
     * author name and the number of lines.
     *
     * @return list<self>
     */
    public function activePage(int $limit, int $offset): array
    {
        $this->select('orders.id, orders.ordered_at, orders.status, orders.total, '
            . 'clients.name AS client_name, users.name AS author_name, '
            . '(SELECT COUNT(*) FROM order_lines l WHERE l.order_id = orders.id) AS line_count');
        $this->join('clients', 'clients.id = orders.client_id');
        $this->join('users', 'users.id = orders.user_id');
        /** @var list<self> $orders */
        $orders = $this->order('orders.ordered_at DESC, orders.id DESC')
            ->isNull('deleted_at')
            ->limit($limit)
            ->offset($offset)
            ->findAll();
        return $orders;
    }

    /**
     * Active orders placed in the given date range, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function activeBetween(string $from, string $to): array
    {
        /** @var list<array<string, mixed>> $orders */
        $orders = $this->db->fetchAll(
            'SELECT orders.id, orders.ordered_at, orders.status, orders.total, '
            . 'clients.name AS client_name, users.name AS author_name, '
            . '(SELECT COUNT(*) FROM order_lines l WHERE l.order_id = orders.id) AS line_count '
            . 'FROM orders '
            . 'JOIN clients ON clients.id = orders.client_id '
            . 'JOIN users ON users.id = orders.user_id '
            . 'WHERE orders.deleted_at IS NULL AND date(orders.ordered_at) BETWEEN ? AND ? '
            . 'ORDER BY orders.ordered_at DESC, orders.id DESC',
            [$from, $to]
        );
        return $orders;
    }

    public function revenueBetween(string $from, string $to): string
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->fetchAll(
            'SELECT COALESCE(SUM(total), 0) AS revenue '
            . 'FROM orders '
            . 'WHERE deleted_at IS NULL AND date(orders.ordered_at) BETWEEN ? AND ? AND status IN (?, ?)',
            [$from, $to, 'validated', 'delivered']
        );
        $value = $rows[0]['revenue'] ?? '0';
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return $value;
        }

        return '0';
    }

    /**
     * @return list<array{day:string,revenue:string,orders_count:int}>
     */
    public function dailyStatsBetween(string $from, string $to): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->fetchAll(
            'SELECT date(ordered_at) AS day, '
            . "COALESCE(SUM(CASE WHEN status IN ('validated', 'delivered') THEN total ELSE 0 END), 0) AS revenue, "
            . 'COUNT(*) AS orders_count '
            . 'FROM orders '
            . 'WHERE deleted_at IS NULL AND date(ordered_at) BETWEEN ? AND ? '
            . 'GROUP BY date(ordered_at) '
            . 'ORDER BY day ASC',
            [$from, $to]
        );

        $stats = [];
        foreach ($rows as $row) {
            $day = $row['day'] ?? '';
            $revenue = $row['revenue'] ?? '0';
            $count = $row['orders_count'] ?? 0;
            $stats[] = [
                'day' => is_string($day) ? $day : '',
                'revenue' => is_string($revenue) ? $revenue : (is_numeric($revenue) ? (string) $revenue : '0'),
                'orders_count' => is_numeric($count) ? (int) $count : 0,
            ];
        }

        return $stats;
    }

    public function countPending(): int
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->fetchAll(
            'SELECT COUNT(*) AS total_count FROM orders WHERE deleted_at IS NULL AND status IN (?, ?)',
            ['draft', 'validated']
        );
        $value = $rows[0]['total_count'] ?? 0;
        return is_numeric($value) ? (int) $value : 0;
    }
}
