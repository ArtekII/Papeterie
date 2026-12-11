<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password_hash
 * @property string|null $deleted_at
 * @property string $role
 * @method self select(string $fields)
 * @method self order(string $fields)
 */
class User extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'users');
    }

    public function activeByEmail(string $email): ?self
    {
        $this->eq('email', $email)->find();
        return $this->isHydrated() && $this->deleted_at === null ? $this : null;
    }

    public function activeById(int $id): ?self
    {
        $this->find($id);
        return $this->isHydrated() && $this->deleted_at === null ? $this : null;
    }

    public function emailExists(string $email): bool
    {
        return $this->eq('email', $email)->find()->isHydrated();
    }
}
