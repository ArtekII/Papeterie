<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\OrderController;
use App\Utils\Config;
use App\Utils\OrderCreator;
use App\Utils\OrderWorkflow;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use flight\Session;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Reading pages of the orders (list, detail, forms) against a real in-memory
 * SQLite database, so the queries written in the models are exercised too.
 */
class OrderControllerTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var Engine */
    private $app;
    /** @var Response */
    private $response;
    /** @var string */
    private $template = '';
    /** @var array<string, mixed> */
    private $rendered = [];
    /** @var array<string, mixed> */
    private $sessionValues = [];

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = file_get_contents(__DIR__ . '/../../schema.sql');
        self::assertIsString($schema);
        $this->db->exec($schema);
        $this->db->exec("INSERT INTO users (name, email, password_hash, role) VALUES
            ('Hery', 'hery@example.com', 'x', 'manager'), ('Vendeur', 'user@example.com', 'x', 'user')");
        $this->db->exec("INSERT INTO categories (name) VALUES ('Cahiers')");
        $this->db->exec("INSERT INTO clients (name, email) VALUES ('Rasoa', 'rasoa@mail.mg'), ('Andry', NULL), ('Ancien', NULL)");
        $this->db->exec("UPDATE clients SET deleted_at = '2026-01-01 00:00:00' WHERE name = 'Ancien'");
        $this->db->exec("INSERT INTO products (category_id, name, price, stock) VALUES
            (1, 'Stylo', 300, 10), (1, 'Cahier', 500, 10), (1, 'Ancien crayon', 100, 0)");
        $this->db->exec("UPDATE products SET deleted_at = '2026-01-01 00:00:00' WHERE name = 'Ancien crayon'");
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (1, 1, 2, 'draft', 1100, '2026-12-01 09:00:00'),
            (2, 3, 1, 'validated', 300, '2026-12-02 09:00:00'),
            (3, 2, 1, 'draft', 0, '2026-12-03 09:00:00')");
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-04 00:00:00' WHERE id = 3");
        $this->db->exec("INSERT INTO order_lines (order_id, product_id, quantity, unit_price, line_total) VALUES
            (1, 2, 2, 400, 800), (1, 3, 3, 100, 300), (2, 1, 1, 300, 300)");

        $this->app = new Engine();
        $this->response = new Response();
        $this->app->map('response', function (): Response {
            return $this->response;
        });
        $this->app->map('render', function (string $template, array $data = []): void {
            $this->template = $template;
            $this->rendered = $data;
        });
        $this->request([]);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $data
     */
    private function request(array $query, array $data = []): void
    {
        $request = new class ($query, $data + ['request_key' => str_repeat('a', 64)]) {
            /** @var array<string, mixed> */
            public $query;

            /** @var \flight\util\Collection */
            public $data;

            /**
             * @param array<string, mixed> $query
             * @param array<string, mixed> $data
             */
            public function __construct(array $query, array $data)
            {
                $this->query = $query;
                $this->data = new \flight\util\Collection($data);
            }
        };
        $this->app->map('request', static function () use ($request) {
            return $request;
        });
    }

    private function controller(int $userId): OrderController
    {
        $this->sessionValues['user_id'] = $userId;
        $session = $this->createMock(Session::class);
        $session->method('get')->willReturnCallback(function (string $key) {
            return $this->sessionValues[$key] ?? null;
        });
        $session->method('delete')->willReturnCallback(function (string $key) use ($session): Session {
            unset($this->sessionValues[$key]);
            return $session;
        });
        $permissions = new Permissions();

        return new OrderController(
            $this->app, $this->db, $session, new Config(['app' => ['base_url' => '/']]),
            new OrderCreator($this->db, $permissions, new \App\Utils\AuditLogger($this->db)), $permissions, new OrderWorkflow($this->db, $permissions)
        );
    }

    public function testIndexListsActiveOrdersNewestFirstWithNames(): void
    {
        $this->controller(1)->index();

        self::assertSame('orders/index', $this->template);
        self::assertSame(2, $this->rendered['total'], 'the deleted order is hidden');
        $orders = $this->rendered['orders'];
        self::assertSame([2, 1], array_map(static function (array $o): int {
            return (int) $o['id'];
        }, $orders));
        self::assertSame('Ancien', $orders[0]['client_name'], 'a deleted client still names its old orders');
        self::assertSame('Vendeur', $orders[1]['author_name']);
        self::assertSame(2, (int) $orders[1]['line_count']);
        self::assertSame(1, $this->rendered['first']);
        self::assertSame(2, $this->rendered['last']);
    }

    public function testIndexFiltersEachSupportedStatusAndExcludesDeletedOrders(): void
    {
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (4, 1, 1, 'delivered', 500, '2026-12-04 09:00:00'),
            (5, 1, 1, 'cancelled', 200, '2026-12-05 09:00:00')");

        foreach (['draft' => 1, 'validated' => 2, 'delivered' => 4, 'cancelled' => 5] as $status => $id) {
            $this->request(['status' => $status]);
            $this->controller(1)->index();

            self::assertSame(1, $this->rendered['total'], $status);
            self::assertSame([$id], array_column($this->rendered['orders'], 'id'), $status);
            self::assertSame($status, $this->rendered['status']);
            self::assertSame([$status], array_column($this->rendered['orders'], 'status'));
        }
    }

    public function testIndexIgnoresUnsupportedStatusValues(): void
    {
        foreach (['', 'unknown', "draft' OR 1=1 --", ['draft']] as $status) {
            $this->request(['status' => $status]);
            $this->controller(1)->index();

            self::assertNull($this->rendered['status']);
            self::assertSame(2, $this->rendered['total']);
            self::assertSame([2, 1], array_column($this->rendered['orders'], 'id'));
        }
    }

    public function testIndexPaginatesAndClampsUsingOnlyTheFilteredOrders(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->db->exec("INSERT INTO orders (client_id, user_id, status, total, ordered_at)
                VALUES (1, 1, 'draft', 0, '2026-12-05 09:00:00')");
        }

        $this->request(['status' => 'draft', 'page' => '99']);
        $this->controller(1)->index();

        self::assertSame(12, $this->rendered['total']);
        self::assertSame(2, $this->rendered['total_pages']);
        self::assertSame(2, $this->rendered['page']);
        self::assertSame(11, $this->rendered['first']);
        self::assertSame(12, $this->rendered['last']);
        self::assertSame([4, 1], array_column($this->rendered['orders'], 'id'));
    }

    public function testIndexHandlesAStatusWithNoMatchingOrders(): void
    {
        $this->request(['status' => 'delivered', 'page' => '99']);
        $this->controller(1)->index();

        self::assertSame('delivered', $this->rendered['status']);
        self::assertSame([], $this->rendered['orders']);
        self::assertSame(0, $this->rendered['total']);
        self::assertSame(1, $this->rendered['total_pages']);
        self::assertSame(1, $this->rendered['page']);
        self::assertSame(0, $this->rendered['first']);
        self::assertSame(0, $this->rendered['last']);
    }

    public function testIndexIncludesBothDateBoundariesAndCombinesThemWithStatus(): void
    {
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (4, 1, 1, 'draft', 0, '2026-12-02 00:00:00'),
            (5, 1, 1, 'draft', 0, '2026-12-02 23:59:59'),
            (6, 1, 1, 'draft', 0, '2026-12-03 00:00:00'),
            (7, 1, 1, 'draft', 0, '2026-12-01 23:59:59'),
            (8, 1, 1, 'draft', 0, '2026-12-02 12:00:00')");
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-03 00:00:00' WHERE id = 8");

        foreach (['' => [5, 2, 4], 'draft' => [5, 4]] as $status => $expectedIds) {
            $this->request(['status' => $status, 'date_from' => '2026-12-02', 'date_to' => '2026-12-02']);
            $this->controller(1)->index();

            self::assertSame(count($expectedIds), $this->rendered['total']);
            self::assertSame($expectedIds, array_column($this->rendered['orders'], 'id'));
            self::assertSame('2026-12-02', $this->rendered['date_from']);
            self::assertSame('2026-12-02', $this->rendered['date_to']);
        }
    }

    public function testIndexSupportsEitherDateBoundaryOnItsOwn(): void
    {
        foreach (['date_from' => '2026-12-02', 'date_to' => '2026-12-01'] as $key => $date) {
            $this->request([$key => $date]);
            $this->controller(1)->index();

            self::assertSame(1, $this->rendered['total'], $key);
            self::assertSame($key === 'date_from' ? [2] : [1], array_column($this->rendered['orders'], 'id'));
            self::assertSame($date, $this->rendered[$key]);
        }
    }

    public function testIndexIgnoresInvalidCalendarDatesAndUnsupportedDateValues(): void
    {
        $invalidDates = ['', '2026-02-30', '2026-13-01', '2026-2-01', '0000-12-01',
            '2026-12-01 09:00:00', ['2026-12-01'], "2026-12-01\0"];

        foreach (['date_from', 'date_to'] as $key) {
            foreach ($invalidDates as $date) {
                $this->request([$key => $date]);
                $this->controller(1)->index();

                self::assertNull($this->rendered[$key]);
                self::assertSame(2, $this->rendered['total']);
                self::assertSame([2, 1], array_column($this->rendered['orders'], 'id'));
            }
        }
    }

    public function testIndexPaginatesUsingTheCombinedStatusAndDateFilters(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->db->exec("INSERT INTO orders (client_id, user_id, status, total, ordered_at)
                VALUES (1, 1, 'draft', 0, '2026-12-05 09:00:00')");
        }

        $this->request([
            'status' => 'draft', 'date_from' => '2026-12-02', 'date_to' => '2026-12-05', 'page' => '99',
        ]);
        $this->controller(1)->index();

        self::assertSame(11, $this->rendered['total']);
        self::assertSame(2, $this->rendered['total_pages']);
        self::assertSame(2, $this->rendered['page']);
        self::assertSame(11, $this->rendered['first']);
        self::assertSame(11, $this->rendered['last']);
        self::assertSame([4], array_column($this->rendered['orders'], 'id'));
    }

    public function testIndexSearchesOrderNumbersAndClientNamesIncludingArchivedClients(): void
    {
        $cases = [
            ['Rasoa', [1]], ['1', [1]], ['Ancien', [2]], ['2', [2]],
            ['Andry', []], ['3', []], ['Introuvable', []],
        ];
        foreach ($cases as [$search, $expectedIds]) {
            $this->request(['q' => $search]);
            $this->controller(1)->index();

            self::assertSame(count($expectedIds), $this->rendered['total'], $search);
            self::assertSame($expectedIds, array_column($this->rendered['orders'], 'id'), $search);
            self::assertSame($search, $this->rendered['q']);
        }
    }

    public function testIndexCombinesSearchWithStatusAndBothDateBoundaries(): void
    {
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (4, 1, 1, 'draft', 0, '2026-12-02 00:00:00'),
            (5, 1, 1, 'validated', 0, '2026-12-02 09:00:00'),
            (6, 2, 1, 'draft', 0, '2026-12-02 10:00:00'),
            (7, 1, 1, 'draft', 0, '2026-12-03 00:00:00'),
            (8, 1, 1, 'draft', 0, '2026-12-02 23:59:59')");
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-03 00:00:00' WHERE id = 8");
        $this->request([
            'q' => 'Rasoa', 'status' => 'draft', 'date_from' => '2026-12-02', 'date_to' => '2026-12-02',
        ]);
        $this->controller(1)->index();

        self::assertSame(1, $this->rendered['total']);
        self::assertSame([4], array_column($this->rendered['orders'], 'id'));
    }

    public function testIndexCountsAndPaginatesOnlyOrdersMatchingAllSearchCriteria(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->db->exec("INSERT INTO orders (client_id, user_id, status, total, ordered_at)
                VALUES (1, 1, 'draft', 0, '2026-12-05 09:00:00')");
        }
        $this->db->exec("INSERT INTO orders (client_id, user_id, status, total, ordered_at)
            VALUES (2, 1, 'draft', 0, '2026-12-05 09:00:00')");
        $this->request([
            'q' => 'Rasoa', 'status' => 'draft', 'date_from' => '2026-12-02', 'date_to' => '2026-12-05', 'page' => '99',
        ]);
        $this->controller(1)->index();

        self::assertSame(11, $this->rendered['total']);
        self::assertSame(2, $this->rendered['total_pages']);
        self::assertSame(2, $this->rendered['page']);
        self::assertSame(11, $this->rendered['first']);
        self::assertSame(11, $this->rendered['last']);
        self::assertSame([4], array_column($this->rendered['orders'], 'id'));
    }

    public function testIndexTreatsQuotedSearchTextAsData(): void
    {
        $this->db->exec("INSERT INTO clients (name) VALUES ('O''Neil')");
        $this->db->exec("INSERT INTO orders (client_id, user_id, status, total, ordered_at)
            VALUES (4, 1, 'draft', 0, '2026-12-04 09:00:00')");

        $this->request(['q' => "O'Neil"]);
        $this->controller(1)->index();
        self::assertSame(1, $this->rendered['total']);
        self::assertSame([4], array_column($this->rendered['orders'], 'id'));

        $this->request(['q' => "' OR 1=1 --"]);
        $this->controller(1)->index();
        self::assertSame(0, $this->rendered['total']);
        self::assertSame([], $this->rendered['orders']);
    }

    public function testIndexSortsEveryOrderColumnInBothDirections(): void
    {
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (4, 2, 1, 'cancelled', 50, '2026-12-04 09:00:00'),
            (5, 1, 2, 'delivered', 700, '2026-11-30 09:00:00')");
        $this->db->exec("INSERT INTO order_lines (order_id, product_id, quantity, unit_price, line_total) VALUES
            (5, 1, 1, 300, 300), (5, 2, 1, 300, 300), (5, 3, 1, 100, 100)");

        $cases = [
            ['id', 'asc', [1, 2, 4, 5]], ['id', 'desc', [5, 4, 2, 1]],
            ['ordered_at', 'asc', [5, 1, 2, 4]], ['ordered_at', 'desc', [4, 2, 1, 5]],
            ['client_name', 'asc', [2, 4, 5, 1]], ['client_name', 'desc', [5, 1, 4, 2]],
            ['author_name', 'asc', [4, 2, 5, 1]], ['author_name', 'desc', [5, 1, 4, 2]],
            ['status', 'asc', [4, 5, 1, 2]], ['status', 'desc', [2, 1, 5, 4]],
            ['line_count', 'asc', [4, 2, 1, 5]], ['line_count', 'desc', [5, 1, 2, 4]],
            ['total', 'asc', [4, 2, 5, 1]], ['total', 'desc', [1, 5, 2, 4]],
        ];
        foreach ($cases as [$sort, $direction, $expectedIds]) {
            $this->request(['sort' => $sort, 'direction' => $direction]);
            $this->controller(1)->index();

            self::assertSame($expectedIds, array_column($this->rendered['orders'], 'id'), $sort . ' ' . $direction);
            self::assertSame(4, $this->rendered['total']);
            self::assertSame($sort, $this->rendered['sort']);
            self::assertSame($direction, $this->rendered['direction']);
        }
    }

    public function testIndexSortsAllMatchingOrdersBeforePagination(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->db->exec("INSERT INTO orders (client_id, user_id, status, total, ordered_at)
                VALUES (1, 1, 'draft', $i, '2026-12-05 09:00:00')");
        }
        $this->db->exec("INSERT INTO orders (client_id, user_id, status, total, ordered_at)
            VALUES (2, 1, 'draft', 0, '2026-12-05 09:00:00')");
        $this->request([
            'q' => 'Rasoa', 'status' => 'draft', 'date_from' => '2026-12-05', 'date_to' => '2026-12-05',
            'sort' => 'total', 'direction' => 'asc', 'page' => '2',
        ]);
        $this->controller(1)->index();

        self::assertSame(11, $this->rendered['total']);
        self::assertSame(2, $this->rendered['total_pages']);
        self::assertSame(2, $this->rendered['page']);
        self::assertSame([14], array_column($this->rendered['orders'], 'id'));
    }

    public function testIndexFallsBackToDefaultSortingForUnsupportedParameters(): void
    {
        $cases = [
            ['sort' => 'total DESC; DROP TABLE orders', 'direction' => 'asc; DROP TABLE orders'],
            ['sort' => ['total'], 'direction' => ['asc']],
        ];
        foreach ($cases as $query) {
            $this->request($query);
            $this->controller(1)->index();

            self::assertSame('ordered_at', $this->rendered['sort']);
            self::assertSame('desc', $this->rendered['direction']);
            self::assertSame(2, $this->rendered['total']);
            self::assertSame([2, 1], array_column($this->rendered['orders'], 'id'));
        }
    }

    public function testShowGivesLinesWithProductNamesInOneQuery(): void
    {
        $this->controller(2)->show('1');

        self::assertSame('orders/show', $this->template);
        self::assertSame(1, (int) $this->rendered['order']['id']);
        self::assertSame('Rasoa', $this->rendered['client_name']);
        self::assertSame(['Cahier', 'Ancien crayon'], array_column($this->rendered['lines'], 'product_name'),
            'a product deleted after the order keeps its name on the line');
        self::assertSame('400', (string) $this->rendered['lines'][0]['unit_price'], 'the price stored in the line, not today\'s price');
        self::assertTrue($this->rendered['can_edit'], 'its author can edit a draft');
        self::assertSame([], $this->rendered['status_history']);
    }

    public function testShowMarksAnArchivedClient(): void
    {
        $this->controller(1)->show('2');

        self::assertTrue($this->rendered['client_info']['archived']);
        self::assertSame('Ancien', $this->rendered['client_name']);
    }

    public function testShowRendersHistoryWithTheActorInChronologicalOrder(): void
    {
        $this->db->exec("INSERT INTO order_status_history (order_id, old_status, new_status, user_id, created_at) VALUES
            (1, 'draft', 'validated', 2, '2026-12-11 10:00:00'),
            (1, 'validated', 'delivered', 1, '2026-12-11 11:00:00')");
        $this->controller(2)->show('1');
        self::assertSame(['validated', 'delivered'], array_column($this->rendered['status_history'], 'new_status'));
        self::assertSame(['Vendeur', 'Hery'], array_column($this->rendered['status_history'], 'user_name'));
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $html = $twig->render('orders/show.twig', $this->rendered + ['base_url' => '/', 'csp_nonce' => 'nonce', 'authenticated' => false, 'form_csrf' => 'csrf', 'permissions' => []]);
        self::assertStringContainsString('Historique des statuts', $html);
        self::assertStringContainsString('11/12/2026 10:00:00', $html);
        self::assertStringContainsString('Vendeur (n° 2)', $html);
    }

    public function testMissingOrDeletedOrderGetsThe404Page(): void
    {
        foreach (['999', '3'] as $id) {
            $this->response = new Response();
            $this->controller(1)->show($id);
            self::assertSame(404, $this->response->status(), $id);
            self::assertSame('errors/not_found', $this->template);
            self::assertSame('commandes', $this->rendered['back_path']);
        }
    }

    public function testSavingAnOrderKeepsItsListContextOnTheDetailPage(): void
    {
        $this->request([], ['return_to' => 'commandes?status=draft&page=2',
            'lines' => [['product_id' => '2', 'quantity' => '2']]]);
        $this->controller(2)->update(1);
        self::assertSame(303, $this->response->status());
        self::assertSame('/commandes/1?return_to=commandes%3Fstatus%3Ddraft%26page%3D2', $this->response->getHeader('Location'));
    }

    public function testCreateOffersActiveClientsAndProductsByName(): void
    {
        $this->controller(2)->create();

        self::assertSame('orders/create', $this->template);
        self::assertSame(['Andry', 'Rasoa'], array_column($this->rendered['clients'], 'name'));
        self::assertSame(['Cahier', 'Stylo'], array_column($this->rendered['products'], 'name'));
        self::assertSame([], $this->rendered['price_snapshots']);
    }

    public function testStoreAssociatesErrorsWithTheClientAndSpecificLineFieldsAndKeepsInput(): void
    {
        $rows = [
            ['product_id' => '1', 'quantity' => '0'],
            ['product_id' => '999', 'quantity' => '3'],
            ['product_id' => '2', 'quantity' => '4'],
        ];
        $this->request([], ['action' => 'save', 'client_id' => '', 'lines' => $rows]);
        $this->controller(2)->store();

        self::assertSame(422, $this->response->status());
        self::assertSame('orders/create', $this->template);
        self::assertSame('', $this->rendered['client_id']);
        self::assertSame($rows, $this->rendered['lines']);
        self::assertSame(['client_id', 'lines.0.quantity', 'lines.1.product_id'], array_keys($this->rendered['field_errors']));
        self::assertSame(array_values($this->rendered['field_errors']), $this->rendered['errors']);
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines'));
    }

    public function testStoreAssociatesDuplicateProductErrorWithTheRepeatedLine(): void
    {
        $rows = [['product_id' => '1', 'quantity' => '1'], ['product_id' => '1', 'quantity' => '2']];
        $this->request([], ['action' => 'save', 'client_id' => '1', 'lines' => $rows]);
        $this->controller(2)->store();

        self::assertSame(422, $this->response->status());
        self::assertSame(['lines.1.product_id'], array_keys($this->rendered['field_errors']));
        self::assertSame($rows, $this->rendered['lines']);
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
    }

    public function testStoreShowsTheLineCountErrorBesideTheLinesSection(): void
    {
        $this->request([], ['action' => 'save', 'client_id' => '1', 'lines' => []]);
        $this->controller(2)->store();

        self::assertSame(422, $this->response->status());
        self::assertSame(['lines'], array_keys($this->rendered['field_errors']));
        self::assertSame(array_values($this->rendered['field_errors']), $this->rendered['errors']);
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
    }

    public function testUpdateKeepsInvalidInputAndTheStoredOrderUnchanged(): void
    {
        $rows = [['product_id' => '2', 'quantity' => '0'], ['product_id' => '3', 'quantity' => '3']];
        $this->request([], ['action' => 'save', 'lines' => $rows]);
        $this->controller(2)->update('1');

        self::assertSame(422, $this->response->status());
        self::assertTrue($this->rendered['editing']);
        self::assertSame($rows, $this->rendered['lines']);
        self::assertSame(['lines.0.quantity'], array_keys($this->rendered['field_errors']));
        self::assertSame(1100, (int) $this->db->fetchField('SELECT total FROM orders WHERE id = 1'));
        self::assertSame(2, (int) $this->db->fetchField('SELECT quantity FROM order_lines WHERE id = 1'));
    }

    public function testEditKeepsStoredPricesAndDeletedProductsOfTheOrder(): void
    {
        $this->controller(2)->edit('1');

        self::assertSame('orders/create', $this->template);
        self::assertTrue($this->rendered['editing']);
        self::assertSame('Rasoa', $this->rendered['client_name']);
        self::assertSame([2 => '400', 3 => '100'], $this->rendered['price_snapshots']);
        self::assertSame(['Cahier', 'Stylo', 'Ancien crayon'], array_column($this->rendered['products'], 'name'));
        self::assertSame([['product_id' => '2', 'quantity' => '2'], ['product_id' => '3', 'quantity' => '3']], $this->rendered['lines']);
    }

    public function testStatusErrorsAreRenderedBesideAvailableActionsAndRemainVisibleForFinalOrders(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $globals = ['base_url' => '/', 'csp_nonce' => 'n', 'authenticated' => true, 'logout_csrf' => 't', 'form_csrf' => 't',
            'permissions' => (new Permissions())->forRole('user'), 'current_user' => null];
        foreach (['draft' => 'delivered', 'cancelled' => 'validated'] as $status => $target) {
            $this->db->runQuery('UPDATE orders SET status = ? WHERE id = 1', [$status]);
            $this->request([], ['status' => $target]);
            $this->controller(2)->changeStatus('1');
            self::assertSame(409, $this->response->status());
            self::assertSame('orders/show', $this->template);
            self::assertNotSame('', $this->rendered['status_error']);
            self::assertSame($status, $this->db->fetchField('SELECT status FROM orders WHERE id = 1'));
            $html = $twig->render('orders/show.twig', $globals + $this->rendered);
            $document = new \DOMDocument();
            $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            self::assertSame(1.0, $xpath->evaluate('count(//div[@role="alert"])'));
            if ($status === 'draft') {
                self::assertSame(1.0, $xpath->evaluate('count(//*[@id="status-error"]/../div//button[@aria-describedby="status-error"])'));
            } else {
                self::assertSame([], $this->rendered['status_actions']);
                self::assertStringContainsString('Ce changement de statut', $html);
            }
        }
    }

    public function testControllerOutputRendersInTheRealTemplates(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $globals = ['base_url' => '/', 'csp_nonce' => 'n', 'authenticated' => true, 'logout_csrf' => 't', 'form_csrf' => 't',
            'permissions' => (new Permissions())->forRole('manager'), 'current_user' => null];
        $pages = [['index', [], 'orders/index'], ['show', ['1'], 'orders/show'], ['show', ['2'], 'orders/show'],
            ['create', [], 'orders/create'], ['edit', ['1'], 'orders/create']];
        foreach ($pages as [$action, $args, $template]) {
            $this->controller(1)->{$action}(...$args);
            $html = $twig->render($template . '.twig', $globals + $this->rendered);
            self::assertStringContainsString('Commande', $html, $template);
        }
    }
    public function testJsonCreationAndRetryReturnTheSameOrder(): void
    {
        $payloads = [];
        $this->app->map('json', static function (array $payload, int $status = 200) use (&$payloads): void {
            $payloads[] = [$status, $payload];
        });
        $data = ['_response' => 'json', 'action' => 'save', 'client_id' => '1',
            'lines' => [['product_id' => '1', 'quantity' => '2']]];
        $this->request([], $data);
        $controller = $this->controller(2);
        $controller->store();
        $controller->store();
        self::assertSame($payloads[0], $payloads[1]);
        self::assertSame(200, $payloads[0][0]);
        self::assertTrue($payloads[0][1]['ok']);
        self::assertSame(4, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
        $this->request([], array_replace($data, ['client_id' => '2']));
        $controller->store();
        self::assertSame(409, $payloads[2][0]);
    }

    public function testJsonValidationAndMissingKeyNeverCreateAnOrder(): void
    {
        $payloads = [];
        $this->app->map('json', static function (array $payload, int $status = 200) use (&$payloads): void {
            $payloads[] = [$status, $payload];
        });
        $data = ['_response' => 'json', 'client_id' => '1', 'lines' => [['product_id' => '1', 'quantity' => '0']]];
        $this->request([], $data);
        $controller = $this->controller(2);
        $controller->store();
        self::assertSame(422, $payloads[0][0]);
        self::assertArrayHasKey('lines.0.quantity', $payloads[0][1]['field_errors']);
        $this->request([], $data + ['request_key' => '']);
        $controller->store();
        self::assertSame(422, $payloads[1][0]);
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
    }

}
