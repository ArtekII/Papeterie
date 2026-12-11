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
 */
class OrderStatusHistory extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'order_status_history');
    }
}
