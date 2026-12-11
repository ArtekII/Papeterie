<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\User;
use DomainException;
use flight\database\SimplePdo;
use Throwable;

class AdminJournal
{
    /** @var SimplePdo */
    private $db;
    /** @var AuditLogger */
    private $audit;

    public function __construct(SimplePdo $db, AuditLogger $audit)
    {
        $this->db = $db;
        $this->audit = $audit;
    }

    public function authorize(int $actorId): void
    {
        $user = (new User($this->db))->activeById($actorId);
        if ($user === null || $user->role !== 'admin' || $user->email_verified_at === null) {
            throw new DomainException('Accès interdit.', 403);
        }
    }

    /** @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listing(int $actorId, array $query): array
    {
        $this->authorize($actorId);
        $action = is_string($query['action'] ?? null) && isset(AuditLogger::ACTIONS[$query['action']]) ? $query['action'] : '';
        $user = filter_var($query['user_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $dateFrom = $this->date($query['date_from'] ?? null);
        $dateTo = $this->date($query['date_to'] ?? null);
        $where = ['1 = 1'];
        $params = [];
        if ($action !== '') { $where[] = 'a.action = ?'; $params[] = $action; }
        if ($user !== false) { $where[] = 'a.user_id = ?'; $params[] = $user; }
        if ($dateFrom !== '') { $where[] = 'a.created_at >= ?'; $params[] = $dateFrom . ' 00:00:00'; }
        if ($dateTo !== '') { $where[] = 'a.created_at <= ?'; $params[] = $dateTo . ' 23:59:59'; }
        $filter = implode(' AND ', $where);
        $total = (int) $this->db->fetchField('SELECT COUNT(*) FROM audit_logs a WHERE ' . $filter, $params);
        $pages = max(1, (int) ceil($total / 25));
        $rawPage = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = min($pages, $rawPage === false ? 1 : $rawPage);
        $rows = $this->db->runQuery('SELECT a.*, u.name AS user_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE '
            . $filter . ' ORDER BY a.created_at DESC, a.id DESC LIMIT 25 OFFSET ' . (($page - 1) * 25), $params)->fetchAll(\PDO::FETCH_ASSOC);
        return [
            'records' => $rows, 'total' => $total, 'page' => $page, 'total_pages' => $pages,
            'action' => $action, 'user_id' => $user === false ? '' : (string) $user,
            'date_from' => $dateFrom, 'date_to' => $dateTo, 'actions' => AuditLogger::ACTIONS,
            'users' => $this->db->runQuery("SELECT ids.id, COALESCE(u.name, 'Utilisateur supprimé') AS name FROM (SELECT id FROM users UNION SELECT user_id AS id FROM audit_logs WHERE user_id IS NOT NULL) ids LEFT JOIN users u ON u.id = ids.id ORDER BY name, ids.id")->fetchAll(\PDO::FETCH_ASSOC),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function users(int $actorId): array
    {
        $this->authorize($actorId);
        return $this->db->runQuery('SELECT id, name, role FROM users WHERE deleted_at IS NULL ORDER BY name, id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function changeRole(int $actorId, int $accountId, string $role): void
    {
        $this->authorize($actorId);
        if (!in_array($role, ['user', 'manager', 'admin'], true)) throw new DomainException('Rôle invalide.', 422);
        $this->db->beginTransaction();
        try {
            $this->db->runQuery('UPDATE users SET id = id WHERE role = ? AND deleted_at IS NULL', ['admin']);
            $this->authorize($actorId);
            $target = (new User($this->db))->activeById($accountId);
            if ($target === null) throw new DomainException('Utilisateur introuvable.', 404);
            if ($target->role === $role) { $this->db->commit(); return; }
            if ($target->role === 'admin' && $role !== 'admin'
                && (new User($this->db))->eq('role', 'admin')->isNull('deleted_at')->count() <= 1) {
                throw new DomainException('Le dernier administrateur actif doit être conservé.', 409);
            }
            $from = $target->role;
            $target->copyFrom(['role' => $role])->save();
            $this->audit->roleChanged($actorId, $accountId, $from, $role);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    /** @param mixed $value */
    private function date($value): string
    {
        if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) return '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value ? $value : '';
    }
}
