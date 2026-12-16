<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\Api\V2\ApiResponderV2;
use App\Controller\Api\V2\OrderControllerV2;
use App\Utils\ArchiveManager;
use App\Utils\AuditLogger;
use App\Utils\Config;
use App\Utils\OrderCreator;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArchiveFixture;

class OrderControllerV2Test extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var Engine */
    private $app;
    /** @var Response */
    private $response;
    /** @var Config */
    private $config;
    /** @var mixed */
    private $payload;
    /** @var int|null */
    private $status;

    protected function setUp(): void
    {
        $this->db = ArchiveFixture::database();
        $this->db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at, deleted_at)
            VALUES (5, 1, 3, 'draft', 0, '2026-12-05 12:00:00', '2026-12-06 12:00:00')");
        $this->app = new Engine();
        $this->response = new Response();
        $this->config = new Config(['api' => ['user_id' => 2], 'app' => ['base_url' => '/shop/']]);
        $this->payload = null;
        $this->status = null;
        $this->app->map('response', function (): Response { return $this->response; });
        $this->app->map('json', function ($payload, int $status = 200): void {
            $this->payload = $payload;
            $this->status = $status;
        });
        $this->request();
    }

    /** @param array<string, mixed> $query */
    private function request(array $query = [], string $body = '{}'): void
    {
        $request = new class ($query, $body) {
            /** @var array<string, mixed> */
            public $query;
            /** @var string */
            private $body;
            /** @param array<string, mixed> $query */
            public function __construct(array $query, string $body) { $this->query = $query; $this->body = $body; }
            public function getBody(): string { return $this->body; }
        };
        $this->app->map('request', static function () use ($request) { return $request; });
    }

    private function controller(): OrderControllerV2
    {
        $permissions = new Permissions();
        $audit = new AuditLogger($this->db);
        return new OrderControllerV2($this->db, new ApiResponderV2($this->app), $this->app, $this->config,
            new OrderCreator($this->db, $permissions, $audit), new ArchiveManager($this->db, $permissions, $audit));
    }

    public function testListPaginatesWithFilteredTotalAndV2Fields(): void
    {
        $this->request(['page' => '2', 'limite' => '2']);
        $this->controller()->index();
        self::assertSame(200, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame(['data', 'meta'], array_keys($this->payload));
        self::assertSame([2, 1], array_column($this->payload['data'], 'id'));
        self::assertSame(['page' => 2, 'limite' => 2, 'total' => 4], $this->payload['meta']);
        self::assertSame(['valeur' => 100, 'devise' => 'MGA'], $this->payload['data'][0]['montant']);
        self::assertSame('2026-12-02 12:00:00', $this->payload['data'][0]['date_commande']);
        self::assertArrayNotHasKey('date_cmd', $this->payload['data'][0]);

        $this->request(['statut' => 'validated', 'limite' => '1']);
        $this->controller()->index();
        self::assertSame([2], array_column($this->payload['data'], 'id'));
        self::assertSame(['page' => 1, 'limite' => 1, 'total' => 1], $this->payload['meta']);
    }

    public function testDefaultPaginationAndEmptyResults(): void
    {
        $this->controller()->index();
        self::assertIsArray($this->payload);
        self::assertSame(['page' => 1, 'limite' => 10, 'total' => 4], $this->payload['meta']);
        $this->request(['page' => '99']);
        $this->controller()->index();
        self::assertSame([], $this->payload['data']);
        self::assertSame(4, $this->payload['meta']['total']);
        $this->db->exec('UPDATE orders SET deleted_at = CURRENT_TIMESTAMP');
        $this->request();
        $this->controller()->index();
        self::assertSame(200, $this->status);
        self::assertSame(['data' => [], 'meta' => ['page' => 1, 'limite' => 10, 'total' => 0]], $this->payload);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidQueries(): array
    {
        return [
            'zero page' => [['page' => '0'], 'page'],
            'negative page' => [['page' => '-1'], 'page'],
            'overflow' => [['page' => (string) PHP_INT_MAX], 'page'],
            'text page' => [['page' => 'abc'], 'page'],
            'array page' => [['page' => ['1']], 'page'],
            'zero limit' => [['limite' => '0'], 'limite'],
            'large limit' => [['limite' => '101'], 'limite'],
            'float limit' => [['limite' => '1.5'], 'limite'],
            'array limit' => [['limite' => ['10']], 'limite'],
            'unknown status' => [['statut' => 'payee'], 'statut'],
            'array status' => [['statut' => ['draft']], 'statut'],
            'sql status' => [['statut' => "draft' OR 1=1 --"], 'statut'],
        ];
    }

    /**
     * @dataProvider invalidQueries
     * @param array<string, mixed> $query
     */
    public function testInvalidQueryReturnsFieldErrors(array $query, string $field): void
    {
        $this->request($query);
        $this->controller()->index();
        self::assertSame(400, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame('VALIDATION', $this->payload['erreur']['code']);
        self::assertArrayHasKey($field, (array) $this->payload['erreur']['champs']);
    }

    public function testShowWrapsDetailAndConvertsLineAmounts(): void
    {
        $this->controller()->show('1');
        self::assertSame(200, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame(['data'], array_keys($this->payload));
        self::assertSame(1, $this->payload['data']['id']);
        self::assertSame(['valeur' => 100, 'devise' => 'MGA'], $this->payload['data']['lignes'][0]['prix_unitaire']);
        self::assertArrayNotHasKey('date_cmd', $this->payload['data']);
    }

    public function testCreateUpdateAndArchiveReuseBusinessServices(): void
    {
        $this->request([], '{"client_id":1,"lines":[{"product_id":2,"quantity":2}]}');
        $this->controller()->store();
        self::assertSame(201, $this->status);
        self::assertIsArray($this->payload);
        $id = (string) $this->payload['data']['id'];
        self::assertSame('/shop/api/v2/commandes/' . $id, $this->response->getHeader('Location'));
        self::assertSame(['valeur' => 400, 'devise' => 'MGA'], $this->payload['data']['montant']);
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history WHERE order_id = ?', [$id]));

        $this->request([], '{"lines":[{"product_id":2,"quantity":3}]}');
        $this->controller()->update($id);
        self::assertSame(200, $this->status);
        self::assertSame(['valeur' => 600, 'devise' => 'MGA'], $this->payload['data']['montant']);
        $this->controller()->destroy($id);
        self::assertSame(204, $this->response->status());
        self::assertSame('', $this->response->getBody());
        self::assertSame('soft_delete', $this->db->fetchField('SELECT action FROM audit_logs'));
        $this->controller()->show($id);
        self::assertSame(404, $this->status);
        self::assertSame('NOT_FOUND', $this->payload['erreur']['code']);
    }

    public function testValidationReturnsAllFieldErrorsAndDoesNotWrite(): void
    {
        $this->request([], '{"client_id":999,"lines":[{"product_id":1,"quantity":-5}]}');
        $this->controller()->store();
        self::assertSame(400, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame('VALIDATION', $this->payload['erreur']['code']);
        $fields = (array) $this->payload['erreur']['champs'];
        self::assertSame(['client_id', 'lines.0.quantity'], array_keys($fields));
        self::assertSame(5, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
        $this->request([], '{"lines":[{"product_id":1,"quantity":-5}]}');
        $this->controller()->update('1');
        self::assertSame(400, $this->status);
        self::assertArrayHasKey('lines.0.quantity', (array) $this->payload['erreur']['champs']);
        self::assertSame(100, (int) $this->db->fetchField('SELECT total FROM orders WHERE id = 1'));
    }

    public function testMalformedJsonAndMissingOrdersHaveStructuredErrors(): void
    {
        $this->request([], '{');
        $this->controller()->store();
        self::assertSame(400, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame('VALIDATION', $this->payload['erreur']['code']);
        self::assertInstanceOf(\stdClass::class, $this->payload['erreur']['champs']);
        foreach (['5', '999'] as $id) {
            $this->controller()->show($id);
            self::assertSame(404, $this->status);
            self::assertSame('NOT_FOUND', $this->payload['erreur']['code']);
            $this->controller()->update($id);
            self::assertSame(404, $this->status);
            $this->controller()->destroy($id);
            self::assertSame(404, $this->status);
        }
    }

    public function testOwnershipVerificationAndConflictsRemainEnforced(): void
    {
        $this->config = new Config(['api' => ['user_id' => 5]]);
        $this->request([], '{"lines":[{"product_id":1,"quantity":2}]}');
        $this->controller()->update('1');
        self::assertSame(403, $this->status);
        self::assertIsArray($this->payload);
        self::assertSame('FORBIDDEN', $this->payload['erreur']['code']);
        $this->config = new Config(['api' => ['user_id' => 2]]);
        $this->controller()->update('2');
        self::assertSame(409, $this->status);
        self::assertSame('CONFLICT', $this->payload['erreur']['code']);
        $this->db->exec('UPDATE users SET email_verified_at = NULL WHERE id = 2');
        $this->controller()->store();
        self::assertSame(403, $this->status);
        $this->config = new Config([]);
        $this->controller()->store();
        self::assertSame(503, $this->status);
        self::assertSame('UNAVAILABLE', $this->payload['erreur']['code']);
    }
}
