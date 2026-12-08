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
            ->addMethods(['render', 'halt'])
            ->getMock();

        $app->expects($this->never())->method('render');
        $app->expects($this->once())
            ->method('halt')
            ->with(404, 'Client introuvable');

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(null);

        $controller = new ClientController($app, $db);
        $controller->show(999);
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
}
