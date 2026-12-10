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
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'orders');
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
}
