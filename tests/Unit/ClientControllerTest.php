<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ClientController;
use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;
use PHPUnit\Framework\TestCase;

class ClientControllerTest extends TestCase
{
    public function testIndexRendersClientList(): void
    {
        $request = new class {
            /** @var array<string,mixed> */
            public $query = ['page' => '1'];
        };

        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request'])
            ->getMock();

        $app->method('request')->willReturn($request);
        $app->expects($this->once())
            ->method('render')
            ->with(
                'clients/index',
                $this->callback(static function (array $data): bool {
                    return isset($data['clients'], $data['page'], $data['totalPages'], $data['total'])
                        && $data['page'] === 1
                        && $data['total'] === 2
                        && $data['totalPages'] === 1
                        && count($data['clients']) === 2;
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'fetchAll'])
            ->getMock();

        $db->method('fetchRow')->willReturn(new Collection(['total' => 2]));
        $db->method('fetchAll')->willReturn([
            new Collection(['id' => 2, 'name' => 'Rasoa Marie', 'email' => 'rasoa@example.com', 'phone' => '034']),
            new Collection(['id' => 1, 'name' => 'Rakoto Andry', 'email' => 'rakoto@example.com', 'phone' => '033']),
        ]);

        $controller = new ClientController($app, $db);
        $controller->index();
    }

    public function testShowRendersClient(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'halt'])
            ->getMock();

        $app->expects($this->never())->method('halt');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'clients/show',
                $this->callback(static function (array $data): bool {
                    return isset($data['client'])
                        && $data['client']['id'] === 1
                        && $data['client']['name'] === 'Rakoto Andry';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection([
            'id' => 1,
            'name' => 'Rakoto Andry',
            'email' => 'rakoto@example.com',
            'phone' => '033',
            'address' => 'Antananarivo',
            'created_at' => '2026-12-08 00:00:00',
        ]));

        $controller = new ClientController($app, $db);
        $controller->show(1);
    }

