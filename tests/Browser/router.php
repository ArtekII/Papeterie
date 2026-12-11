<?php

declare(strict_types=1);

// Isolated test entrypoint: never loads .env or the user's database.
$projectRoot = dirname(__DIR__, 2);
$ds = DIRECTORY_SEPARATOR;
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$asset = realpath($projectRoot . '/public' . (is_string($path) ? $path : ''));
if (is_string($asset) && is_file($asset) && strpos($asset, $projectRoot . $ds . 'public' . $ds) === 0) {
    return false;
}
require $projectRoot . '/vendor/autoload.php';
$databasePath = getenv('PAPETERIE_TEST_DATABASE');
if (!is_string($databasePath) || $databasePath === '') {
    throw new RuntimeException('Missing isolated test database.');
}
if (!file_exists($databasePath)) {
    $pdo = new PDO('sqlite:' . $databasePath);
    $schema = file_get_contents($projectRoot . '/schema.sql');
    if (!is_string($schema)) throw new RuntimeException('Missing test schema.');
    $pdo->exec($schema);
    $pdo->prepare('INSERT INTO users (id, name, email, password_hash, role) VALUES (1, ?, ?, ?, ?)')
        ->execute(['Test navigation', 'browser@example.test', password_hash('browser-password-123', PASSWORD_DEFAULT), 'admin']);
    $insert = $pdo->prepare('INSERT INTO clients (name, email) VALUES (?, ?)');
    $pdo->exec('UPDATE users SET email_verified_at = CURRENT_TIMESTAMP');
    for ($i = 1; $i <= 15; $i++) $insert->execute([sprintf('Client %02d', $i), 'client' . $i . '@example.test']);
    $pdo->exec("INSERT INTO categories (name) VALUES ('Cahiers');
        INSERT INTO products (category_id, name, price, stock) VALUES (1, 'Cahier', 500, 100), (1, 'Stylo', 300, 100);
        INSERT INTO orders (client_id, user_id, status, total) VALUES (1, 1, 'draft', 800);
        INSERT INTO order_lines (order_id, product_id, quantity, unit_price, line_total) VALUES (1, 1, 1, 500, 500), (1, 2, 1, 300, 300)");
}
$config = new App\Utils\Config([
    'app' => ['base_url' => '/', 'debug' => true, 'env' => 'test'],
    'database' => ['driver' => 'sqlite', 'file_path' => $databasePath],
    'session' => ['prefix' => 'browser_', 'save_path' => dirname($databasePath) . '/sessions'],
]);
$nonce = bin2hex(random_bytes(16));
$app = new flight\Engine();
$app->set('flight.base_url', '/');
$app->set('csp_nonce', $nonce);
$app->set('flight.handle_errors', true);
$app->set('flight.debug', false);
$app->set('flight.allow_method_override', false);
require $projectRoot . '/app/config/services.php';
// Capture simulated messages beside the disposable database, never in app/log.
$substitutions[App\Utils\LocalEmail::class] = new class($config, dirname($databasePath)) extends App\Utils\LocalEmail {
    /** @var string */
    private $directory;
    public function __construct(App\Utils\Config $config, string $directory)
    {
        parent::__construct($config);
        $this->directory = $directory;
    }
    /** @param array<string, string> $message */
    public function send(string $kind, array $message): void
    {
        file_put_contents($this->directory . '/email-' . $kind . '.json', json_encode($message, JSON_THROW_ON_ERROR));
    }
};
if (!isset($container)) throw new RuntimeException('Missing test dependency container.');
$container = $container->addRule('*', ['substitutions' => $substitutions]);
$container = $container->addRule(App\Utils\EmailVerification::class, ['substitutions' => $substitutions]);
$app->registerContainerHandler(function ($class, $params) use ($container) { return $container->create($class, $params); });
$router = $app->router();
require $projectRoot . '/app/config/routes.php';
$router->get('/__test/error', static function (): void { throw new RuntimeException('PRIVATE SQL password_hash /secret/path.php'); });
$app->start();
