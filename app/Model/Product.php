<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int $id
 * @property string $name
 * @property string $price
 * @property int $stock
 * @property string|null $deleted_at
 */
class Product extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'products');
    }
}
