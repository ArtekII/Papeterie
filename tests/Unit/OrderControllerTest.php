<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\OrderController;
use App\Utils\Config;
use App\Utils\OrderCreator;
use App\Utils\OrderValidationException;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\Session;
use flight\util\Collection;
use PHPUnit\Framework\TestCase;
use PDO;
use PDOException;
use DomainException;

class OrderControllerTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var Engine */
    private $app;
    /** @var Response */
    private $response;
    /** @var Session */
    private $session;
    /** @var array<string,mixed> */
    private $rendered = [];
    /** @var string */
    private $template = '';
    /** @var int|null */
    private $actorId = 1;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sql = file_get_contents(__DIR__ . '/../../migrations/20261208092844_create_papeterie_schema.sql');
        self::assertIsString($sql);
        $this->db->exec($sql);
        $this->db->exec("INSERT INTO users (name,email,password_hash) VALUES ('Alice','alice@test.local','unused')");
        $this->db->exec("INSERT INTO clients (name) VALUES ('Lycée <script>')");
        $this->db->exec("INSERT INTO categories (name) VALUES ('Ecriture')");
        $this->db->exec("INSERT INTO products (category_id,name,price,stock) VALUES (1,'Crayon',0.10,10),(1,'Cahier',19.95,20)");
        $this->app = new Engine();
        $this->response = new Response();
        $this->app->map('response', function (): Response { return $this->response; });
        $this->app->map('render', function (string $template, array $data): void {
            $this->template = $template;
            $this->rendered = $data;
        });
        $this->app->map('halt', function (int $status): void { $this->response->status($status); });
        $this->session = $this->createMock(Session::class);
        $this->session->method('get')->willReturnCallback(function (string $key) { return $key === 'user_id' ? $this->actorId : null; });
    }

    private function creator(): OrderCreator
    {
        return new OrderCreator($this->db, new Permissions());
    }

    private function controller(): OrderController
    {
        return new OrderController($this->app, $this->db, $this->session, new Config(['app' => ['base_url' => '/shop']]), $this->creator(), new Permissions());
    }

    /** @param array<string,mixed> $data */
    private function request(array $data): void
    {
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->data = new Collection($data);
        $this->app->map('request', static function () use ($request): Request { return $request; });
    }

    public function testCreateMultipleLinesUsesServerPricesOwnerAndTotal(): void
    {
        $this->request(['client_id' => '1', 'user_id' => '99', 'status' => 'delivered', 'total' => '1', 'lines' => [
            ['product_id' => '1', 'quantity' => '3', 'unit_price' => '0'],
            ['product_id' => '2', 'quantity' => '2', 'line_total' => '0'],
        ]]);
        $this->controller()->store();
        self::assertSame(303, $this->response->status());
        self::assertSame('/shop/commandes/1', $this->response->getHeader('Location'));
        $order = $this->db->fetchRow('SELECT * FROM orders');
        self::assertNotNull($order);
        self::assertSame(1, (int) $order['user_id']);
        self::assertSame('draft', $order['status']);
        self::assertEquals(40.20, $order['total']);
        $lines = $this->db->fetchAll('SELECT * FROM order_lines ORDER BY id');
        self::assertCount(2, $lines);
        self::assertEquals(0.10, $lines[0]['unit_price']);
        self::assertEquals(0.30, $lines[0]['line_total']);
        self::assertEquals(39.90, $lines[1]['line_total']);
        $product = $this->db->fetchRow('SELECT stock FROM products WHERE id = 1');
        self::assertNotNull($product);
        self::assertSame(10, (int) $product['stock']);
        $this->db->exec('UPDATE products SET price = 999 WHERE id = 1');
        $this->controller()->show(1);
        self::assertSame('orders/show', $this->template);
        self::assertEquals(0.10, $this->rendered['lines'][0]['unit_price']);
    }

    public function testInvalidLinesCreateNoPartialOrderAndPreserveInput(): void
    {
        foreach ([[], [['product_id' => '999', 'quantity' => '1']], [['product_id' => '1', 'quantity' => '0']],
            [['product_id' => '1', 'quantity' => '1.5']], [['product_id' => [], 'quantity' => []]]] as $rows) {
            $this->request(['client_id' => '1', 'lines' => $rows]);
            $this->controller()->store();
            self::assertSame(422, $this->response->status());
            self::assertSame('1', $this->rendered['client_id']);
            self::assertNotEmpty($this->rendered['errors']);
            self::assertNotEmpty($this->rendered['lines']);
        }
        self::assertCount(0, $this->db->fetchAll('SELECT * FROM orders'));
        self::assertCount(0, $this->db->fetchAll('SELECT * FROM order_lines'));
    }

    public function testInvalidClientDeletedProductDuplicatesAndLineLimitAreRejected(): void
    {
        $valid = [['product_id' => '1', 'quantity' => '1']];
        foreach ([['999', $valid], ['1', array_merge($valid, $valid)], ['1', array_fill(0, 101, $valid[0])]] as $case) {
            try {
                $this->creator()->create(1, $case[0], $case[1]);
                self::fail('Invalid order accepted');
            } catch (OrderValidationException $exception) {
                self::assertNotEmpty($exception->errors());
            }
        }
        $this->db->exec("UPDATE products SET deleted_at = '2026-12-10' WHERE id = 1");
        $this->expectException(OrderValidationException::class);
        $this->creator()->create(1, '1', $valid);
    }

    public function testDeletedClientAndNegativePriceAreRejected(): void
    {
        foreach (["UPDATE clients SET deleted_at = '2026-12-10'", "UPDATE clients SET deleted_at = NULL; UPDATE products SET price = -1"] as $sql) {
            $this->db->exec($sql);
            try {
                $this->creator()->create(1, '1', [['product_id' => '1', 'quantity' => '1']]);
                self::fail('Invalid order accepted');
            } catch (OrderValidationException $exception) {
                self::assertNotEmpty($exception->errors());
            }
        }
    }

    public function testInsertFailureRollsBackOrderAndAllLines(): void
    {
        $this->db->exec("CREATE TRIGGER fail_line BEFORE INSERT ON order_lines WHEN NEW.product_id = 2 BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->creator()->create(1, '1', [['product_id' => '1', 'quantity' => '1'], ['product_id' => '2', 'quantity' => '1']]);
            self::fail('Insert should fail');
        } catch (PDOException $exception) {
            self::assertCount(0, $this->db->fetchAll('SELECT * FROM orders'));
            self::assertCount(0, $this->db->fetchAll('SELECT * FROM order_lines'));
            self::assertFalse($this->db->inTransaction());
        }
    }

    public function testAddLineWithoutJavascriptDoesNotWrite(): void
    {
        $this->request(['client_id' => '1', 'action' => 'add_line', 'lines' => [['product_id' => '1', 'quantity' => '3']]]);
        $this->controller()->store();
        self::assertCount(2, $this->rendered['lines']);
        self::assertSame('3', $this->rendered['lines'][0]['quantity']);
        self::assertCount(0, $this->db->fetchAll('SELECT * FROM orders'));
    }

    public function testFormLoadsOnlyActiveChoicesAndMissingOrderReturns404(): void
    {
        $this->db->exec("UPDATE products SET deleted_at = '2026-12-10' WHERE id = 2");
        $this->controller()->create();
        self::assertSame('orders/create', $this->template);
        self::assertCount(1, $this->rendered['products']);
        self::assertCount(1, $this->rendered['clients']);
        $this->controller()->show(999);
        self::assertSame(404, $this->response->status());
    }

    public function testCreatorRejectsUnknownRole(): void
    {
        $this->db->exec("UPDATE users SET role = 'unknown'");
        $this->expectException(DomainException::class);
        $this->creator()->create(1, '1', [['product_id' => '1', 'quantity' => '1']]);
    }

    public function testGuestControllerCannotCreate(): void
    {
        $this->actorId = null;
        $this->request(['client_id' => '1', 'lines' => [['product_id' => '1', 'quantity' => '1']]]);
        $this->controller()->store();
        self::assertSame(403, $this->response->status());
        self::assertCount(0, $this->db->fetchAll('SELECT * FROM orders'));
    }

    public function testNewTemplatesEscapeClientAndRenderCsrf(): void
    {
        $this->controller()->create();
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $html = $twig->render('orders/create.twig', $this->rendered + [
            'base_url' => '/shop/', 'csp_nonce' => 'nonce', 'permissions' => (new Permissions())->forRole('user'),
            'authenticated' => true, 'logout_csrf' => 'token', 'form_csrf' => 'token',
        ]);
        self::assertStringContainsString('Lycée &lt;script&gt;', $html);
        self::assertStringContainsString('name="csrf_token" value="token"', $html);
        self::assertStringContainsString('action="/shop/commandes"', $html);
        self::assertStringContainsString('/shop/css/orders.css', $html);
        self::assertStringContainsString('lines[0][product_id]', $html);
    }

    private function draft(): int
    {
        return $this->creator()->create(1, '1', [['product_id' => '1', 'quantity' => '2']]);
    }

    public function testUpdateRecalculatesAfterQuantityAdditionAndRemoval(): void
    {
        $id = $this->draft();
        $this->db->exec('UPDATE products SET price = 999 WHERE id = 1');
        $this->request(['client_id' => '999', 'user_id' => '999', 'status' => 'delivered', 'total' => '-1', 'lines' => [
            ['product_id' => '1', 'quantity' => '3', 'unit_price' => '999'], ['product_id' => '2', 'quantity' => '2'],
        ]]);
        $this->controller()->update($id);
        self::assertSame(303, $this->response->status());
        self::assertSame('/shop/commandes/' . $id, $this->response->getHeader('Location'));
        $order = $this->db->fetchRow('SELECT * FROM orders WHERE id = ?', [$id]);
        self::assertNotNull($order);
        self::assertEquals(40.20, $order['total']);
        self::assertSame('draft', $order['status']);
        self::assertSame(1, (int) $order['user_id']);
        self::assertSame(1, (int) $order['client_id']);
        $lines = $this->db->fetchAll('SELECT * FROM order_lines WHERE order_id = ? ORDER BY id', [$id]);
        self::assertCount(2, $lines);
        self::assertEquals(0.10, $lines[0]['unit_price']);
        self::assertEquals(0.30, $lines[0]['line_total']);
        $this->creator()->update(1, $id, [['product_id' => '2', 'quantity' => '1']]);
        $order = $this->db->fetchRow('SELECT * FROM orders WHERE id = ?', [$id]);
        self::assertNotNull($order);
        self::assertEquals(19.95, $order['total']);
        self::assertCount(1, $this->db->fetchAll('SELECT * FROM order_lines WHERE order_id = ?', [$id]));
        $product = $this->db->fetchRow('SELECT stock FROM products WHERE id = 1');
        self::assertNotNull($product);
        self::assertSame(10, (int) $product['stock']);
    }

    public function testInvalidUpdateLeavesOriginalLinesAndTotalUntouched(): void
    {
        $id = $this->draft();
        foreach ([[], [['product_id' => '1', 'quantity' => '0']], [['product_id' => '999', 'quantity' => '1']],
            [['product_id' => '1', 'quantity' => '1'], ['product_id' => '1', 'quantity' => '2']]] as $rows) {
            $this->request(['lines' => $rows]);
            $this->controller()->update($id);
            self::assertSame(422, $this->response->status());
            self::assertTrue($this->rendered['editing']);
            $order = $this->db->fetchRow('SELECT total FROM orders WHERE id = ?', [$id]);
            self::assertNotNull($order);
            self::assertEquals(0.20, $order['total']);
            $line = $this->db->fetchRow('SELECT quantity FROM order_lines WHERE order_id = ?', [$id]);
            self::assertNotNull($line);
            self::assertSame(2, (int) $line['quantity']);
        }
    }

    public function testUserCannotEditAnotherUsersOrderEvenWithForgedOwner(): void
    {
        $id = $this->draft();
        $this->db->exec("INSERT INTO users (name,email,password_hash) VALUES ('Bob','bob@test.local','unused')");
        $this->actorId = 2;
        $this->controller()->show($id);
        self::assertFalse($this->rendered['can_edit']);
        $this->controller()->edit($id);
        self::assertSame(403, $this->response->status());
        $this->request(['user_id' => '1', 'lines' => [['product_id' => '1', 'quantity' => '20']]]);
        $this->controller()->update($id);
        self::assertSame(403, $this->response->status());
        $order = $this->db->fetchRow('SELECT total FROM orders WHERE id = ?', [$id]);
        self::assertNotNull($order);
        self::assertEquals(0.20, $order['total']);
        try {
            $this->creator()->update(2, $id, [['product_id' => '1', 'quantity' => '20']]);
            self::fail('Ownership must be checked inside the transaction');
        } catch (DomainException $exception) { self::assertSame(403, $exception->getCode()); }
    }

    public function testManagersAndAdminsCanUpdateOtherUsersDrafts(): void
    {
        $id = $this->draft();
        $this->db->exec("INSERT INTO users (name,email,password_hash) VALUES ('Bob','bob@test.local','unused')");
        foreach (['manager', 'admin'] as $role) {
            $this->db->runQuery('UPDATE users SET role = ? WHERE id = 2', [$role]);
            $this->actorId = 2;
            $this->controller()->edit($id);
            self::assertTrue($this->rendered['editing']);
            $this->request(['lines' => [['product_id' => '1', 'quantity' => '5']]]);
            $this->controller()->update($id);
            self::assertSame(303, $this->response->status());
        }
        $order = $this->db->fetchRow('SELECT * FROM orders WHERE id = ?', [$id]);
        self::assertNotNull($order);
        self::assertSame(1, (int) $order['user_id']);
        self::assertEquals(0.50, $order['total']);
    }

    public function testNonDraftDeletedAndMissingOrdersCannotBeEdited(): void
    {
        $id = $this->draft();
        foreach (['validated', 'delivered', 'cancelled'] as $status) {
            $this->db->runQuery('UPDATE orders SET status = ? WHERE id = ?', [$status, $id]);
            $this->request(['lines' => [['product_id' => '1', 'quantity' => '8']]]);
            $this->controller()->update($id);
            self::assertSame(409, $this->response->status());
            $this->controller()->edit($id);
            self::assertSame(409, $this->response->status());
        }
        $this->db->exec("UPDATE orders SET status = 'draft', deleted_at = '2026-12-10'");
        $this->controller()->update($id);
        self::assertSame(404, $this->response->status());
        $this->controller()->edit(999);
        self::assertSame(404, $this->response->status());
    }

    public function testFailedLineUpdateRollsBackTotalAndEarlierLines(): void
    {
        $id = $this->creator()->create(1, '1', [['product_id' => '1', 'quantity' => '1'], ['product_id' => '2', 'quantity' => '1']]);
        $this->db->exec("CREATE TRIGGER fail_update BEFORE UPDATE ON order_lines WHEN NEW.product_id = 2 BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->creator()->update(1, $id, [['product_id' => '1', 'quantity' => '8'], ['product_id' => '2', 'quantity' => '8']]);
            self::fail('Update should fail');
        } catch (PDOException $exception) {
            $order = $this->db->fetchRow('SELECT total FROM orders WHERE id = ?', [$id]);
            self::assertNotNull($order);
            self::assertEquals(20.05, $order['total']);
            foreach ($this->db->fetchAll('SELECT quantity FROM order_lines WHERE order_id = ?', [$id]) as $line) {
                self::assertSame(1, (int) $line['quantity']);
            }
            self::assertFalse($this->db->inTransaction());
        }
    }

    public function testEditUsesHistoricalPricesAndSupportsNoJavascriptActions(): void
    {
        $id = $this->draft();
        $this->db->exec("UPDATE products SET price = 999, deleted_at = '2026-12-10' WHERE id = 1");
        $this->controller()->edit($id);
        self::assertEquals(0.10, $this->rendered['price_snapshots'][1]);
        self::assertCount(2, $this->rendered['products']);
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $html = $twig->render('orders/create.twig', $this->rendered + [
            'base_url' => '/shop/', 'csp_nonce' => 'nonce', 'permissions' => (new Permissions())->forRole('user'),
            'authenticated' => true, 'logout_csrf' => 'token', 'form_csrf' => 'token',
        ]);
        self::assertStringContainsString('action="/shop/commandes/' . $id . '"', $html);
        self::assertStringContainsString('Enregistrer les modifications', $html);
        self::assertStringContainsString('name="remove_line"', $html);
        $this->request(['action' => 'add_line', 'lines' => [['product_id' => '1', 'quantity' => '2']]]);
        $this->controller()->update($id);
        self::assertCount(2, $this->rendered['lines']);
        $this->request(['remove_line' => '0', 'lines' => [['product_id' => '1', 'quantity' => '2'], ['product_id' => '2', 'quantity' => '3']]]);
        $this->controller()->update($id);
        self::assertCount(1, $this->rendered['lines']);
        self::assertSame('2', $this->rendered['lines'][0]['product_id']);
        $this->creator()->update(1, $id, [['product_id' => '1', 'quantity' => '4']]);
        $order = $this->db->fetchRow('SELECT total FROM orders WHERE id = ?', [$id]);
        self::assertNotNull($order);
        self::assertEquals(0.40, $order['total']);
    }
}
