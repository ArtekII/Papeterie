<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ProductController;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs the controller against a real in-memory SQLite database, so the
 * queries written in the Product and Category models are exercised too.
 */
class ProductControllerTest extends TestCase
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
    /** @var string|null */
    private $redirectedTo;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = file_get_contents(__DIR__ . '/../../migrations/20261208092844_create_papeterie_schema.sql');
        self::assertIsString($schema);
        $this->db->exec($schema);
        $this->db->exec("INSERT INTO categories (name) VALUES ('Ecriture'), ('Cahiers'), ('Archives')");
        $this->db->exec("UPDATE categories SET deleted_at = '2026-01-01 00:00:00' WHERE name = 'Archives'");
        $this->db->exec("INSERT INTO products (category_id, name, price, stock) VALUES
            (2, 'Cahier 96 pages', 1200, 300), (1, 'Stylo bleu', 300, 200), (1, 'Ancien stylo', 100, 0)");
        $this->db->exec("UPDATE products SET deleted_at = '2026-01-01 00:00:00' WHERE name = 'Ancien stylo'");

        $this->app = new Engine();
        $this->app->set('flight.base_url', '/');
        $this->response = new Response();
        $this->app->map('response', function (): Response {
            return $this->response;
        });
        $this->app->map('render', function (string $template, array $data = []): void {
            $this->template = $template;
            $this->rendered = $data;
        });
        $this->app->map('redirect', function (string $url): void {
            $this->redirectedTo = $url;
        });
        $this->request([], []);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $data
     */
    private function request(array $query, array $data): void
    {
        $request = new class ($query, $data) {
            /** @var array<string, string> */
            public $query;
            /** @var object */
            public $data;
            /**
             * @param array<string, string> $query
             * @param array<string, string> $data
             */
            public function __construct(array $query, array $data)
            {
                $this->query = $query;
                $this->data = (object) $data;
            }
        };
        $this->app->map('request', static function () use ($request) {
            return $request;
        });
    }

    private function controller(): ProductController
    {
        return new ProductController($this->app, $this->db);
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $row = $this->db->fetchRow('SELECT * FROM products WHERE id = ?', [$id]);
        self::assertNotNull($row, "row $id exists");
        return $row->getData();
    }

    /** @return array<string, string> */
    private function validInput(): array
    {
        return ['name' => 'Gomme', 'category_id' => '1', 'description' => 'Blanche', 'price' => '150,50', 'stock' => '40'];
    }

    public function testIndexListsActiveProductsWithTheirCategory(): void
    {
        $this->controller()->index();

        self::assertSame('products/index', $this->template);
        self::assertSame(2, $this->rendered['total']);
        $products = $this->rendered['products'];
        self::assertSame(['Stylo bleu', 'Cahier 96 pages'], array_map(static function (array $p): string {
            return $p['name'];
        }, $products), 'newest first, deleted product hidden');
        self::assertSame('Ecriture', $products[0]['category_name']);
    }

    public function testShowRendersProductWithCategory(): void
    {
        $this->controller()->show('1');

        self::assertSame('products/show', $this->template);
        self::assertSame('Cahier 96 pages', $this->rendered['product']['name']);
        self::assertSame('Cahiers', $this->rendered['product']['category_name']);
    }

    public function testMissingOrDeletedProductGetsThe404Page(): void
    {
        foreach (['show', 'edit', 'update'] as $action) {
            foreach (['999', '3'] as $id) {
                $this->response = new Response();
                $this->template = '';
                $this->controller()->{$action}($id);
                self::assertSame(404, $this->response->status(), "$action($id)");
                self::assertSame('errors/not_found', $this->template, "$action($id)");
                self::assertSame('produits', $this->rendered['back_path']);
            }
        }
    }

    public function testCreateOffersOnlyActiveCategoriesByName(): void
    {
        $this->controller()->create();

        self::assertSame('products/form', $this->template);
        self::assertSame('0', $this->rendered['product']['stock']);
        self::assertSame(['Cahiers', 'Ecriture'], array_map(static function (array $c): string {
            return $c['name'];
        }, $this->rendered['categories']));
    }

    public function testStoreInvalidRendersErrors(): void
    {
        $this->request([], ['name' => '', 'category_id' => '', 'description' => '', 'price' => 'abc', 'stock' => '-1']);
        $this->controller()->store();

        self::assertSame(422, $this->response->status());
        self::assertSame(['name', 'category_id', 'price', 'stock'], array_keys($this->rendered['errors']));
        self::assertSame('abc', $this->rendered['product']['price'], 'input is kept');
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM products'));
    }

    public function testStoreRejectsADeletedOrUnknownCategory(): void
    {
        foreach (['3', '42'] as $category) {
            $this->request([], ['category_id' => $category] + $this->validInput());
            $this->controller()->store();
            self::assertSame('La catégorie sélectionnée est introuvable.', $this->rendered['errors']['category_id']);
        }
    }

    public function testStoreEnforcesHtmlTextLengthsAndTheStockMaximum(): void
    {
        $this->request([], [
            'name' => str_repeat('😀', 76), 'description' => str_repeat('😀', 501), 'stock' => '2147483648',
        ] + $this->validInput());
        $this->controller()->store();

        self::assertSame(422, $this->response->status());
        self::assertSame(['name', 'stock', 'description'], array_keys($this->rendered['errors']));
        self::assertSame('2147483648', $this->rendered['product']['stock']);
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM products'));
    }

    public function testSaveReturnsToTheFilteredListWithAGetRedirect(): void
    {
        $this->request([], $this->validInput() + ['return_to' => 'produits?category_id=1&sort=price&direction=asc&page=2']);
        $this->controller()->store();
        self::assertSame('/produits?category_id=1&sort=price&direction=asc&page=2', $this->redirectedTo);
        self::assertSame(303, $this->response->status());
    }

    public function testStoreValidInsertsAndRedirects(): void
    {
        $this->request([], $this->validInput());
        $this->controller()->store();

        self::assertSame('/produits', $this->redirectedTo);
        $row = $this->row(4);
        self::assertSame('Gomme', $row['name']);
        self::assertSame(1, (int) $row['category_id']);
        self::assertEqualsWithDelta(150.5, (float) $row['price'], 0.001, 'a comma is accepted as decimal separator');
        self::assertSame(40, (int) $row['stock']);
        self::assertNotNull($row['created_at']);
        self::assertNotNull($row['updated_at']);
    }

    public function testEditRendersFormWithProduct(): void
    {
        $this->controller()->edit('2');

        self::assertSame('edit', $this->rendered['mode']);
        self::assertSame(2, $this->rendered['product']['id']);
        self::assertSame('1', $this->rendered['product']['category_id']);
        self::assertSame('300', $this->rendered['product']['price']);
    }

    public function testUpdateInvalidRendersErrors(): void
    {
        $this->request([], ['stock' => 'beaucoup'] + $this->validInput());
        $this->controller()->update('2');

        self::assertSame(422, $this->response->status());
        self::assertSame(['stock'], array_keys($this->rendered['errors']));
        self::assertSame('Stylo bleu', $this->row(2)['name']);
    }

    public function testUpdateValidSavesAndRedirects(): void
    {
        $this->request([], ['name' => 'Stylo rouge', 'category_id' => '1', 'description' => '', 'price' => '350', 'stock' => '20']);
        $this->controller()->update('2');

        self::assertSame('/produits', $this->redirectedTo);
        $row = $this->row(2);
        self::assertSame('Stylo rouge', $row['name']);
        self::assertNull($row['description']);
        self::assertSame(20, (int) $row['stock']);
        self::assertNotNull($row['updated_at']);
    }

    public function testControllerOutputRendersInTheRealTemplates(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $globals = ['base_url' => '/', 'csp_nonce' => 'n', 'authenticated' => true, 'logout_csrf' => 't', 'form_csrf' => 't',
            'permissions' => (new \App\Utils\Permissions())->forRole('manager'), 'current_user' => null];
        $pages = [['index', [], 'products/index'], ['show', ['2'], 'products/show'], ['edit', ['2'], 'products/form'], ['create', [], 'products/form']];
        foreach ($pages as [$action, $args, $template]) {
            $this->controller()->{$action}(...$args);
            $html = $twig->render($template . '.twig', $globals + $this->rendered);
            self::assertStringContainsString('Ecriture', $html, $template . ' (product 2 has no description)');
        }
    }

    public function testIndexCombinesSearchAndCategory(): void
{
    $this->db->exec(
        "UPDATE products SET description = 'Compatible stylo'
         WHERE name = 'Cahier 96 pages'"
    );

    $this->request(['q' => 'stylo', 'category_id' => '1'], []);
    $this->controller()->index();

    self::assertSame(1, $this->rendered['total']);
    self::assertSame(
        ['Stylo bleu'],
        array_column($this->rendered['products'], 'name')
    );
}

    public function testIndexFiltersByMaximumStock(): void
    {
        $this->db->exec("INSERT INTO products (category_id, name, price, stock) VALUES (2, 'Crayon', 100, 5)");

        $this->request(['stock_max' => '10'], []);
        $this->controller()->index();

        self::assertSame(1, $this->rendered['total']);
        self::assertSame(['Crayon'], array_column($this->rendered['products'], 'name'));
        self::assertSame(10, $this->rendered['stock_max']);

        $this->request(['stock_max' => '0'], []);
        $this->controller()->index();
        self::assertSame(0, $this->rendered['total'], 'zero is a valid threshold and excludes every product with stock > 0');
        self::assertSame(0, $this->rendered['stock_max']);

        foreach (['abc', '-1', '1.5'] as $invalid) {
            $this->request(['stock_max' => $invalid], []);
            $this->controller()->index();
            self::assertSame(3, $this->rendered['total'], "$invalid is ignored");
            self::assertNull($this->rendered['stock_max']);
        }
    }

    public function testIndexSortsBeforePagination(): void
{
    for ($i = 1; $i <= 11; $i++) {
        $this->db->exec(
            "INSERT INTO products (category_id, name, price, stock)
             VALUES (1, 'Produit $i', $i, 1)"
        );
    }

    $this->request([
        'sort' => 'price',
        'direction' => 'asc',
        'page' => '2',
    ], []);

    $this->controller()->index();

    self::assertSame(13, $this->rendered['total']);
    self::assertSame(
        ['Produit 11', 'Stylo bleu', 'Cahier 96 pages'],
        array_column($this->rendered['products'], 'name')
    );
}
}
