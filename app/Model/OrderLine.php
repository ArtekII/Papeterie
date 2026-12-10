<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property string|null $updated_at
 * @property int $id
 * @property int $order_id
 * @property int $product_id
 * @property int $quantity
 * @property string $unit_price
 * @property string $line_total
 */
class OrderLine extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'order_lines');
    }
}
