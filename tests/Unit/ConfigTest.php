<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Config;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    public function testGetNestedKeys(): void
    {
        $config = new Config([
            'app' => ['env' => 'testing', 'debug' => true],
            'database' => ['host' => 'localhost', 'dbname' => 'app'],
        ]);

        $this->assertSame('testing', $config->get('app.env'));
        $this->assertSame('localhost', $config->get('database.host'));
        $this->assertSame('fallback', $config->get('missing.key', 'fallback'));
        $this->assertTrue($config->isDebug());
        $this->assertSame('testing', $config->env());
    }

    public function testMergeEnvWinsWhenSet(): void
    {
        $file = [
            'app' => [
                'env' => 'development',
                'debug' => true,
                'base_url' => '/',
            ],
            'database' => [
                'driver' => 'sqlite',
                'host' => 'localhost',
                'password' => '',
            ],
        ];

        $env = [
            'APP_ENV' => 'production',
            'APP_URL' => 'https://papeterie.example',
            'APP_DEBUG' => 'false',
            'DB_HOST' => 'db.internal',
            'DB_PASSWORD' => 'secret',
            'IGNORED_VAR' => 'nope',
        ];

        $merged = Config::mergeEnv($file, $env);
        $config = new Config($merged);

        $this->assertSame('production', $config->env());
        $this->assertSame('https://papeterie.example', $config->get('app.url'));
        $this->assertFalse($config->isDebug());
        $this->assertSame('db.internal', $config->get('database.host'));
        $this->assertSame('secret', $config->get('database.password'));
        $this->assertSame('sqlite', $config->get('database.driver'));
        $this->assertArrayNotHasKey('IGNORED_VAR', $config->all());
    }

    public function testLowStockThresholdEnvIsCastToInteger(): void
    {
        $file = ['dashboard' => ['low_stock_threshold' => 10]];

        $merged = Config::mergeEnv($file, ['DASHBOARD_LOW_STOCK_THRESHOLD' => '5']);
        self::assertSame(5, (new Config($merged))->get('dashboard.low_stock_threshold'));

        $merged = Config::mergeEnv($file, ['DASHBOARD_LOW_STOCK_THRESHOLD' => '']);
        self::assertSame(10, (new Config($merged))->get('dashboard.low_stock_threshold'));
    }

    public function testLateOrderDaysEnvIsCastToInteger(): void
    {
        $file = ['dashboard' => ['late_order_days' => 7]];

        $merged = Config::mergeEnv($file, ['DASHBOARD_LATE_ORDER_DAYS' => '3']);
        self::assertSame(3, (new Config($merged))->get('dashboard.late_order_days'));

        $merged = Config::mergeEnv($file, ['DASHBOARD_LATE_ORDER_DAYS' => '']);
        self::assertSame(7, (new Config($merged))->get('dashboard.late_order_days'));
    }

    public function testApiEnvValuesAreMappedAndUserIdIsCastToInteger(): void
    {
        $file = ['api' => ['token' => '', 'user_id' => null]];

        $merged = Config::mergeEnv($file, ['API_TOKEN' => 'secret', 'API_USER_ID' => '7']);
        $config = new Config($merged);
        self::assertSame('secret', $config->get('api.token'));
        self::assertSame(7, $config->get('api.user_id'));

        $merged = Config::mergeEnv($file, ['API_TOKEN' => '', 'API_USER_ID' => '']);
        $config = new Config($merged);
        self::assertSame('', $config->get('api.token'));
        self::assertNull($config->get('api.user_id'));
    }

    public function testMergeEnvIgnoresEmptyValues(): void
    {
        $file = [
            'app' => ['env' => 'development', 'debug' => true],
            'database' => ['host' => 'localhost'],
        ];

        $env = [
            'APP_ENV' => '',
            'DB_HOST' => '',
        ];

        $merged = Config::mergeEnv($file, $env);
        $config = new Config($merged);

        $this->assertSame('development', $config->env());
        $this->assertSame('localhost', $config->get('database.host'));
    }

    public function testDebugStringCasting(): void
    {
        $config = new Config(['app' => ['debug' => 'true', 'env' => 'dev']]);
        $this->assertTrue($config->isDebug());

        $config = new Config(['app' => ['debug' => '0', 'env' => 'dev']]);
        $this->assertFalse($config->isDebug());
    }

    public function testBaseUrlAlwaysHasTrailingSlash(): void
    {
        $this->assertSame('/', (new Config(['app' => ['base_url' => '/']]))->baseUrl());
        $this->assertSame('/', (new Config(['app' => ['base_url' => '']]))->baseUrl());
        $this->assertSame('/myapp/', (new Config(['app' => ['base_url' => '/myapp']]))->baseUrl());
        $this->assertSame('/myapp/', (new Config(['app' => ['base_url' => '/myapp/']]))->baseUrl());
        $this->assertSame('/', (new Config([]))->baseUrl());
    }
}
