<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int         $id
 * @property string      $name
 * @property string|null $description
 * @property string|null $created_at
 * @property string|null $updated_at
 * @property string|null $deleted_at
 *
 * Query parts declared here so static analysis follows the chained calls:
 * @method self select(string $fields)
 * @method self order(string $fields)
 * @method self select(string $fields)
 */
class Category extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'categories', ['timestamps' => true]);
    }

    /** @return list<self> Active categories sorted by name. */
    public function activeList(): array
    {
        /** @var list<self> $categories */
        $categories = $this->order('name')->isNull('deleted_at')->findAll();
        return $categories;
    }

    public function activeExists(int $id): bool
    {
        return $this->eq('id', $id)->isNull('deleted_at')->exists();
    }
}
