<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int         $id
 * @property string      $name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $created_at
 * @property string|null $updated_at
 * @property string|null $deleted_at
 * @property int|null    $order_count Only filled by activePage()
 *
 * Query parts declared here so static analysis follows the chained calls:
 * @method self select(string $fields)
 * @method self order(string $fields)
 */
class Client extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'clients', ['timestamps' => true]);
    }

    public const SORT_COLUMNS = [
        'name' => 'LOWER(clients.name)',
        'email' => 'LOWER(clients.email)',
        'phone' => 'clients.phone',
        'order_count' => 'order_count',
    ];

    private function filterActive(string $search): self
    {
        $this->isNull('deleted_at');

        if ($search !== '') {
            $pattern = '%' . $search . '%';

            $this->startWrap()
                ->like('name', $pattern)
                ->like('email', $pattern)
                ->like('phone', $pattern)
                ->endWrap('OR');
        }

        return $this;
    }

    /** A client that has not been deleted, or null. */
    public function activeById(int $id): ?self
    {
        $this->isNull('deleted_at')->find($id);
        return $this->isHydrated() ? $this : null;
    }

    /** Any client, deleted or not: past orders still show who they were for. */
    public function byIdIncludingDeleted(int $id): ?self
    {
        $this->find($id);
        return $this->isHydrated() ? $this : null;
    }

    /** @return list<self> Active clients sorted by name, for select lists. */
    public function activeList(): array
    {
        /** @var list<self> $clients */
        $clients = $this->order('LOWER(clients.name), clients.id')->isNull('deleted_at')->findAll();
        return $clients;
    }

    public function countActive(string $search): int
    {
        return $this->filterActive($search)->count();
    }

    /**
     * One page of active clients sorted by name (A to Z), each with its number of orders.
     *
     * @return list<self>
     */
    /**
 * One page of matching active clients, with their number of orders.
 *
 * @return list<self>
 */
public function activePage(
    int $limit,
    int $offset,
    string $search = '',
    string $sort = 'name',
    string $direction = 'asc'
): array {
    $column = self::SORT_COLUMNS[$sort] ?? self::SORT_COLUMNS['name'];
    $sqlDirection = $direction === 'desc' ? 'DESC' : 'ASC';

    $order = $column . ' ' . $sqlDirection . ', clients.id ASC';

    /** @var list<self> $clients */
        $clients = $this->filterActive($search)
            ->select(
                'clients.*, (SELECT COUNT(*) FROM orders o '
                . 'WHERE o.client_id = clients.id '
                . 'AND o.deleted_at IS NULL) AS order_count'
            )
            ->order($order)
            ->limit($limit)
            ->offset($offset)
            ->findAll();

        return $clients;
    }

    /** True when another active client already uses this e-mail address. */
    public function emailTaken(string $email, int $exceptId = 0): bool
    {
        return $this->eq('email', $email)->isNull('deleted_at')->ne('id', $exceptId)->exists();
    }

    /** Soft delete: the row stays so past orders keep their client. */
    public function softDelete(): void
    {
        $this->deleted_at = date('Y-m-d H:i:s');
        $this->save();
    }
}