    public function testShowReturns404WhenMissing(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'halt', 'response'])
            ->getMock();

        $response = new \flight\net\Response();
        $app->method('response')->willReturn($response);
        $app->expects($this->never())->method('halt');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'errors/not_found',
                $this->callback(static function (array $data): bool {
                    return strpos($data['message'], 'n° 999') !== false
                        && $data['back_path'] === 'clients';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(null);

        $controller = new ClientController($app, $db);
        $controller->show(999);
        self::assertSame(404, $response->status());
    }

    public function testCreateRendersEmptyForm(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'clients/form',
                $this->callback(static function (array $data): bool {
                    return ($data['mode'] ?? '') === 'create'
                        && ($data['client']['name'] ?? null) === ''
                        && ($data['errors'] ?? null) === [];
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->getMock();

        $controller = new ClientController($app, $db);
        $controller->create();
    }

    public function testStoreInvalidRendersErrors(): void
    {
        $request = new class {
            /** @var object */
            public $data;
            public function __construct()
            {
                $this->data = (object) ['name' => '', 'email' => 'bad', 'phone' => '', 'address' => ''];
            }
        };

        $response = $this->getMockBuilder(\flight\net\Response::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['status'])
            ->getMock();
        $response->expects($this->once())->method('status')->with(422)->willReturnSelf();

        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response'])
            ->getMock();

        $app->method('request')->willReturn($request);
        $app->method('response')->willReturn($response);
        $app->expects($this->once())
            ->method('render')
            ->with(
                'clients/form',
                $this->callback(static function (array $data): bool {
                    return ($data['mode'] ?? '') === 'create'
                        && isset($data['errors']['name'])
                        && isset($data['errors']['email'])
                        && ($data['client']['email'] ?? '') === 'bad';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert', 'fetchRow'])
            ->getMock();
        $db->expects($this->never())->method('insert');

        $controller = new ClientController($app, $db);
        $controller->store();
    }

    public function testStoreValidInsertsAndRedirects(): void
    {
        $request = new class {
            /** @var object */
            public $data;
            public function __construct()
            {
                $this->data = (object) [
                    'name' => 'Nouveau Client',
                    'email' => 'nouveau@example.com',
                    'phone' => '0340000000',
                    'address' => 'Tana',
                ];
            }
        };

        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['redirect', 'request'])
            ->onlyMethods(['get'])
            ->getMock();

        $app->method('request')->willReturn($request);
        $app->method('get')->with('flight.base_url')->willReturn('/');
        $app->expects($this->once())->method('redirect')->with('/clients');

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert', 'fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(null);
        $db->expects($this->once())
            ->method('insert')
            ->with(
                'clients',
                $this->callback(static function (array $data): bool {
                    return $data['name'] === 'Nouveau Client'
                        && $data['email'] === 'nouveau@example.com'
                        && $data['phone'] === '0340000000'
                        && $data['address'] === 'Tana'
                        && isset($data['created_at'], $data['updated_at']);
                })
            )
            ->willReturn('13');

        $controller = new ClientController($app, $db);
        $controller->store();
    }

    public function testEditRendersFormWithClient(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'halt'])
            ->getMock();

        $app->expects($this->never())->method('halt');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'clients/form',
                $this->callback(static function (array $data): bool {
                    return ($data['mode'] ?? '') === 'edit'
                        && (int) ($data['client']['id'] ?? 0) === 1
                        && ($data['client']['name'] ?? '') === 'Rakoto Andry';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection([
            'id' => 1,
            'name' => 'Rakoto Andry',
            'email' => 'rakoto@example.com',
            'phone' => '033',
            'address' => 'Tana',
        ]));

        $controller = new ClientController($app, $db);
        $controller->edit(1);
    }

    public function testUpdateInvalidRendersErrors(): void
    {
        $request = new class {
            /** @var object */
            public $data;
            public function __construct()
            {
                $this->data = (object) ['name' => '', 'email' => 'bad', 'phone' => '', 'address' => ''];
            }
        };

        $response = $this->getMockBuilder(\flight\net\Response::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['status'])
            ->getMock();
        $response->expects($this->once())->method('status')->with(422)->willReturnSelf();

        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'halt'])
            ->getMock();

        $app->method('request')->willReturn($request);
        $app->method('response')->willReturn($response);
        $app->expects($this->never())->method('halt');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'clients/form',
                $this->callback(static function (array $data): bool {
                    return ($data['mode'] ?? '') === 'edit'
                        && (int) ($data['client']['id'] ?? 0) === 1
                        && isset($data['errors']['name']);
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'update'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection([
            'id' => 1,
            'name' => 'Rakoto Andry',
            'email' => 'rakoto@example.com',
            'phone' => null,
            'address' => null,
        ]));
        $db->expects($this->never())->method('update');

        $controller = new ClientController($app, $db);
        $controller->update(1);
    }

    public function testUpdateValidUpdatesAndRedirects(): void
    {
        $request = new class {
            /** @var object */
            public $data;
            public function __construct()
            {
                $this->data = (object) [
                    'name' => 'Rakoto Modif',
                    'email' => 'rakoto@example.com',
                    'phone' => '0341111111',
                    'address' => 'Fianarantsoa',
                ];
            }
        };

        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['redirect', 'request', 'halt'])
            ->onlyMethods(['get'])
            ->getMock();

        $app->method('request')->willReturn($request);
        $app->method('get')->with('flight.base_url')->willReturn('/');
        $app->expects($this->never())->method('halt');
        $app->expects($this->once())->method('redirect')->with('/clients');

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'update'])
            ->getMock();
        $db->method('fetchRow')->willReturnOnConsecutiveCalls(
            new Collection(['id' => 1, 'name' => 'Rakoto Andry', 'email' => 'rakoto@example.com', 'phone' => null, 'address' => null]),
            null
        );
        $db->expects($this->once())
            ->method('update')
            ->with(
                'clients',
                $this->callback(static function (array $data): bool {
                    return $data['name'] === 'Rakoto Modif'
                        && $data['email'] === 'rakoto@example.com'
                        && $data['phone'] === '0341111111'
                        && $data['address'] === 'Fianarantsoa'
                        && isset($data['updated_at']);
                }),
                'id = ? AND deleted_at IS NULL',
                [1]
            )
            ->willReturn(1);

        $controller = new ClientController($app, $db);
        $controller->update(1);
    }

    public function testDeleteConfirmRendersConfirmation(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'halt'])
            ->getMock();

        $app->expects($this->never())->method('halt');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'clients/delete',
                $this->callback(static function (array $data): bool {
                    return (int) ($data['client']['id'] ?? 0) === 1
                        && ($data['client']['name'] ?? '') === 'Rakoto Andry';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection(['id' => 1, 'name' => 'Rakoto Andry']));

        $controller = new ClientController($app, $db);
        $controller->deleteConfirm(1);
    }

    public function testDestroySoftDeletesAndRedirects(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['redirect', 'halt'])
            ->onlyMethods(['get'])
            ->getMock();

        $app->method('get')->with('flight.base_url')->willReturn('/');
        $app->expects($this->never())->method('halt');
        $app->expects($this->once())->method('redirect')->with('/clients');

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'update'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection(['id' => 1, 'name' => 'Rakoto Andry']));
        $db->expects($this->once())
            ->method('update')
            ->with(
                'clients',
                $this->callback(static function (array $data): bool {
                    return isset($data['deleted_at'], $data['updated_at'])
                        && $data['deleted_at'] !== null;
                }),
                'id = ? AND deleted_at IS NULL',
                [1]
            )
            ->willReturn(1);

        $controller = new ClientController($app, $db);
        $controller->destroy(1);
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function renderIndexAgainstDatabase(array $query): array
    {
        $db = new SimplePdo('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $schema = file_get_contents(__DIR__ . '/../../migrations/20261208092844_create_papeterie_schema.sql');
        self::assertIsString($schema);
        $db->exec($schema);
        $db->exec("INSERT INTO users (name, email, password_hash, role) VALUES ('Hery', 'hery@example.com', 'x', 'manager')");
        $db->exec("INSERT INTO clients (name, email) VALUES
            ('Rasoa Voahangy', 'rasoa@mail.mg'), ('andry Rajaonarison', 'andry@lycee.mg'),
            ('Librairie 100%', 'contact@librairie.mg'), ('Ancien client', 'old@mail.mg')");
        $db->exec("UPDATE clients SET deleted_at = '2026-01-01' WHERE name = 'Ancien client'");
        $db->exec("INSERT INTO orders (client_id, user_id, status, total) VALUES (1, 1, 'validated', 800), (1, 1, 'draft', 100), (3, 1, 'draft', 50)");

        $request = new class ($query) {
            /** @var array<string, string> */
            public $query;
            /** @param array<string, string> $query */
            public function __construct(array $query)
            {
                $this->query = $query;
            }
        };
        $rendered = [];
        $app = new Engine();
        $app->map('request', static function () use ($request) {
            return $request;
        });
        $app->map('render', static function (string $template, array $data) use (&$rendered): void {
            $rendered = $data + ['_template' => $template];
        });
        (new ClientController($app, $db))->index();

        return $rendered;
    }

    public function testIndexSortsByNameAndCountsOrders(): void
    {
        $data = $this->renderIndexAgainstDatabase([]);
        self::assertSame('clients/index', $data['_template']);
        self::assertSame(3, $data['total']);
        $names = array_map(static function ($c): string { return (string) $c['name']; }, $data['clients']);
        self::assertSame(['andry Rajaonarison', 'Librairie 100%', 'Rasoa Voahangy'], $names);
        self::assertSame(2, (int) $data['clients'][2]['order_count']);
        self::assertSame(1, $data['first']);
        self::assertSame(3, $data['last']);

    }

    public function testStoreLeavesSuccessMessageForTheList(): void
    {
        $request = new class {
            /** @var object */
            public $data;
            public function __construct()
            {
                $this->data = (object) ['name' => 'Fanja Razafy', 'email' => '', 'phone' => '', 'address' => ''];
            }
        };
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['redirect', 'request'])
            ->onlyMethods(['get'])
            ->getMock();
        $app->method('request')->willReturn($request);
        $app->method('get')->willReturn('/');
        $app->expects($this->once())->method('redirect')->with('/clients');

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert'])
            ->getMock();
        $db->expects($this->once())->method('insert')->willReturn('1');

        $session = $this->createMock(\flight\Session::class);
        $session->expects($this->once())->method('set')->with('clients_flash', 'Client enregistré.');

        (new ClientController($app, $db, $session))->store();
    }
}
