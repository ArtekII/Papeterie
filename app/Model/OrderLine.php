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
 * @property string|null $product_name Only filled by forOrder()
 *
 * Query parts declared here so static analysis follows the chained calls:
 * @method self select(string $fields)
 * @method self order(string $fields)
 */
class OrderLine extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'order_lines');
    }

    /**
     * Lines of one order in entry order, with the product name (one query,
     * instead of one product lookup per line).
     *
     * @return list<self>
     */
    public function forOrder(int $orderId): array
    {
        $this->select('order_lines.*, products.name AS product_name');
        $this->join('products', 'products.id = order_lines.product_id');
        /** @var list<self> $lines */
        $lines = $this->order('order_lines.id')->eq('order_id', $orderId)->findAll();
        return $lines;
    }
}
