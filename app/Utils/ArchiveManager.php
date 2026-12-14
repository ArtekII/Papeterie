<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\Category;
use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\OrderStatusHistory;
use App\Model\Product;
use App\Model\User;
use DomainException;
use flight\ActiveRecord;
use flight\database\SimplePdo;
use PDOException;
use Throwable;

final class ArchiveManager
{
    public const TYPES = [
        'clients' => ['label' => 'Clients', 'permission' => 'clients.delete'],
        'products' => ['label' => 'Produits', 'permission' => 'products.delete'],
        'categories' => ['label' => 'Catégories', 'permission' => 'categories.manage'],
        'orders' => ['label' => 'Commandes', 'permission' => 'orders.delete'],
        'users' => ['label' => 'Utilisateurs', 'permission' => 'users.manage'],
    ];
    private const PER_PAGE = 25;

    /** @var SimplePdo */
    private $db;
    /** @var Permissions */
    private $permissions;
    /** @var AuditLogger */
    private $audit;

    public function __construct(SimplePdo $db, Permissions $permissions, AuditLogger $audit)
    {
        $this->db = $db;
        $this->permissions = $permissions;
        $this->audit = $audit;
    }

    /** @return array<string, string> */
    public function typesFor(int $actorId): array
    {
        $actor = $this->actor($actorId);
        $types = [];
        foreach (self::TYPES as $type => $definition) {
            if ($this->permissions->allows($actor->role, $definition['permission'])) {
                $types[$type] = $definition['label'];
            }
        }
        return $types;
    }

