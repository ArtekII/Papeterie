<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Env;
use PHPUnit\Framework\TestCase;

class EnvTest extends TestCase
{
    /** @var string */
    private $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/flight_env_' . uniqid('', true) . '.env';
        file_put_contents(
            $this->path,
            "# comment\n"
            . "TEST_ENV_KEY=hello\n"
            . "TEST_QUOTED=\"world\"\n"
            . "export TEST_EXPORT=yes\n"
        );
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        putenv('TEST_ENV_KEY');
        putenv('TEST_QUOTED');
        putenv('TEST_EXPORT');
        unset($_ENV['TEST_ENV_KEY'], $_ENV['TEST_QUOTED'], $_ENV['TEST_EXPORT']);
    }

    public function testLoadParsesEnvFile(): void
    {
        Env::load($this->path);

        $this->assertSame('hello', $_ENV['TEST_ENV_KEY'] ?? null);
        $this->assertSame('world', $_ENV['TEST_QUOTED'] ?? null);
        $this->assertSame('yes', $_ENV['TEST_EXPORT'] ?? null);
    }
    /** @dataProvider processEnvironmentCases */
    public function testMappedProcessEnvironmentWinsEvenWithoutEnvFile(bool $missing): void
    {
        $name = 'DB_SQLITE_PATH';
        $previous = getenv($name);
        $hadEnv = array_key_exists($name, $_ENV);
        $previousEnv = $_ENV[$name] ?? null;
        try {
            putenv($name . '=/tmp/process-database.sqlite');
            unset($_ENV[$name]);
            file_put_contents($this->path, "DB_SQLITE_PATH=/tmp/file-database.sqlite\n");
            Env::load($missing ? $this->path . '.missing' : $this->path);
            $config = new \App\Utils\Config(\App\Utils\Config::mergeEnv(['database' => ['file_path' => '/tmp/default.sqlite']], $_ENV));
            self::assertSame('/tmp/process-database.sqlite', $config->get('database.file_path'));
        } finally {
            putenv($previous === false ? $name : $name . '=' . $previous);
            if ($hadEnv) { $_ENV[$name] = $previousEnv; } else { unset($_ENV[$name]); }
        }
    }

    /** @return list<array{bool}> */
    public function processEnvironmentCases(): array { return [[false], [true]]; }

}
