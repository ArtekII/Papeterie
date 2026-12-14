<?php

declare(strict_types=1);

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

class SqlDistributionTest extends TestCase
{
    private function query(PDO $db, string $sql): \PDOStatement
    {
        $statement = $db->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $statement);
        return $statement;
    }

    /** @param list<string> $followingMigrations */
    private function database(string $schemaPath, string $seedPath, array $followingMigrations = []): PDO
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (array_merge([$schemaPath, $seedPath], $followingMigrations) as $path) {
            $sql = file_get_contents(__DIR__ . '/../../' . $path);
            self::assertIsString($sql);
            $db->exec($sql);
        }
        return $db;
    }

    public function testDistributedSchemaAndSeedMatchTheBusinessMigrations(): void
    {
        $migration = $this->database('migrations/20261208092844_create_papeterie_schema.sql', 'migrations/20261208092845_seed_papeterie.sql',
            ['migrations/20261211000000_add_password_reset_columns.sql', 'migrations/20261211000001_email_verification_and_request_limits.sql', 'migrations/20261211000002_audit_and_order_history.sql', 'migrations/20261214000000_allow_restore_in_audit_log.sql', 'migrations/20261214000000_create_user_preferences.sql', 'migrations/20261214000001_order_creation_requests.sql']);
        $snapshot = $this->database('schema.sql', 'seed.sql');
        $catalog = "SELECT type, name, tbl_name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name";
        self::assertSame($this->query($migration, $catalog)->fetchAll(PDO::FETCH_ASSOC), $this->query($snapshot, $catalog)->fetchAll(PDO::FETCH_ASSOC));
        foreach (['users', 'clients', 'categories', 'products', 'orders', 'order_lines', 'password_reset_requests', 'audit_logs', 'order_status_history', 'user_preferences', 'order_creation_requests'] as $table) {
            foreach (['table_info', 'foreign_key_list', 'index_list'] as $pragma) {
                $sql = 'PRAGMA ' . $pragma . '(' . $table . ')';
                self::assertSame($this->query($migration, $sql)->fetchAll(PDO::FETCH_ASSOC), $this->query($snapshot, $sql)->fetchAll(PDO::FETCH_ASSOC));
            }
            $order = $table === 'order_creation_requests' ? 'user_id, request_key' : 'id';
            $query = $this->query($snapshot, 'SELECT * FROM ' . $table . ' ORDER BY ' . $order);
            $copy = $query->fetchAll(PDO::FETCH_ASSOC);
            $original = $this->query($migration, 'SELECT * FROM ' . $table . ' ORDER BY ' . $order)->fetchAll(PDO::FETCH_ASSOC);
            // Runtime seed timestamps may cross a second boundary between databases.
            $normalize = static function (array $rows): array {
                return array_map(static function (array $row): array {
                    unset($row['created_at'], $row['updated_at'], $row['ordered_at'], $row['email_verified_at']);
                    return $row;
                }, $rows);
            };
            self::assertSame($normalize($original), $normalize($copy), $table);
        }
        self::assertSame(1, (int) $this->query($snapshot, 'PRAGMA foreign_keys')->fetchColumn());
        self::assertSame([], $this->query($snapshot, 'PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testPasswordResetMigrationPreservesUsersAndAllowsNullableResetFields(): void
    {
        $db = $this->database('migrations/20261208092844_create_papeterie_schema.sql', 'migrations/20261208092845_seed_papeterie.sql');
        $original = $this->query($db, 'SELECT id, email, password_hash, role FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $sql = file_get_contents(__DIR__ . '/../../migrations/20261211000000_add_password_reset_columns.sql');
        self::assertIsString($sql);
        $db->exec($sql);
        self::assertSame($original, $this->query($db, 'SELECT id, email, password_hash, role FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame(2, (int) $this->query($db, 'SELECT COUNT(*) FROM users WHERE password_reset_token IS NULL AND password_reset_expires_at IS NULL')->fetchColumn());
        $update = $db->prepare('UPDATE users SET password_reset_token = ?, password_reset_expires_at = ? WHERE id = ?');
        self::assertInstanceOf(\PDOStatement::class, $update);
        $update->execute(['test-token', '2026-12-11 15:00:00', 1]);
        self::assertSame(['password_reset_token' => 'test-token', 'password_reset_expires_at' => '2026-12-11 15:00:00'],
            $this->query($db, 'SELECT password_reset_token, password_reset_expires_at FROM users WHERE id = 1')->fetch(PDO::FETCH_ASSOC));
        $update->execute([null, null, 1]);
        self::assertSame(2, (int) $this->query($db, 'SELECT COUNT(*) FROM users WHERE password_reset_token IS NULL AND password_reset_expires_at IS NULL')->fetchColumn());
    }

    public function testDocumentedDemoAccountsAndTwoLineOrderAreUsable(): void
    {
        $db = $this->database('schema.sql', 'seed.sql');
        $users = $this->query($db, 'SELECT email, password_hash, role FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $users);
        self::assertSame(['admin@papeterie.test', 'user@papeterie.test'], array_column($users, 'email'));
        self::assertSame(['admin', 'user'], array_column($users, 'role'));
        foreach ($users as $user) {
            self::assertTrue(password_verify('password', $user['password_hash']));
        }
        self::assertSame(2, (int) $this->query($db, 'SELECT COUNT(*) FROM products WHERE stock > 0 AND deleted_at IS NULL')->fetchColumn());
        self::assertSame(2, (int) $this->query($db, 'SELECT COUNT(*) FROM order_lines WHERE order_id = 1')->fetchColumn());
        self::assertSame('validated', $this->query($db, 'SELECT status FROM orders WHERE id = 1')->fetchColumn());
        self::assertSame(800, (int) $this->query($db, 'SELECT total FROM orders WHERE id = 1')->fetchColumn());
        self::assertSame(800, (int) $this->query($db, 'SELECT SUM(quantity * unit_price) FROM order_lines WHERE order_id = 1')->fetchColumn());
    }

    public function testVerificationMigrationPreservesExistingAccountsAndRequiresVerificationForNewOnes(): void
    {
        $db = $this->database('migrations/20261208092844_create_papeterie_schema.sql', 'migrations/20261208092845_seed_papeterie.sql');
        $original = $this->query($db, 'SELECT id, email, password_hash, role FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $sql = file_get_contents(__DIR__ . '/../../migrations/20261211000001_email_verification_and_request_limits.sql');
        self::assertIsString($sql);
        $db->exec($sql);
        self::assertSame($original, $this->query($db, 'SELECT id, email, password_hash, role FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame(2, (int) $this->query($db, 'SELECT COUNT(*) FROM users WHERE email_verified_at IS NOT NULL AND pending_email IS NULL AND email_verification_token IS NULL')->fetchColumn());
        $db->exec("INSERT INTO users (name, email, password_hash) VALUES ('New', 'new@example.test', 'unused')");
        self::assertSame(1, (int) $this->query($db, 'SELECT COUNT(*) FROM users WHERE email_verified_at IS NULL')->fetchColumn());
    }

    public function testRestoreMigrationPreservesJournalIndexesAndIdSequence(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $old = file_get_contents(__DIR__ . '/../../migrations/20261211000002_audit_and_order_history.sql');
        $migration = file_get_contents(__DIR__ . '/../../migrations/20261214000000_allow_restore_in_audit_log.sql');
        self::assertIsString($old);
        self::assertIsString($migration);
        $db->exec($old);
        $db->exec("INSERT INTO audit_logs (id,action,user_id,entity_type,entity_id,created_at) VALUES
            (2,'soft_delete',1,'clients',5,'2026-12-14 12:00:00'),(100,'login_failed',NULL,'users',NULL,'2026-12-14 12:00:01')");
        $db->exec('DELETE FROM audit_logs WHERE id = 100');
        $original = $this->query($db, 'SELECT * FROM audit_logs')->fetchAll(PDO::FETCH_ASSOC);
        $indexes = $this->query($db, "SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='audit_logs' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $db->beginTransaction();
        $db->exec($migration);
        $db->commit();
        self::assertSame($original, $this->query($db, 'SELECT * FROM audit_logs')->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame($indexes, $this->query($db, "SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='audit_logs' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC));
        $db->exec("INSERT INTO audit_logs (action,user_id,entity_type,entity_id,created_at) VALUES ('restore',1,'clients',5,'2026-12-14 12:01:00')");
        self::assertSame(101, (int) $db->lastInsertId());
        self::assertSame('restore', $this->query($db, 'SELECT action FROM audit_logs WHERE id=101')->fetchColumn());
        $this->expectException(\PDOException::class);
        $db->exec("INSERT INTO audit_logs (action,entity_type,created_at) VALUES ('invalid','clients','2026-12-14')");
    }
}