    /** @return array{records: list<array{id: int, label: string, deleted_at: ?string}>, total: int, page: int, total_pages: int} */
    public function listing(int $actorId, string $type, bool $archived, int $page): array
    {
        $this->authorize($actorId, $type, false);
        $total = $this->filtered($type, $archived)->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($page, $pages));
        // Never fetch password hashes or other unnecessary user data for this page.
        $fields = $type === 'orders' ? 'id, ordered_at, status, deleted_at' : 'id, name, deleted_at';
        $records = $this->filtered($type, $archived)->select($fields)
            ->order('id DESC')->limit(self::PER_PAGE)->offset(($page - 1) * self::PER_PAGE)->findAll();
        $rows = [];
        foreach ($records as $record) {
            $rows[] = $this->summary($type, $record);
        }
        return ['records' => $rows, 'total' => $total, 'page' => $page, 'total_pages' => $pages];
    }

    /** @return array{id: int, label: string, deleted_at: ?string, blocked_reason: string} */
    public function describe(int $actorId, string $type, int $id, bool $permanent): array
    {
        $this->authorize($actorId, $type, $permanent);
        $record = $this->record($type, $id, $permanent);
        return $this->summary($type, $record) + [
            'blocked_reason' => $this->blockedReason($actorId, $type, $record, $permanent),
        ];
    }

    public function archive(int $actorId, string $type, int $id): void
    {
        $this->change($actorId, $type, $id, false);
    }

    public function purge(int $actorId, string $type, int $id): void
    {
        $this->change($actorId, $type, $id, true);
    }



    private function change(int $actorId, string $type, int $id, bool $permanent): void
    {
        $this->authorize($actorId, $type, $permanent);
        $this->db->beginTransaction();
        try {
            if ($type === 'users') {
                // Serialize admin removals before rechecking the actor's current account.
                $this->db->runQuery('UPDATE users SET id = id WHERE role = ? AND deleted_at IS NULL', ['admin']);
            }
            // $type is a fixed table name validated by authorize(), never arbitrary input.
            $this->db->runQuery('UPDATE ' . $type . ' SET id = id WHERE id = ?', [$id]);
            $this->authorize($actorId, $type, $permanent);
            $record = $this->record($type, $id, $permanent);
            $reason = $this->blockedReason($actorId, $type, $record, $permanent);
            if ($reason !== '') {
                throw new DomainException($reason, 409);
            }
            if ($permanent) {
                if ($type === 'orders') {
                    // Explicit child deletion, in the same transaction; the schema has no cascade.
                    (new OrderLine($this->db))->eq('order_id', $id)->deleteAll();
                    (new OrderStatusHistory($this->db))->eq('order_id', $id)->deleteAll();
                }
                $record->delete();
            } else {
                $now = date('Y-m-d H:i:s');
                $record->copyFrom(['deleted_at' => $now, 'updated_at' => $now])->save();
            }
            $this->audit->deleted($actorId, $type, $id, $permanent);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($exception instanceof PDOException && in_array((string) $exception->getCode(), ['23000', '23503'], true)) {
                throw new DomainException('Suppression impossible : cet élément est encore lié à d’autres données.', 409, $exception);
            }
            throw $exception;
        }
    }

    public function restore(int $actorId, string $type, int $id): void
    {
        // Vérifie aussi que $type appartient aux types autorisés.
        $this->authorize($actorId, $type, false);

        $this->db->beginTransaction();

        try {
            $this->db->runQuery(
                'UPDATE ' . $type . ' SET id = id WHERE id = ?',
                [$id]
            );

            $this->authorize($actorId, $type, false);
            $actor = $this->actor($actorId);

            if (!$this->permissions->allows($actor->role, 'archives.restore')) {
                throw new DomainException('Accès interdit.', 403);
            }

            // true sélectionne un élément archivé.
            $record = $this->record($type, $id, true);

            if ($record instanceof Product) {
                $category = (new Category($this->db))
                    ->isNull('deleted_at')
                    ->find($record->category_id);

                if (!$category->isHydrated()) {
                    throw new DomainException(
                        'Restaurez d’abord la catégorie du produit.',
                        409
                    );
                }
            }

            if ($record instanceof Order) {
                $client = (new Client($this->db))
                    ->isNull('deleted_at')
                    ->find($record->client_id);

                if (!$client->isHydrated()) {
                    throw new DomainException(
                        'Restaurez d’abord le client de la commande.',
                        409
                    );
                }

                $author = (new User($this->db))
                    ->isNull('deleted_at')
                    ->find($record->user_id);

                if (!$author->isHydrated()) {
                    throw new DomainException(
                        'Restaurez d’abord le compte auteur de la commande.',
                        409
                    );
                }
            }

            $record->copyFrom([
                'deleted_at' => null,
                'updated_at' => date('Y-m-d H:i:s'),
            ])->save();

            $this->audit->restored($actorId, $type, $id);

            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $exception;
        }
    }

    private function actor(int $id): User
    {
        $actor = (new User($this->db))->activeById($id);
        if ($actor === null || !$this->permissions->allows($actor->role, 'archives.view')) {
            throw new DomainException('Accès interdit.', 403);
        }
        return $actor;
    }

    private function authorize(int $actorId, string $type, bool $permanent): void
    {
        $actor = $this->actor($actorId);
        if (!isset(self::TYPES[$type])) {
            throw new DomainException('Type de données introuvable.', 404);
        }
        if (
            !$this->permissions->allows($actor->role, self::TYPES[$type]['permission'])
            || ($permanent && !$this->permissions->allows($actor->role, 'archives.purge'))
        ) {
            throw new DomainException('Accès interdit.', 403);
        }
    }

    /** @return Client|Product|Category|Order|User */
    private function model(string $type): ActiveRecord
    {
        switch ($type) {
            case 'clients':
                return new Client($this->db);
            case 'products':
                return new Product($this->db);
            case 'categories':
                return new Category($this->db);
            case 'orders':
                return new Order($this->db);
            case 'users':
                return new User($this->db);
            default:
                throw new DomainException('Type de données introuvable.', 404);
        }
    }

    /** @return Client|Product|Category|Order|User */
    private function filtered(string $type, bool $archived): ActiveRecord
    {
        $model = $this->model($type);
        if ($archived) $model->isNotNull('deleted_at');
        else $model->isNull('deleted_at');
        return $model;
    }

    private function record(string $type, int $id, bool $archived): ActiveRecord
    {
        $record = $this->filtered($type, $archived)->find($id);
        if (!$record->isHydrated()) {
            throw new DomainException('Élément introuvable dans cette liste.', 404);
        }
        return $record;
    }

    /** @return array{id: int, label: string, deleted_at: ?string} */
    private function summary(string $type, ActiveRecord $record): array
    {
        $row = $record->toArray();
        $label = $type === 'orders'
            ? 'Commande n° ' . $row['id'] . ' — ' . $row['ordered_at'] . ' (' . (OrderWorkflow::LABELS[$row['status']] ?? $row['status']) . ')'
            : (string) $row['name'];
        return ['id' => (int) $row['id'], 'label' => $label, 'deleted_at' => isset($row['deleted_at']) ? (string) $row['deleted_at'] : null];
    }

    private function blockedReason(int $actorId, string $type, ActiveRecord $record, bool $permanent): string
    {
        $row = $record->toArray();
        $id = (int) $row['id'];
        if ($type === 'users') {
            if ($id === $actorId) {
                return 'Vous ne pouvez pas supprimer votre propre compte.';
            }
            if (!$permanent && $row['role'] === 'admin' && (new User($this->db))->eq('role', 'admin')->isNull('deleted_at')->count() <= 1) {
                return 'Le dernier administrateur actif doit être conservé.';
            }
        }
        if (!$permanent) {
            if ($type === 'orders' && $row['status'] === 'validated') {
                return 'Livrez ou annulez cette commande avant de l’archiver.';
            }
            if ($type === 'categories' && (new Product($this->db))->eq('category_id', $id)->isNull('deleted_at')->exists()) {
                return 'Archivez ou déplacez les produits actifs de cette catégorie avant de l’archiver.';
            }
            return '';
        }
        if ($type === 'orders') {
            return in_array($row['status'], ['draft', 'cancelled'], true)
                ? '' : 'Seules les commandes en brouillon ou annulées peuvent être supprimées définitivement.';
        }
        $linked = false;
        if ($type === 'clients') $linked = (new Order($this->db))->eq('client_id', $id)->exists();
        if ($type === 'products') $linked = (new OrderLine($this->db))->eq('product_id', $id)->exists();
        if ($type === 'categories') $linked = (new Product($this->db))->eq('category_id', $id)->exists();
        if ($type === 'users') $linked = (new Order($this->db))->eq('user_id', $id)->exists();
        return $linked ? 'Suppression impossible : cet élément est encore lié à d’autres données, même archivées.' : '';
    }
}
