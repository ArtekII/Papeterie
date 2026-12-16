<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\Api\ApiResponder;
use App\Controller\Api\V1\OrderControllerV1;
use App\Utils\ArchiveManager;
use App\Utils\AuditLogger;
use App\Utils\Config;
use App\Utils\OrderCreator;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use PDO;
use PHPUnit\Framework\TestCase;

class OrderControllerV1Test extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var Engine */
    private $app;
    /** @var mixed */
    private $payload;
    /** @var int|null */
    private $status;
    /** @var Response */
    private $response;
    /** @var Config */
    private $config;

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
            (1, 'Stylo', 300, 10), (1, 'Cahier', 500, 10)");
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (1, 1, 2, 'draft', 1100, '2026-12-01 09:00:00'),
            (2, 3, 1, 'validated', 300, '2026-12-02 09:00:00'),
            (3, 2, 1, 'draft', 0, '2026-12-03 09:00:00')");
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-04 00:00:00' WHERE id = 3");
        $this->db->exec("INSERT INTO order_lines (order_id, product_id, quantity, unit_price, line_total) VALUES
            (1, 2, 2, 400, 800), (1, 1, 1, 300, 300), (2, 1, 1, 300, 300)");
        $this->db->exec('UPDATE users SET email_verified_at = CURRENT_TIMESTAMP');

        $this->payload = null;
        $this->status = null;
        $this->app = new Engine();
        $this->response = new Response();
        $this->config = new Config(['api' => ['user_id' => 1]]);
        $this->app->map('response', function (): Response {
            return $this->response;
        });
        $this->app->map('json', function ($payload, int $status = 200): void {
            $this->payload = $payload;
            $this->status = $status;
        });
    }

    private function controller(): OrderControllerV1
    {
        $permissions = new Permissions();
        $audit = new AuditLogger($this->db);
        return new OrderControllerV1(
            $this->db,
            new ApiResponder($this->app),
            $this->app,
            $this->config,
            new OrderCreator($this->db, $permissions, $audit),
            new ArchiveManager($this->db, $permissions, $audit)
        );
    }

    private function body(string $body): void
    {
        $request = new class ($body) {
            /** @var string */
            private $body;

            public function __construct(string $body) { $this->body = $body; }
            public function getBody(): string { return $this->body; }
        };
        $this->app->map('request', static function () use ($request) { return $request; });
    }

    public function testIndexReturnsActiveOrdersWithV1Fields(): void
    {
        $this->controller()->index();

        self::assertSame(200, $this->status);
        self::assertIsArray($this->payload);
        $orders = $this->payload;
        self::assertSame([2, 1], array_map(static function (array $order): int {
            return (int) $order['id'];
        }, $orders));
        self::assertSame(['id', 'client', 'auteur', 'date_cmd', 'statut', 'lignes', 'montant'], array_keys($orders[0]));
        self::assertSame('Ancien', $orders[0]['client']);
        self::assertSame('Hery', $orders[0]['auteur']);
        self::assertSame('2026-12-02 09:00:00', $orders[0]['date_cmd']);
        self::assertSame('validated', $orders[0]['statut']);
        self::assertSame(300, $orders[0]['montant']);
        self::assertSame(1100, $orders[1]['montant']);
    }

    public function testIndexReturnsEmptyJsonArrayWhenNoActiveOrder(): void
    {
        $this->db->exec("UPDATE orders SET deleted_at = '2026-12-05 00:00:00'");

        $this->controller()->index();

        self::assertSame(200, $this->status);
        self::assertSame([], $this->payload);
    }

    public function testShowReturnsOneOrderWithItsLines(): void
    {
        $this->controller()->show('1');

        self::assertSame(200, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame(1, $this->payload['id']);
        self::assertSame('Rasoa', $this->payload['client']);
        self::assertSame('Vendeur', $this->payload['auteur']);
        self::assertSame(2, count($this->payload['lignes']));
        self::assertSame('Cahier', $this->payload['lignes'][0]['produit']);
        self::assertSame(2, $this->payload['lignes'][0]['quantite']);
        self::assertSame(1100, $this->payload['montant']);
    }

    public function testShowReturnsJson404ForMissingOrder(): void
    {
        $this->controller()->show('999');

        self::assertSame(404, $this->status);
        self::assertSame(['erreur' => 'Commande introuvable'], $this->payload);
    }

    public function testStoreCreatesOrderWithServerPricesAndLocation(): void
    {
        $this->config = new Config(['api' => ['user_id' => 2], 'app' => ['base_url' => '/papeterie/']]);
        $this->body('{"client_id":1,"lines":[{"product_id":2,"quantity":3}]}');

        $this->controller()->store();

        self::assertSame(201, $this->status);
        self::assertIsArray($this->payload);
        $id = (int) $this->payload['id'];
        self::assertSame('/papeterie/api/v1/commandes/' . $id, $this->response->getHeader('Location'));
        self::assertSame(1500, $this->payload['montant']);
        self::assertSame('draft', $this->payload['statut']);
        self::assertSame(2, (int) $this->db->fetchField('SELECT user_id FROM orders WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history WHERE order_id = ?', [$id]));
        $this->controller()->show((string) $id);
        self::assertSame(200, $this->status);
        self::assertSame(3, $this->payload['lignes'][0]['quantite']);
    }

    /** @return array<string, array{string}> */
    public static function invalidBodies(): array
    {
        return [
            'malformed' => ['{"client_id":'],
            'empty' => [''],
            'null' => ['null'],
            'array' => ['[]'],
            'scalar' => ['42'],
            'missing fields' => ['{}'],
            'missing client' => ['{"lines":[{"product_id":1,"quantity":1}]}'],
            'invalid client' => ['{"client_id":[],"lines":[]}'],
            'nonexistent client' => ['{"client_id":999,"lines":[{"product_id":1,"quantity":1}]}'],
            'archived client' => ['{"client_id":3,"lines":[{"product_id":1,"quantity":1}]}'],
            'empty lines' => ['{"client_id":1,"lines":[]}'],
            'object lines' => ['{"client_id":1,"lines":{}}'],
            'null line' => ['{"client_id":1,"lines":[null]}'],
            'array line' => ['{"client_id":1,"lines":[[]]}'],
            'invalid product type' => ['{"client_id":1,"lines":[{"product_id":true,"quantity":1}]}'],
            'invalid quantity type' => ['{"client_id":1,"lines":[{"product_id":1,"quantity":1.5}]}'],
            'negative quantity' => ['{"client_id":1,"lines":[{"product_id":1,"quantity":-1}]}'],
            'missing quantity' => ['{"client_id":1,"lines":[{"product_id":1}]}'],
            'missing product' => ['{"client_id":1,"lines":[{"product_id":999,"quantity":1}]}'],
            'duplicate product' => ['{"client_id":1,"lines":[{"product_id":1,"quantity":1},{"product_id":1,"quantity":2}]}'],
            'spoofed author' => ['{"client_id":1,"user_id":2,"lines":[{"product_id":1,"quantity":1}]}'],
            'spoofed price' => ['{"client_id":1,"lines":[{"product_id":1,"quantity":1,"unit_price":1}]}'],
            'spoofed total' => ['{"client_id":1,"montant":1,"lines":[{"product_id":1,"quantity":1}]}'],
        ];
    }

    /** @dataProvider invalidBodies */
    public function testStoreRejectsInvalidInputWithoutWriting(string $body): void
    {
        $this->body($body);

        $this->controller()->store();

        self::assertSame(400, $this->status);
        self::assertIsArray($this->payload);
        self::assertIsString($this->payload['erreur']);
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines'));
        self::assertNull($this->response->getHeader('Location'));
    }

    public function testUpdateReplacesLinesWithExistingPriceSnapshot(): void
    {
        $this->config = new Config(['api' => ['user_id' => 2]]);
        $this->body('{"lines":[{"product_id":2,"quantity":3}]}');

        $this->controller()->update('1');

        self::assertSame(200, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame(1200, $this->payload['montant']);
        self::assertCount(1, $this->payload['lignes']);
        self::assertSame(400, $this->payload['lignes'][0]['prix_unitaire']);
        self::assertSame(1, (int) $this->db->fetchField('SELECT client_id FROM orders WHERE id = 1'));
    }

    /** @return array<string, array{string, int}> */
    public static function nonEditableOrders(): array
    {
        return ['missing' => ['999', 404], 'archived' => ['3', 404], 'validated' => ['2', 409]];
    }

    /** @dataProvider nonEditableOrders */
    public function testUpdateRejectsMissingArchivedAndNonDraftOrders(string $id, int $code): void
    {
        $this->body('{"lines":[{"product_id":1,"quantity":2}]}');
        $this->controller()->update($id);
        self::assertSame($code, $this->status);
    }

    public function testSellerCannotUpdateAnotherSellersOrder(): void
    {
        $this->db->exec('UPDATE orders SET user_id = 1 WHERE id = 1');
        $this->config = new Config(['api' => ['user_id' => 2]]);
        $this->body('{"lines":[{"product_id":1,"quantity":2}]}');
        $this->controller()->update('1');
        self::assertSame(403, $this->status);
        self::assertSame(1100, (int) $this->db->fetchField('SELECT total FROM orders WHERE id = 1'));
    }

    public function testUpdateValidationRollsBackAllChanges(): void
    {
        $this->body('{"lines":[{"product_id":2,"quantity":-1}]}');
        $this->controller()->update('1');
        self::assertSame(400, $this->status);
        self::assertSame(1100, (int) $this->db->fetchField('SELECT total FROM orders WHERE id = 1'));
        self::assertSame(2, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines WHERE order_id = 1'));
        self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM audit_logs'));
    }

    public function testUpdateRejectsMalformedJsonAndImmutableClient(): void
    {
        foreach (['{', '{"client_id":2,"lines":[{"product_id":1,"quantity":1}]}'] as $body) {
            $this->body($body);
            $this->controller()->update('1');
            self::assertSame(400, $this->status);
        }
        self::assertSame(1, (int) $this->db->fetchField('SELECT client_id FROM orders WHERE id = 1'));
    }

    public function testDeleteArchivesWithAuditAndNoResponseBody(): void
    {
        $this->response->write('old body');
        $this->controller()->destroy('1');

        self::assertSame(204, $this->response->status());
        self::assertSame('', $this->response->getBody());
        self::assertNull($this->payload);
        self::assertNotNull($this->db->fetchField('SELECT deleted_at FROM orders WHERE id = 1'));
        self::assertSame('soft_delete', $this->db->fetchField('SELECT action FROM audit_logs'));
        self::assertSame(1, (int) $this->db->fetchField('SELECT user_id FROM audit_logs'));
        self::assertSame(2, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines WHERE order_id = 1'));
        $this->controller()->show('1');
        self::assertSame(404, $this->status);
        $this->controller()->destroy('1');
        self::assertSame(404, $this->status);
    }

    public function testDeleteRejectsValidatedAndMissingOrders(): void
    {
        $this->controller()->destroy('2');
        self::assertSame(409, $this->status);
        $this->controller()->destroy('999');
        self::assertSame(404, $this->status);
        self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM audit_logs'));
    }

    public function testSellerCannotDeleteOrders(): void
    {
        $this->config = new Config(['api' => ['user_id' => 2]]);
        $this->controller()->destroy('1');
        self::assertSame(403, $this->status);
        self::assertNull($this->db->fetchField('SELECT deleted_at FROM orders WHERE id = 1'));
    }

    public function testWritesRequireConfiguredActiveVerifiedAccount(): void
    {
        $this->body('{"client_id":1,"lines":[{"product_id":1,"quantity":1}]}');
        foreach ([null, 0, 999, 1] as $actorId) {
            $this->config = new Config(['api' => ['user_id' => $actorId]]);
            if ($actorId === 1) {
                $this->db->exec('UPDATE users SET email_verified_at = NULL WHERE id = 1');
            }
            foreach (['store', 'update', 'destroy'] as $action) {
                $this->controller()->$action('1');
                self::assertSame($actorId === null || $actorId === 0 ? 503 : 403, $this->status);
            }
        }
        $this->db->exec('UPDATE users SET email_verified_at = CURRENT_TIMESTAMP, deleted_at = CURRENT_TIMESTAMP WHERE id = 1');
        $this->controller()->store();
        self::assertSame(403, $this->status);
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
    }

    public function testUnknownRoleCannotWrite(): void
    {
        $this->db->exec("UPDATE users SET role = 'unknown' WHERE id = 1");
        $this->body('{"client_id":1,"lines":[{"product_id":1,"quantity":1}]}');
        foreach (['store', 'update', 'destroy'] as $action) {
            $this->controller()->$action('1');
            self::assertSame(403, $this->status);
        }
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
    }
}
