<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * @property int         $id
 * @property string      $name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $created_at
 * @property string|null $updated_at
 * @property string|null $deleted_at
 */
class Client extends ActiveRecord
{
    /**
     * @param mixed $databaseConnection
     */
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'clients');
    }
}
