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
}
