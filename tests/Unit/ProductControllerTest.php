<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ProductController;
use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;
use PHPUnit\Framework\TestCase;

class ProductControllerTest extends TestCase
{
    public function testIndexRendersProductListWithCategory(): void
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
                'products/index',
                $this->callback(static function (array $data): bool {
                    return isset($data['products'], $data['page'], $data['totalPages'], $data['total'])
                        && $data['page'] === 1
                        && $data['total'] === 2
                        && $data['totalPages'] === 1
                        && count($data['products']) === 2
                        && $data['products'][0]['category_name'] === 'Cahiers';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'fetchAll'])
            ->getMock();

        $db->method('fetchRow')->willReturn(new Collection(['total' => 2]));
        $db->method('fetchAll')->willReturn([
            new Collection(['id' => 2, 'name' => 'Stylo bleu', 'price' => 300, 'stock' => 200, 'category_name' => 'Cahiers']),
            new Collection(['id' => 1, 'name' => 'Cahier 100 pages', 'price' => 500, 'stock' => 100, 'category_name' => 'Cahiers']),
        ]);

        $controller = new ProductController($app, $db);
        $controller->index();
    }

    public function testShowRendersProductWithCategory(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'halt'])
            ->getMock();

        $app->expects($this->never())->method('halt');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'products/show',
                $this->callback(static function (array $data): bool {
                    return isset($data['product'])
                        && $data['product']['id'] === 1
                        && $data['product']['name'] === 'Cahier 100 pages'
                        && $data['product']['category_name'] === 'Cahiers';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection([
            'id' => 1,
            'category_id' => 1,
            'name' => 'Cahier 100 pages',
            'description' => 'Cahier 100 pages',
            'price' => 500,
            'stock' => 100,
            'category_name' => 'Cahiers',
            'created_at' => '2026-12-08 00:00:00',
        ]));

        $controller = new ProductController($app, $db);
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
                        && $data['back_path'] === 'produits';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(null);

        $controller = new ProductController($app, $db);
        $controller->show(999);
        self::assertSame(404, $response->status());
    }

    public function testCreateRendersFormWithCategories(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'products/form',
                $this->callback(static function (array $data): bool {
                    return ($data['mode'] ?? '') === 'create'
                        && ($data['product']['name'] ?? null) === ''
                        && ($data['product']['stock'] ?? null) === '0'
                        && ($data['errors'] ?? null) === []
                        && count($data['categories']) === 2;
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll'])
            ->getMock();
        $db->method('fetchAll')->willReturn([
            new Collection(['id' => 1, 'name' => 'Cahiers']),
            new Collection(['id' => 2, 'name' => 'Ecriture']),
        ]);

        $controller = new ProductController($app, $db);
        $controller->create();
    }

    public function testStoreInvalidRendersErrors(): void
    {
        $request = new class {
            /** @var object */
            public $data;
            public function __construct()
            {
                $this->data = (object) [
                    'name' => '',
                    'category_id' => '',
                    'description' => '',
                    'price' => 'abc',
                    'stock' => '-1',
                ];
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
                'products/form',
                $this->callback(static function (array $data): bool {
                    return ($data['mode'] ?? '') === 'create'
                        && isset($data['errors']['name'])
                        && isset($data['errors']['category_id'])
                        && isset($data['errors']['price'])
                        && isset($data['errors']['stock']);
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert', 'fetchAll'])
            ->getMock();
        $db->method('fetchAll')->willReturn([]);
        $db->expects($this->never())->method('insert');

        $controller = new ProductController($app, $db);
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
                    'name' => 'Nouveau produit',
                    'category_id' => '1',
                    'description' => 'Description',
                    'price' => '12,5',
                    'stock' => '5',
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
        $app->expects($this->once())->method('redirect')->with('/produits');

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert', 'fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection(['id' => 1]));
        $db->expects($this->once())
            ->method('insert')
            ->with(
                'products',
                $this->callback(static function (array $data): bool {
                    return $data['name'] === 'Nouveau produit'
                        && $data['category_id'] === 1
                        && $data['description'] === 'Description'
                        && $data['price'] === 12.5
                        && $data['stock'] === 5
                        && isset($data['created_at'], $data['updated_at']);
                })
            )
            ->willReturn('3');

        $controller = new ProductController($app, $db);
        $controller->store();
    }

    public function testEditRendersFormWithProduct(): void
    {
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'halt'])
            ->getMock();

        $app->expects($this->never())->method('halt');
        $app->expects($this->once())
            ->method('render')
            ->with(
                'products/form',
                $this->callback(static function (array $data): bool {
                    return ($data['mode'] ?? '') === 'edit'
                        && (int) ($data['product']['id'] ?? 0) === 1
                        && ($data['product']['name'] ?? '') === 'Cahier 100 pages'
                        && ($data['product']['category_id'] ?? '') === '1';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'fetchAll'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection([
            'id' => 1,
            'category_id' => 1,
            'name' => 'Cahier 100 pages',
            'description' => 'Cahier 100 pages',
            'price' => 500,
            'stock' => 100,
            'category_name' => 'Cahiers',
        ]));
        $db->method('fetchAll')->willReturn([
            new Collection(['id' => 1, 'name' => 'Cahiers']),
            new Collection(['id' => 2, 'name' => 'Ecriture']),
        ]);

        $controller = new ProductController($app, $db);
        $controller->edit(1);
    }

    public function testUpdateInvalidRendersErrors(): void
    {
        $request = new class {
            /** @var object */
            public $data;
            public function __construct()
            {
                $this->data = (object) [
                    'name' => '',
                    'category_id' => '',
                    'description' => '',
                    'price' => '500',
                    'stock' => '10',
                ];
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
                'products/form',
                $this->callback(static function (array $data): bool {
                    return ($data['mode'] ?? '') === 'edit'
                        && (int) ($data['product']['id'] ?? 0) === 1
                        && isset($data['errors']['name'])
                        && isset($data['errors']['category_id']);
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'fetchAll', 'update'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection([
            'id' => 1,
            'category_id' => 1,
            'name' => 'Cahier 100 pages',
            'price' => 500,
            'stock' => 100,
        ]));
        $db->method('fetchAll')->willReturn([]);
        $db->expects($this->never())->method('update');

        $controller = new ProductController($app, $db);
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
                    'name' => 'Cahier mis à jour',
                    'category_id' => '2',
                    'description' => '',
                    'price' => '750.5',
                    'stock' => '20',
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
        $app->expects($this->once())->method('redirect')->with('/produits');

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow', 'update'])
            ->getMock();
        $db->method('fetchRow')->willReturn(new Collection(['id' => 1]));
        $db->expects($this->once())
            ->method('update')
            ->with(
                'products',
                $this->callback(static function (array $data): bool {
                    return $data['name'] === 'Cahier mis à jour'
                        && $data['category_id'] === 2
                        && $data['description'] === null
                        && $data['price'] === 750.5
                        && $data['stock'] === 20
                        && isset($data['updated_at']);
                }),
                'id = ? AND deleted_at IS NULL',
                [1]
            )
            ->willReturn(1);

        $controller = new ProductController($app, $db);
        $controller->update(1);
    }

    public function testEditReturns404WhenMissing(): void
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
                        && $data['back_path'] === 'produits';
                })
            );

        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchRow'])
            ->getMock();
        $db->method('fetchRow')->willReturn(null);

        $controller = new ProductController($app, $db);
        $controller->edit(999);
        self::assertSame(404, $response->status());
    }
}
