<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\AdminController;
use App\Utils\AdminJournal;
use App\Utils\AuditLogger;
use App\Utils\Config;
use DomainException;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use flight\Session;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArchiveFixture;

class AdminJournalTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var AdminJournal */
    private $journal;
    /** @var AuditLogger */
    private $audit;

    protected function setUp(): void
    {
        $this->db = ArchiveFixture::database();
        $this->audit = new AuditLogger($this->db);
        $this->journal = new AdminJournal($this->db, $this->audit);
    }

    public function testFiltersCombineAndPaginationIsStableAndClamped(): void
    {
        for ($i = 0; $i < 30; $i++) $this->audit->loginFailed(3);
        $this->db->exec("UPDATE audit_logs SET created_at = '2026-12-11 23:59:59'");
        $this->audit->deleted(1, 'clients', 2, false);
        $filters = ['action' => 'login_failed', 'user_id' => '3', 'date_from' => '2026-12-11', 'date_to' => '2026-12-11'];
        $first = $this->journal->listing(1, $filters);
        $last = $this->journal->listing(1, $filters + ['page' => '999']);
        self::assertSame(30, $first['total']);
        self::assertCount(25, $first['records']);
        self::assertCount(5, $last['records']);
        self::assertSame(2, $last['page']);
        self::assertSame(30, (int) $first['records'][0]['id']);
        self::assertSame(5, (int) $last['records'][0]['id']);
        self::assertSame(0, $this->journal->listing(1, ['date_to' => '2026-12-10'])['total']);
        $malformed = $this->journal->listing(1, ['action' => ['bad'], 'user_id' => [], 'date_from' => '2026-99-99', 'date_to' => [], 'page' => []]);
        self::assertSame(31, $malformed['total']);
        self::assertSame(1, $malformed['page']);
        self::assertSame(31, $this->journal->listing(1, ['action' => "' OR 1=1 --"])['total']);
    }

    public function testOnlyActiveVerifiedAdministratorsCanReadOrChangeRoles(): void
    {
        foreach ([0, 2, 3] as $id) {
            $this->rejected(function () use ($id): void { $this->journal->listing($id, []); }, 403);
            $this->rejected(function () use ($id): void { $this->journal->changeRole($id, 3, 'admin'); }, 403);
        }
        $this->db->exec('UPDATE users SET email_verified_at = NULL WHERE id = 1');
        $this->rejected(function (): void { $this->journal->listing(1, []); }, 403);
        $this->db->exec("UPDATE users SET email_verified_at = CURRENT_TIMESTAMP, deleted_at = '2026-12-11' WHERE id = 1");
        $this->rejected(function (): void { $this->journal->listing(1, []); }, 403);
    }

    public function testRoleChangesAreLoggedOnceAndLastAdminIsProtected(): void
    {
        $this->journal->changeRole(1, 3, 'manager');
        $row = $this->db->runQuery('SELECT * FROM audit_logs')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('role_changed', $row['action']);
        self::assertSame(1, (int) $row['user_id']);
        self::assertSame(3, (int) $row['entity_id']);
        self::assertSame('user', $row['old_value']);
        self::assertSame('manager', $row['new_value']);
        $this->journal->changeRole(1, 3, 'manager');
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM audit_logs'));
        $this->rejected(function (): void { $this->journal->changeRole(1, 3, 'password-secret'); }, 422);
        $this->journal->changeRole(1, 4, 'user');
        $this->rejected(function (): void { $this->journal->changeRole(1, 1, 'user'); }, 409);
        self::assertSame('admin', $this->db->fetchField('SELECT role FROM users WHERE id = 1'));
        self::assertSame(2, (int) $this->db->fetchField('SELECT COUNT(*) FROM audit_logs'));
    }

    public function testRoleChangeRollsBackWhenWritingTheLogFails(): void
    {
        $this->db->exec("CREATE TRIGGER fail_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->journal->changeRole(1, 3, 'manager');
            self::fail('Expected log failure.');
        } catch (\PDOException $exception) {
            self::assertSame('user', $this->db->fetchField('SELECT role FROM users WHERE id = 3'));
            self::assertFalse($this->db->inTransaction());
        }
    }

    public function testRoleControllerRejectsCsrfAndRedirectsAfterSuccess(): void
    {
        $session = $this->createMock(Session::class);
        $session->method('get')->willReturnCallback(static function (string $key) { return ['user_id' => 1, 'auth_csrf' => 'csrf'][$key] ?? null; });
        $app = new Engine();
        $response = new Response();
        $app->map('response', static function () use ($response): Response { return $response; });
        $app->map('halt', static function (int $status) use ($response): void { $response->status($status); });
        $data = new \flight\util\Collection(['role' => 'manager', 'csrf_token' => 'wrong']);
        $app->map('request', static function () use ($data): object { return (object) ['data' => $data]; });
        $controller = new AdminController($app, $session, new Config(['app' => ['base_url' => '/shop']]), $this->journal);
        $controller->changeRole('3');
        self::assertSame(403, $response->status());
        self::assertSame('user', $this->db->fetchField('SELECT role FROM users WHERE id = 3'));
        $data['csrf_token'] = 'csrf';
        $controller->changeRole('3');
        self::assertSame(303, $response->status());
        self::assertSame('/shop/admin/journal?action=role_changed', $response->getHeader('Location'));
    }

    public function testDeletedActorsRemainFilterableWithoutKeepingTheirPrivateData(): void
    {
        $this->audit->loginFailed(5);
        $this->db->exec('DELETE FROM users WHERE id = 5');
        $data = $this->journal->listing(1, ['user_id' => '5']);
        self::assertSame(1, $data['total']);
        self::assertContains(5, array_column($data['users'], 'id'));
        self::assertNull($data['records'][0]['user_name']);
        self::assertNull($data['records'][0]['old_value']);
        self::assertNull($data['records'][0]['new_value']);
    }

    public function testAdminPagesEscapeNamesAndKeepFiltersInPagination(): void
    {
        $this->db->exec("UPDATE users SET name = '<script>bad</script>' WHERE id = 3");
        for ($i = 0; $i < 26; $i++) $this->audit->loginFailed(3);
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $context = ['base_url' => '/shop/', 'csp_nonce' => 'nonce', 'authenticated' => true, 'form_csrf' => 'csrf', 'permissions' => ['audit.view' => true]];
        $html = $twig->render('admin/journal.twig', $context + $this->journal->listing(1, ['action' => 'login_failed', 'user_id' => '3']));
        self::assertStringContainsString('&lt;script&gt;bad&lt;/script&gt;', $html);
        self::assertStringContainsString('action=login_failed&amp;user_id=3', $html);
        self::assertStringContainsString('page=2', $html);
        $html = $twig->render('admin/users.twig', $context + ['users' => $this->journal->users(1), 'error' => '']);
        self::assertStringContainsString('name="csrf_token" value="csrf"', $html);
        self::assertStringNotContainsString('<script>bad</script>', $html);
    }

    public function testOrderHistoryIsChronologicalAndInvalidTransitionsDoNotAddEntries(): void
    {
        $workflow = new \App\Utils\OrderWorkflow($this->db, new \App\Utils\Permissions());
        $workflow->transition(3, 1, 'validated');
        $workflow->transition(1, 1, 'delivered');
        $rows = $this->db->runQuery('SELECT * FROM order_status_history ORDER BY created_at, id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame(['draft', 'validated'], array_column($rows, 'old_status'));
        self::assertSame(['validated', 'delivered'], array_column($rows, 'new_status'));
        self::assertSame([3, 1], array_column($rows, 'user_id'));
        self::assertSame(9, (int) $this->db->fetchField('SELECT stock FROM products WHERE id = 1'));
        $this->rejected(function () use ($workflow): void { $workflow->transition(1, 1, 'cancelled'); }, 409);
        self::assertSame(2, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history'));
        $this->rejected(function () use ($workflow): void { $workflow->transition(3, 2, 'cancelled'); }, 403);
        self::assertSame(2, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history'));
    }

    public function testHistoryFailureRollsBackStatusAndStock(): void
    {
        $this->db->exec("CREATE TRIGGER fail_history BEFORE INSERT ON order_status_history BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        $workflow = new \App\Utils\OrderWorkflow($this->db, new \App\Utils\Permissions());
        try {
            $workflow->transition(3, 1, 'validated');
            self::fail('Expected history failure.');
        } catch (\PDOException $exception) {
            self::assertSame('draft', $this->db->fetchField('SELECT status FROM orders WHERE id = 1'));
            self::assertSame(10, (int) $this->db->fetchField('SELECT stock FROM products WHERE id = 1'));
            self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history'));
        }
    }

    public function testNewOrderHasCreationHistoryAndRemovingALineIsAudited(): void
    {
        $creator = new \App\Utils\OrderCreator($this->db, new \App\Utils\Permissions(), $this->audit);
        $id = $creator->create(3, '1', [['product_id' => '1', 'quantity' => '1']]);
        $history = $this->db->runQuery('SELECT * FROM order_status_history WHERE order_id = ?', [$id])->fetch(\PDO::FETCH_ASSOC);
        self::assertNull($history['old_status']);
        self::assertSame('draft', $history['new_status']);
        self::assertSame(3, (int) $history['user_id']);
        $creator->update(3, $id, [['product_id' => '2', 'quantity' => '1']]);
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history WHERE order_id = ?', [$id]));
        $log = $this->db->runQuery('SELECT * FROM audit_logs')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('permanent_delete', $log['action']);
        self::assertSame('order_lines', $log['entity_type']);
        self::assertSame(3, (int) $log['user_id']);
    }

    public function testPurgingAnOrderRemovesItsHistoryButKeepsTheAuditTrail(): void
    {
        $workflow = new \App\Utils\OrderWorkflow($this->db, new \App\Utils\Permissions());
        $workflow->transition(1, 1, 'cancelled');
        $archives = new \App\Utils\ArchiveManager($this->db, new \App\Utils\Permissions(), $this->audit);
        $archives->archive(1, 'orders', 1);
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history WHERE order_id = 1'));
        $archives->purge(1, 'orders', 1);
        self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history WHERE order_id = 1'));
        self::assertSame(2, (int) $this->db->fetchField("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'orders' AND entity_id = 1"));
    }

    private function rejected(callable $action, int $status): void
    {
        try { $action(); self::fail('Expected rejection.'); }
        catch (DomainException $exception) { self::assertSame($status, $exception->getCode()); }
    }
}
