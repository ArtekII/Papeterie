<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int $id
 * @property string $action
 * @property int|null $user_id
 * @property string $entity_type
 * @property int|null $entity_id
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string $created_at
 */
class AuditLog extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'audit_logs');
    }
}
