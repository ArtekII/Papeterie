<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Model\Category;
use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\Product;
use App\Model\User;
use App\Utils\ArchiveManager;
use App\Utils\Permissions;
use DomainException;
use flight\database\SimplePdo;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArchiveFixture;

class ArchiveManagerTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var ArchiveManager */
    private $archives;

    protected function setUp(): void
    {
        $this->db = ArchiveFixture::database();
        $this->archives = new ArchiveManager($this->db, new Permissions(), new \App\Utils\AuditLogger($this->db));
    }

    /** @return array<string, array{string, int}> */
    public static function removableRecords(): array
    {
        return ['client' => ['clients', 2], 'product' => ['products', 2], 'category' => ['categories', 2],
            'order' => ['orders', 1], 'user' => ['users', 5]];
    }

    /** @dataProvider removableRecords */
    public function testArchiveKeepsTheRowAndSeparatesTheActiveAndArchivedLists(string $type, int $id): void
    {
        $before = (int) $this->db->fetchField('SELECT COUNT(*) FROM ' . $type);
        $this->archives->archive(1, $type, $id);

        self::assertSame($before, (int) $this->db->fetchField('SELECT COUNT(*) FROM ' . $type));
        self::assertNotNull($this->db->fetchField('SELECT deleted_at FROM ' . $type . ' WHERE id = ?', [$id]));
        self::assertNotContains($id, array_column($this->archives->listing(1, $type, false, 1)['records'], 'id'));
        self::assertContains($id, array_column($this->archives->listing(1, $type, true, 1)['records'], 'id'));
        $log = $this->db->runQuery('SELECT * FROM audit_logs')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('soft_delete', $log['action']);
        self::assertSame($type, $log['entity_type']);
        self::assertSame($id, (int) $log['entity_id']);
        self::assertSame(1, (int) $log['user_id']);
    }

    /** @dataProvider removableRecords */
    public function testOnlyAnAdminCanPurgeAndOnlyAfterArchiving(string $type, int $id): void
    {
        $this->rejected(function () use ($type, $id): void { $this->archives->purge(1, $type, $id); }, 404);
        $this->archives->archive(1, $type, $id);
        foreach ([0, 2, 3] as $actorId) {
            $this->rejected(function () use ($actorId, $type, $id): void { $this->archives->purge($actorId, $type, $id); }, 403);
        }
        $this->archives->purge(1, $type, $id);
        self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM ' . $type . ' WHERE id = ?', [$id]));
        self::assertSame(10, (int) $this->db->fetchField('SELECT stock FROM products WHERE id = 1'));
        self::assertSame(['soft_delete', 'permanent_delete'], $this->db->fetchColumn('SELECT action FROM audit_logs ORDER BY id'));
        if ($type === 'orders') {
            self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines WHERE order_id = 1'));
            self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines'));
        }
    }

    public function testArchiveDoesNotEraseOrderHistoryAndNormalModelsExcludeArchivedRecords(): void
    {
        foreach ([['clients', 1], ['products', 1], ['users', 3], ['orders', 1], ['categories', 2]] as [$type, $id]) {
            $this->archives->archive(1, $type, $id);
        }
        self::assertSame(4, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
        self::assertSame(4, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines'));
        self::assertNull((new Client($this->db))->activeById(1));
        self::assertSame(0, (new Client($this->db))->countActive('Used client'));
        self::assertSame(0, (new Product($this->db))->countActive('Used product'));
        self::assertNull((new Order($this->db))->activeById(1));
        self::assertSame(3, (new Order($this->db))->countActive());
        self::assertFalse((new Category($this->db))->activeExists(2));
        self::assertNull((new User($this->db))->activeById(3));
        $client = (new Client($this->db))->byIdIncludingDeleted(1);
        self::assertNotNull($client);
        self::assertSame('Used client', $client->name);
        self::assertSame('Used product', (new OrderLine($this->db))->forOrder(1)[0]->product_name);
        self::assertSame('Seller', (new Order($this->db))->activePage(10, 0)[0]->author_name);
    }

    public function testLinkedRecordsCannotBePurgedEvenWhenTheLinksAreArchived(): void
    {
        foreach ([['clients', 1], ['products', 1], ['products', 2], ['users', 3], ['categories', 1]] as [$type, $id]) {
            $this->archives->archive(1, $type, $id);
        }
        foreach ([1, 3, 4] as $id) $this->archives->archive(1, 'orders', $id);
        // Cover links that only remain in historical data, including an older archived order.
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-11' WHERE id = 2");
        foreach ([['clients', 1], ['products', 1], ['users', 3], ['categories', 1], ['orders', 3]] as [$type, $id]) {
            self::assertNotSame('', $this->archives->describe(1, $type, $id, true)['blocked_reason']);
            $this->rejected(function () use ($type, $id): void { $this->archives->purge(1, $type, $id); }, 409);
            self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM ' . $type . ' WHERE id = ?', [$id]));
        }
        self::assertSame(4, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines'));
    }

    public function testValidatedOrdersAndCategoriesWithActiveProductsCannotBeArchived(): void
    {
        foreach ([['orders', 2], ['categories', 1]] as [$type, $id]) {
            $this->rejected(function () use ($type, $id): void { $this->archives->archive(1, $type, $id); }, 409);
            self::assertNull($this->db->fetchField('SELECT deleted_at FROM ' . $type . ' WHERE id = ?', [$id]));
        }
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-11' WHERE id = 2");
        $this->rejected(function (): void { $this->archives->purge(1, 'orders', 2); }, 409);
        self::assertSame(10, (int) $this->db->fetchField('SELECT stock FROM products WHERE id = 1'));
    }

    public function testCancelledOrderPurgeRemovesOnlyItsOwnLines(): void
    {
        $this->archives->archive(1, 'orders', 4);
        $this->archives->purge(1, 'orders', 4);
        self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines WHERE order_id = 4'));
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines'));
        self::assertSame(10, (int) $this->db->fetchField('SELECT stock FROM products WHERE id = 1'));
    }

    public function testPurgeRollsBackChildDeletionIfDeletingTheOrderFails(): void
    {
        $this->archives->archive(1, 'orders', 1);
        $this->db->exec("CREATE TRIGGER prevent_order_delete BEFORE DELETE ON orders BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        $this->rejected(function (): void { $this->archives->purge(1, 'orders', 1); }, 409);
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders WHERE id = 1'));
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines WHERE order_id = 1'));
        self::assertFalse($this->db->inTransaction());
    }

    public function testManagerCanArchiveEachAuthorizedEntity(): void
    {
        foreach ([['clients', 2], ['products', 2], ['categories', 2], ['orders', 1]] as [$type, $id]) {
            $this->archives->archive(2, $type, $id);
            self::assertNotNull($this->db->fetchField('SELECT deleted_at FROM ' . $type . ' WHERE id = ?', [$id]));
        }
    }

    public function testRoleAndAccountStateAreRecheckedForEveryOperation(): void
    {
        self::assertCount(4, $this->archives->typesFor(2));
        self::assertArrayNotHasKey('users', $this->archives->typesFor(2));
        $this->rejected(function (): void { $this->archives->archive(2, 'users', 5); }, 403);
        $this->rejected(function (): void { $this->archives->archive(3, 'clients', 2); }, 403);
        $this->archives->archive(1, 'clients', 2);
        $this->archives->describe(1, 'clients', 2, true);
        $this->db->exec("UPDATE users SET role = 'manager' WHERE id = 1");
        $this->rejected(function (): void { $this->archives->purge(1, 'clients', 2); }, 403);
        $this->db->exec("UPDATE users SET deleted_at = '2026-12-11' WHERE id = 1");
        $this->rejected(function (): void { $this->archives->archive(1, 'products', 2); }, 403);
    }

    public function testSelfDeletionAndUseOfAnArchivedAdministratorAreRejected(): void
    {
        $this->rejected(function (): void { $this->archives->archive(1, 'users', 1); }, 409);
        $this->archives->archive(1, 'users', 4);
        $this->rejected(function (): void { $this->archives->archive(4, 'users', 1); }, 403);
        self::assertSame(1, (int) $this->db->fetchField("SELECT COUNT(*) FROM users WHERE role = 'admin' AND deleted_at IS NULL"));
    }

    public function testUnknownTypesCannotBecomeSqlIdentifiersAndUserListingsExposeNoSecrets(): void
    {
        $this->rejected(function (): void { $this->archives->archive(1, 'clients; DELETE FROM users', 1); }, 404);
        self::assertSame(5, (int) $this->db->fetchField('SELECT COUNT(*) FROM users'));
        foreach ($this->archives->listing(1, 'users', false, 1)['records'] as $row) {
            self::assertSame(['id', 'label', 'deleted_at'], array_keys($row));
        }
    }

    public function testListingsClampPagesAndKeepArchivedRowsSeparate(): void
    {
        for ($id = 3; $id <= 55; $id++) {
            $this->db->runQuery('INSERT INTO clients (id, name) VALUES (?, ?)', [$id, 'Client ' . $id]);
        }
        $this->archives->archive(1, 'clients', 55);
        $page = $this->archives->listing(1, 'clients', false, 999);
        self::assertSame(54, $page['total']);
        self::assertSame(3, $page['page']);
        self::assertCount(4, $page['records']);
        self::assertSame([55], array_column($this->archives->listing(1, 'clients', true, 1)['records'], 'id'));
    }

    private function rejected(callable $operation, int $status): void
    {
        try {
            $operation();
            self::fail('Expected rejection.');
        } catch (DomainException $exception) {
            self::assertSame($status, $exception->getCode(), $exception->getMessage());
        }
    }

    /** @dataProvider restorableRecords */
    public function testRestoreReactivatesRecordAndWritesAuditEntry(string $type, int $id): void
    {
        $this->archives->archive(1, $type, $id);
        $this->archives->restore(1, $type, $id);
        self::assertNull($this->db->fetchField('SELECT deleted_at FROM ' . $type . ' WHERE id = ?', [$id]));
        self::assertNotEmpty($this->db->fetchField('SELECT updated_at FROM ' . $type . ' WHERE id = ?', [$id]));
        self::assertSame(['soft_delete', 'restore'], $this->db->fetchColumn('SELECT action FROM audit_logs ORDER BY id'));
        self::assertFalse($this->db->inTransaction());
    }

    /** @return list<array{string,int}> */
    public static function restorableRecords(): array
    {
        return [['clients',2], ['products',2], ['categories',2], ['orders',1], ['users',5]];
    }

    public function testManagerCanRestoreButUserCannot(): void
    {
        $this->archives->archive(1, 'clients', 2);
        try {
            $this->archives->restore(3, 'clients', 2);
            self::fail('A user must not restore records');
        } catch (DomainException $exception) {
            self::assertSame(403, $exception->getCode());
            self::assertNotNull($this->db->fetchField('SELECT deleted_at FROM clients WHERE id=2'));
        }
        $this->archives->restore(2, 'clients', 2);
        self::assertNull($this->db->fetchField('SELECT deleted_at FROM clients WHERE id=2'));
    }

    public function testRestoreIsRolledBackIfAuditWriteFails(): void
    {
        $this->archives->archive(1, 'clients', 2);
        $deletedAt = $this->db->fetchField('SELECT deleted_at FROM clients WHERE id=2');
        $this->db->exec("CREATE TRIGGER fail_restore_log BEFORE INSERT ON audit_logs WHEN NEW.action='restore' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->archives->restore(1, 'clients', 2);
            self::fail('Journal failure must abort restoration');
        } catch (\PDOException $exception) {
            self::assertSame($deletedAt, $this->db->fetchField('SELECT deleted_at FROM clients WHERE id=2'));
            self::assertSame(['soft_delete'], $this->db->fetchColumn('SELECT action FROM audit_logs ORDER BY id'));
            self::assertFalse($this->db->inTransaction());
        }
    }
}
