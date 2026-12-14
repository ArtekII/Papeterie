<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\AuditLog;
use flight\database\SimplePdo;

class AuditLogger
{
    public const ACTIONS = [
        'login_failed' => 'Connexion échouée',
        'soft_delete' => 'Suppression logique',
        'permanent_delete' => 'Suppression définitive',
        'role_changed' => 'Changement de rôle',
        'restore' => 'Restauration',
    ];
    /** @var SimplePdo */
    private $db;

    public function __construct(SimplePdo $db)
    {
        $this->db = $db;
    }

    public function loginFailed(?int $accountId): void
    {
        $this->write('login_failed', $accountId, 'users', $accountId);
    }

    public function deleted(int $actorId, string $type, int $id, bool $permanent): void
    {
        if (!isset(ArchiveManager::TYPES[$type]) && $type !== 'order_lines') throw new \InvalidArgumentException('Type inconnu.');
        $this->write($permanent ? 'permanent_delete' : 'soft_delete', $actorId, $type, $id);
    }

    public function roleChanged(int $actorId, int $accountId, string $from, string $to): void
    {
        if (!in_array($from, ['user', 'manager', 'admin'], true) || !in_array($to, ['user', 'manager', 'admin'], true)) {
            throw new \InvalidArgumentException('Rôle inconnu.');
        }
        $this->write('role_changed', $actorId, 'users', $accountId, $from, $to);
    }

    public function restored(int $actorId, string $type, int $id): void
    {
        if (!isset(ArchiveManager::TYPES[$type])) {
            throw new \InvalidArgumentException('Type inconnu.');
        }

        $this->write('restore', $actorId, $type, $id);
    }

    private function write(string $action, ?int $actorId, string $type, ?int $id, ?string $from = null, ?string $to = null): void
    {
        // Only typed identifiers and allowlisted roles; never request data or free-form metadata.
        (new AuditLog($this->db))->copyFrom([
            'action' => $action,
            'user_id' => $actorId,
            'entity_type' => $type,
            'entity_id' => $id,
            'old_value' => $from,
            'new_value' => $to,
            'created_at' => date('Y-m-d H:i:s'),
        ])->insert();
    }
}
