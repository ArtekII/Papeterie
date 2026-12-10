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
 */
class Order extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'orders');
    }
}
