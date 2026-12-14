<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int              $id
 * @property int              $category_id
 * @property string           $name
 * @property string|null      $description
 * @property int|float|string $price         NUMERIC column (the driver decides the PHP type)
 * @property int              $stock
 * @property string|null      $created_at
 * @property string|null      $updated_at
 * @property string|null      $deleted_at
 * @property string|null      $category_name Only filled by the *WithCategory methods
 *
 * Query parts declared here so static analysis follows the chained calls:
 * @method self select(string $fields)
 * @method self order(string $fields)
 */
class Product extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'products', ['timestamps' => true]);
    }

    public const SORT_COLUMNS = [
        'id' => 'products.id',
        'name' => 'LOWER(products.name)',
        'category' => 'LOWER(categories.name)',
        'price' => 'products.price',
        'stock' => 'products.stock',
    ];

    public function activeById(int $id): ?self
    {
        $this->isNull('deleted_at')->find($id);
        return $this->isHydrated() ? $this : null;
    }

    private function filterActive(string $search, ?int $categoryId, ?int $stockMax = null): self
    {
        $this->isNull('deleted_at');

        if ($categoryId !== null) {
            $this->eq('category_id', $categoryId);
        }

        if ($stockMax !== null) {
            $this->le('stock', $stockMax);
        }

        if ($search !== '') {
            $pattern = '%' . $search . '%';

            $this->startWrap()
                ->like('name', $pattern)
                ->like('description', $pattern)
                ->endWrap('OR');
        }

        return $this;
    }

    /** Same as activeById(), with the category name for display. */
    public function activeByIdWithCategory(int $id): ?self
    {
        $this->withCategory()->isNull('deleted_at')->find($id);
        return $this->isHydrated() ? $this : null;
    }

    /** Any product, deleted or not: an existing order line may still use it. */
    public function byIdIncludingDeleted(int $id): ?self
    {
        $this->find($id);
        return $this->isHydrated() ? $this : null;
    }

    /** @return list<self> Active products sorted by name, for select lists. */
    public function activeList(): array
    {
        /** @var list<self> $products */
        $products = $this->order('LOWER(products.name), products.id')->isNull('deleted_at')->findAll();
        return $products;
    }

    public function countActive(string $search = '', ?int $categoryId = null, ?int $stockMax = null): int
    {
        return $this->filterActive($search, $categoryId, $stockMax)->count();
    }

    /**
     * One page of active products, newest first, with their category name.
     *
     * @return list<self>
     */
    public function activePage(int $limit, int $offset, string $search = '', ?int $categoryId = null, string $sort = 'id', string $direction = 'desc', ?int $stockMax = null): array {
        $column = self::SORT_COLUMNS[$sort] ?? self::SORT_COLUMNS['id'];
        $sqlDirection = $direction === 'asc' ? 'ASC' : 'DESC';
        
        $order = $column . ' ' . $sqlDirection;
        
        /** @var list<self> $products */
        $products = $this->withCategory()
            ->filterActive($search, $categoryId, $stockMax)
            ->order($order)
            ->limit($limit)
            ->offset($offset)
            ->findAll();

        return $products;
    }

    private function withCategory(): self
    {
        $this->select('products.*, categories.name AS category_name');
        $this->join('categories', 'categories.id = products.category_id');
        return $this;
    }
}
