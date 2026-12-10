<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int         $id
 * @property int         $category_id
 * @property string      $name
 * @property string|null $description
 * @property int|float|string $price NUMERIC column (driver decides the PHP type)
 * @property int         $stock
 * @property string|null $created_at
 * @property string|null $updated_at
 * @property string|null $deleted_at
 */
class Product extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'products', ['timestamps' => true]);
    }

    public function activeById(int $id): ?self
    {
        $this->isNull('deleted_at')->find($id);
        return $this->isHydrated() ? $this : null;
    }
}
