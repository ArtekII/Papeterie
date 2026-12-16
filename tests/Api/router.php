<?php

declare(strict_types=1);

namespace App\Utils {
    // Fixed clock only in this isolated HTTP fixture, for byte-for-byte snapshots.
    function date(string $format, ?int $timestamp = null): string
    {
        return \gmdate($format, $timestamp ?? 1797336000);
    }
}

namespace {
    $projectRoot = dirname(__DIR__, 2);
    $ds = DIRECTORY_SEPARATOR;
    require $projectRoot . '/vendor/autoload.php';

    $directory = getenv('PAPETERIE_API_TEST_DIR');
    $token = getenv('PAPETERIE_API_TEST_TOKEN');
    if (!is_string($directory) || !is_dir($directory) || !is_string($token) || $token === '') {
        throw new RuntimeException('Missing isolated API fixture configuration.');
    }
    $databasePath = $directory . '/database.sqlite';
    if (!file_exists($databasePath)) {
        $db = new PDO('sqlite:' . $databasePath);
        foreach (['schema.sql', 'seed.sql'] as $file) {
            $sql = file_get_contents($projectRoot . '/' . $file);
            if ($sql === false) { throw new RuntimeException('Missing API fixture SQL.'); }
            $db->exec($sql);
        }
        // Keep the seeded order's timestamp from the original v1 capture.
        $db->exec("UPDATE orders SET ordered_at = '2026-12-16 21:26:07'");
        unset($db);
    }

    // The built-in server's router must behave as the public front controller.
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    date_default_timezone_set('UTC');
    $config = new App\Utils\Config([
        'app' => ['base_url' => '/', 'env' => 'test', 'debug' => false],
        'database' => ['driver' => 'sqlite', 'file_path' => $databasePath],
        'session' => ['prefix' => 'api_fixture_', 'save_path' => $directory . '/sessions'],
        'api' => ['token' => $token, 'user_id' => 1],
    ]);
    $nonce = bin2hex(random_bytes(16));
    $app = new flight\Engine();
    $app->set('flight.base_url', '/');
    $app->set('csp_nonce', $nonce);
    $app->set('flight.handle_errors', true);
    $app->set('flight.debug', false);
    $app->set('flight.allow_method_override', false);
    require $projectRoot . '/app/config/services.php';
    $router = $app->router();
    require $projectRoot . '/app/config/routes.php';
    $app->response()->header('X-Papeterie-Test-Fixture', 'isolated');
    $app->start();
}
