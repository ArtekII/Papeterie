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

    public const SORT_COLUMNS = [
    'id' => 'orders.id',
    'ordered_at' => 'orders.ordered_at',
    'client_name' => 'LOWER(clients.name)',
    'author_name' => 'LOWER(users.name)',
    'status' => 'orders.status',
    'line_count' => 'line_count',
    'total' => 'orders.total',
];

    private function filterActive(
        ?string $status, 
        ?string $dateFrom, 
        ?string $dateTo, 
        string $search): self
    {
        if ($search !== '') {
        $pattern = '%' . $search . '%';

        $idPattern = (string) $this->filterParam($pattern);
        $clientPattern = (string) $this->filterParam($pattern);

        $this->where(
            '(orders.id LIKE ' . $idPattern
            . ' OR EXISTS ('
            . 'SELECT 1 FROM clients c '
            . 'WHERE c.id = orders.client_id '
            . 'AND c.name LIKE ' . $clientPattern
            . '))'
        );
    }

        $this->isNull('deleted_at');

        if ($status !== null) {
            $this->eq('status', $status);
        }

        if ($dateFrom !== null) {
            $this->ge('ordered_at', $dateFrom . ' 00:00:00');
        }

        if ($dateTo !== null) {
            $this->le('ordered_at', $dateTo . ' 23:59:59');
        }

        return $this;
    }

    public function activeById(int $id): ?self
    {
        $this->isNull('deleted_at')->find($id);
        return $this->isHydrated() ? $this : null;
    }

    public function countActive(
        ?string $status = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        string $search = ''
    ): int {
        return $this->filterActive(
            $status,
            $dateFrom,
            $dateTo,
            $search
        )->count();
    }

    /**
     * One page of active orders, newest first, with the client name, the
     * author name and the number of lines.
     *
     * @return list<self>
     */
public function activePage(
    int $limit, 
    int $offset, 
    ?string $status = null, 
    ?string $dateFrom = null, ?string $dateTo = null, 
    string $search = '',
    string $sort = 'ordered_at',
    string $direction = 'desc'): array {

    $column = self::SORT_COLUMNS[$sort]
    ?? self::SORT_COLUMNS['ordered_at'];

    $sqlDirection = $direction === 'asc' ? 'ASC' : 'DESC';
    $order = $column . ' ' . $sqlDirection;

    if ($column !== 'orders.id') {
        $order .= ', orders.id DESC';
    }
        $this->select('orders.id, orders.ordered_at, orders.status, orders.total, '
            . 'clients.name AS client_name, users.name AS author_name, '
            . '(SELECT COUNT(*) FROM order_lines l WHERE l.order_id = orders.id) AS line_count');
        $this->join('clients', 'clients.id = orders.client_id');
        $this->join('users', 'users.id = orders.user_id');
        /** @var list<self> $orders */
        $orders = $this->order($order)
            ->filterActive($status, $dateFrom, $dateTo, $search)
            ->limit($limit)
            ->offset($offset)
            ->findAll();
        return $orders;
    }

}
