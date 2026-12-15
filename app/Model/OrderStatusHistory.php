<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int $id
 * @property int $order_id
 * @property string|null $old_status
 * @property string $new_status
 * @property int $user_id
 * @property string $created_at
 * @property string|null $user_name Only filled by forOrder()
 *
 * @method self select(string $fields)
 * @method self order(string $fields)
 */
class OrderStatusHistory extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'order_status_history');
    }

    /** @return list<array<string, mixed>> */
    public function forOrder(int $orderId): array
    {
        $this->select('order_status_history.*, users.name AS user_name');
        $this->join('users', 'users.id = order_status_history.user_id');
        $this->eq('order_id', $orderId);
        $this->order('order_status_history.created_at ASC, order_status_history.id ASC');
        /** @var list<self> $rows */
        $rows = $this->findAll();

        $history = [];
        foreach ($rows as $row) {
            $data = $row->toArray();
            $history[] = [
                'id' => (int) $data['id'],
                'order_id' => (int) $data['order_id'],
                'old_status' => isset($data['old_status']) ? (string) $data['old_status'] : null,
                'new_status' => (string) $data['new_status'],
                'user_id' => isset($data['user_id']) ? (int) $data['user_id'] : null,
                'created_at' => (string) $data['created_at'],
                'user_name' => isset($data['user_name']) ? (string) $data['user_name'] : null,
            ];
        }
        return $history;
    }
}
