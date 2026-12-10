<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ClientController;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use flight\Session;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs the controller against a real in-memory SQLite database, so the
 * queries written in the Client model are exercised too.
 */
class ClientControllerTest extends TestCase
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
    /** @var array<string, mixed> */
    private $sessionValues = [];

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = file_get_contents(__DIR__ . '/../../migrations/20261208092844_create_papeterie_schema.sql');
        self::assertIsString($schema);
        $this->db->exec($schema);
        $this->db->exec("INSERT INTO users (name, email, password_hash, role) VALUES ('Hery', 'hery@example.com', 'x', 'manager')");
        $this->db->exec("INSERT INTO clients (name, email, phone) VALUES
            ('Rasoa Voahangy', 'rasoa@mail.mg', '034 12 345 67'),
            ('andry Rajaonarison', 'andry@lycee.mg', NULL),
            ('Ancien client', 'old@mail.mg', NULL)");
        $this->db->exec("UPDATE clients SET deleted_at = '2026-01-01 00:00:00' WHERE name = 'Ancien client'");
        $this->db->exec("INSERT INTO orders (client_id, user_id, status, total) VALUES (1, 1, 'validated', 800), (1, 1, 'draft', 100)");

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

    private function controller(): ClientController
    {
        $session = $this->createMock(Session::class);
        $session->method('get')->willReturnCallback(function (string $key) {
            return $this->sessionValues[$key] ?? null;
        });
        $session->method('set')->willReturnCallback(function (string $key, $value) use ($session): Session {
            $this->sessionValues[$key] = $value;
            return $session;
        });
        $session->method('delete')->willReturnCallback(function (string $key) use ($session): Session {
            unset($this->sessionValues[$key]);
            return $session;
        });

        return new ClientController($this->app, $this->db, $session);
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $row = $this->db->fetchRow('SELECT * FROM clients WHERE id = ?', [$id]);
        self::assertNotNull($row, "row $id exists");
        return $row->getData();
    }

    public function testIndexListsActiveClientsByNameWithOrderCount(): void
    {
        $this->controller()->index();

        self::assertSame('clients/index', $this->template);
        self::assertSame(2, $this->rendered['total']);
        self::assertSame(1, $this->rendered['totalPages']);
        self::assertSame(1, $this->rendered['first']);
        self::assertSame(2, $this->rendered['last']);
        $clients = $this->rendered['clients'];
        self::assertSame(['andry Rajaonarison', 'Rasoa Voahangy'], array_map(static function (array $c): string {
            return $c['name'];
        }, $clients), 'sorted A to Z, case-insensitive, deleted client hidden');
        self::assertSame(2, (int) $clients[1]['order_count']);
    }

    public function testIndexClampsThePageNumber(): void
    {
        $this->request(['page' => '99'], []);
        $this->controller()->index();
        self::assertSame(1, $this->rendered['page']);

        $this->request(['page' => '-3'], []);
        $this->controller()->index();
        self::assertSame(1, $this->rendered['page']);
    }

    public function testShowRendersClient(): void
    {
        $this->controller()->show('1');

        self::assertSame('clients/show', $this->template);
        self::assertSame('Rasoa Voahangy', $this->rendered['client']['name']);
    }

    public function testMissingOrDeletedClientGetsThe404Page(): void
    {
        foreach (['show', 'edit', 'deleteConfirm', 'update', 'destroy'] as $action) {
            foreach (['999', '3'] as $id) {
                $this->response = new Response();
                $this->template = '';
                $this->controller()->{$action}($id);
                self::assertSame(404, $this->response->status(), "$action($id)");
                self::assertSame('errors/not_found', $this->template, "$action($id)");
                self::assertSame('clients', $this->rendered['back_path']);
            }
        }
        self::assertNotNull($this->row(3)['deleted_at'], 'the deleted client was not touched');
    }

    public function testCreateRendersEmptyForm(): void
    {
        $this->controller()->create();

        self::assertSame('clients/form', $this->template);
        self::assertSame('create', $this->rendered['mode']);
        self::assertSame('', $this->rendered['client']['name']);
        self::assertSame([], $this->rendered['errors']);
    }

    public function testStoreInvalidKeepsInputAndShowsErrors(): void
    {
        $this->request([], ['name' => '  ', 'email' => 'rasoa.voahangy@', 'phone' => '034 12 345 67', 'address' => '']);
        $this->controller()->store();

        self::assertSame(422, $this->response->status());
        self::assertSame('clients/form', $this->template);
        self::assertSame(['name', 'email'], array_keys($this->rendered['errors']));
        self::assertSame('rasoa.voahangy@', $this->rendered['client']['email'], 'input is kept');
        self::assertNull($this->redirectedTo);
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM clients'));
    }

    public function testStoreRejectsAnEmailUsedByAnotherActiveClient(): void
    {
        $this->request([], ['name' => 'Copie', 'email' => 'rasoa@mail.mg']);
        $this->controller()->store();

        self::assertSame('Cet email est déjà utilisé par un autre client.', $this->rendered['errors']['email']);
    }

    public function testStoreValidInsertsWithTimestampsAndRedirects(): void
    {
        $this->request([], ['name' => ' Fanja Razafy ', 'email' => 'fanja@mail.mg', 'phone' => '', 'address' => 'Lot II A']);
        $this->controller()->store();

        self::assertSame('/clients', $this->redirectedTo);
        self::assertSame('Client enregistré.', $this->sessionValues['clients_flash']);
        $row = $this->row(4);
        self::assertSame('Fanja Razafy', $row['name']);
        self::assertNull($row['phone'], 'empty optional fields are stored as NULL');
        self::assertNotNull($row['created_at']);
        self::assertNotNull($row['updated_at']);

        $this->controller()->index();
        self::assertSame('Client enregistré.', $this->rendered['flash']);
        self::assertArrayNotHasKey('clients_flash', $this->sessionValues, 'the message is shown once');
    }

    public function testEditRendersFormWithClient(): void
    {
        $this->controller()->edit('1');

        self::assertSame('edit', $this->rendered['mode']);
        self::assertSame(1, $this->rendered['client']['id']);
        self::assertSame('rasoa@mail.mg', $this->rendered['client']['email']);
    }

    public function testUpdateInvalidRendersErrors(): void
    {
        $this->request([], ['name' => '', 'email' => 'andry@lycee.mg']);
        $this->controller()->update('1');

        self::assertSame(422, $this->response->status());
        self::assertSame('edit', $this->rendered['mode']);
        self::assertArrayHasKey('name', $this->rendered['errors']);
        self::assertArrayHasKey('email', $this->rendered['errors'], 'e-mail of another client');
        self::assertSame('Rasoa Voahangy', $this->row(1)['name']);
    }

    public function testUpdateValidSavesAndRedirects(): void
    {
        $this->request([], ['name' => 'Rasoa V.', 'email' => 'rasoa@mail.mg', 'phone' => '', 'address' => '']);
        $this->controller()->update('1');

        self::assertSame('/clients', $this->redirectedTo);
        $row = $this->row(1);
        self::assertSame('Rasoa V.', $row['name']);
        self::assertSame('rasoa@mail.mg', $row['email'], 'keeping its own e-mail is allowed');
        self::assertNull($row['phone']);
        self::assertNotNull($row['updated_at']);
    }

    public function testDeleteConfirmRendersConfirmation(): void
    {
        $this->controller()->deleteConfirm('2');

        self::assertSame('clients/delete', $this->template);
        self::assertSame('andry Rajaonarison', $this->rendered['client']['name']);
    }

    public function testDestroySoftDeletesAndKeepsOrders(): void
    {
        $this->controller()->destroy('1');

        self::assertSame('/clients', $this->redirectedTo);
        $row = $this->row(1);
        self::assertNotNull($row['deleted_at']);
        self::assertSame(2, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders WHERE client_id = 1'));

        $this->controller()->index();
        self::assertSame(1, $this->rendered['total']);
    }

    public function testControllerOutputRendersInTheRealTemplates(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $globals = ['base_url' => '/', 'csp_nonce' => 'n', 'authenticated' => true, 'logout_csrf' => 't', 'form_csrf' => 't',
            'permissions' => (new \App\Utils\Permissions())->forRole('manager'), 'current_user' => null];
        $pages = [['index', [], 'clients/index'], ['show', ['2'], 'clients/show'], ['edit', ['2'], 'clients/form'], ['deleteConfirm', ['2'], 'clients/delete']];
        foreach ($pages as [$action, $args, $template]) {
            $this->controller()->{$action}(...$args);
            $html = $twig->render($template . '.twig', $globals + $this->rendered);
            self::assertStringContainsString('andry Rajaonarison', $html, $template . ' (client 2 has no phone)');
        }
    }
}
