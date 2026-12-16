<?php

/**
 * Services + Dice DI wiring.
 *
 * Bootstrap (web) provides:
 *   @var \flight\Engine $app
 *   @var \App\Utils\Config      $config
 *   @var string                 $projectRoot
 *   @var string                 $ds
 *   @var string                 $nonce
 *
 * Runway 1.x also requires this file after loading config.php, with $config as
 * the raw array and no $app. Skip full wiring in that CLI context.
 */

use App\Utils\Config;
use App\Utils\Navigation;
use App\Controller\Api\ApiErrorHandler;
use App\Controller\Api\ApiResponder;
use App\Controller\Api\V2\ApiResponderV2;
use App\Controller\ErrorController;
use App\Utils\DatabaseFactory;
use App\Utils\Permissions;
use App\Utils\OrderCreator;
use App\Utils\OrderWorkflow;
use App\Utils\ArchiveManager;
use App\Utils\Translator;
use App\Model\User;
use App\Model\UserPreference;
use Dice\Dice;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use Tracy\Debugger;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

// Runway loads config.php then services.php for config:get/set. No Engine yet.
if (!isset($app) || !($app instanceof Engine) || !($config instanceof Config)) {
    return;
}

// ---------------------------------------------------------------------------
// Tracy
// ---------------------------------------------------------------------------
$logDir = $projectRoot . $ds . 'app' . $ds . 'log';
if (!is_dir($logDir)) {
    mkdir($logDir, 0775, true);
}

// Diagnostics go to the log, including on local user-facing pages.
Debugger::$showBar = false;
Debugger::enable(Debugger::Production);
Debugger::$logDirectory = $logDir;
Debugger::$strictMode = true;


// ---------------------------------------------------------------------------
// Database (SimplePdo) — optional if driver is empty
// ---------------------------------------------------------------------------
$db = null;
if (DatabaseFactory::isEnabled($config)) {
    $db = DatabaseFactory::create($config);
    // Optional Flight::db() for ecosystem code; app layer should inject SimplePdo
    $app->map('db', function () use ($db) {
        return $db;
    });
}

// ---------------------------------------------------------------------------
// Twig
// ---------------------------------------------------------------------------
$viewsPath = $projectRoot . $ds . 'app' . $ds . 'views';
$twigCache = $projectRoot . $ds . 'app' . $ds . 'cache' . $ds . 'twig';
if (!is_dir($twigCache)) {
    mkdir($twigCache, 0775, true);
}

$loader = new FilesystemLoader($viewsPath);
$twig = new Environment($loader, [
    'cache' => $config->isDebug() ? false : $twigCache,
    'debug' => $config->isDebug(),
    'auto_reload' => $config->isDebug(),
]);

$translator = new Translator($projectRoot . $ds . 'app' . $ds . 'lang');
$twig->addFunction(new TwigFunction('t', function (string $key, array $params = []) use ($translator): string {
    return $translator->trans($key, $params);
}));

$twig->addGlobal('csp_nonce', $nonce);
$twig->addGlobal('app_env', $config->env());
$twig->addGlobal('language', Translator::DEFAULT_LOCALE);
// Always trailing slash so {{ base_url }}posts joins correctly under subpaths
$twig->addGlobal('base_url', $config->baseUrl());

// ---------------------------------------------------------------------------
// Session (flightphp/session)
// ---------------------------------------------------------------------------
$sessionOptions = [
    'prefix' => (string) $config->get('session.prefix', 'flight_sess_'),
    'auto_commit' => true,
];
$savePath = $config->get('session.save_path');
if ($savePath !== null && $savePath !== '') {
    $sessionOptions['save_path'] = (string) $savePath;
}
// Defer session start on CLI
if (PHP_SAPI === 'cli') {
    $sessionOptions['start_session'] = false;
}
$session = new Session($sessionOptions);

$permissions = new Permissions();

// Map Flight render → Twig (single documented view path)
$app->map('render', function (string $template, array $data = []) use ($app, $twig, $session, $db, $permissions, $config, $translator) {
    // Allow "welcome" or "welcome.twig"
    if (substr($template, -5) !== '.twig') {
        $template .= '.twig';
    }
    $id = $session->get('user_id');
    $user = is_int($id) && $db instanceof SimplePdo ? (new User($db))->activeById($id) : null;
    $authenticated = $user !== null;
    if (!$authenticated) {
        $session->delete('user_id');
    }
    $data['permissions'] = $permissions->forRole($user !== null ? $user->role : 'guest');
    if ($user !== null && $user->email_verified_at === null) {
        foreach ($data['permissions'] as $permission => $allowed) {
            $data['permissions'][$permission] = $allowed
                && (strpos($permission, 'auth.') === 0 || strpos($permission, 'profile.') === 0);
        }
    }
    if ($authenticated) {
        $app->response()->header('Cache-Control', 'no-store');
    }
    $token = $session->get('auth_csrf');
    if ($authenticated && !is_string($token)) {
        $token = bin2hex(random_bytes(32));
        $session->set('auth_csrf', $token);
    }
    $data['authenticated'] = $authenticated;
    // Shown in the top bar of every page (name + role badge).
    $data['current_user'] = $user !== null ? ['name' => $user->name, 'role' => $user->role] : null;
    $data['logout_csrf'] = $token;
    $data['form_csrf'] = $token;

    $language = Translator::DEFAULT_LOCALE;
    if ($user !== null && $db instanceof SimplePdo) {
        $preference = (new UserPreference($db))->findByUserId((int) $user->id);
        if ($preference !== null) {
            $language = $preference->language();
        }
    }
    $data['language'] = $language;
    $data['notifications_enabled'] = true;
    if ($user !== null && $db instanceof SimplePdo) {
        $preference = (new UserPreference($db))->findByUserId((int) $user->id);
        if ($preference !== null) {
            $data['notifications_enabled'] = $preference->notificationsEnabled();
        }
    }
    $translator->setLocale($language);
    $sections = ['clients' => 'clients', 'products' => 'produits', 'orders' => 'commandes', 'archives' => 'archives'];
    $section = $sections[explode('/', $template)[0]] ?? null;
    if ($authenticated && $section !== null) {
        $request = $app->request();
        if ($template === array_search($section, $sections, true) . '/index.twig' && $request->method === 'GET') {
            $path = Navigation::listPath($section, $request->query->getData());
            $session->set('navigation.' . $section, $path);
        } else {
            $candidate = $request->data['return_to'] ?? $request->query['return_to'] ?? $session->get('navigation.' . $section);
            $path = Navigation::returnPath($section, $candidate);
        }
        $data['return_path'] = $path;
        $data['return_url'] = $config->baseUrl() . $path;
    }
    $app->response()->write($twig->render($template, $data));
});

$apiResponder = new ApiResponder($app);
$apiResponderV2 = new ApiResponderV2($app);
$apiErrors = new ApiErrorHandler($app, $apiResponder, $apiResponderV2);

$app->map('error', function (\Throwable $exception) use ($app, $apiErrors) {
    Debugger::log($exception);
    if (strpos((string) $app->request()->url, '/api') === 0) {
        $apiErrors->serverError();
        $app->response()->send();
        return;
    }
    try {
        (new ErrorController($app))->serverError();
    } catch (\Throwable $renderFailure) {
        Debugger::log($renderFailure);
        $app->response()->clearBody()->status(500);
        $app->response()->write('Erreur temporaire. Veuillez réessayer plus tard.');
    }
    $app->response()->send();
});

// Unknown URLs get the same "Page introuvable" page as missing records.
$app->map('notFound', function () use ($app, $apiErrors) {
    if ($apiErrors->notFound()) {
        $app->response()->send();
        return;
    }
    $app->response()->clearBody()->status(404);
    $app->render('errors/not_found');
    $app->response()->send();
});

$app->map('methodNotFound', function (\flight\net\Route $route) use ($app, $apiErrors) {
    if ($apiErrors->methodNotFound($route)) {
        $app->response()->send();
        return;
    }
    $app->_methodNotFound($route);
});

// ---------------------------------------------------------------------------
// Dice + Engine substitutions (required — see Flight DI docs)
// ---------------------------------------------------------------------------
$container = new Dice();

// Critical: reuse the same Engine instance; do not construct a new one
$substitutions = [
    Engine::class => $app,
    ApiResponder::class => $apiResponder,
    ApiResponderV2::class => $apiResponderV2,
    ApiErrorHandler::class => $apiErrors,
    Config::class => $config,
    Environment::class => $twig,
    Session::class => $session,
    Permissions::class => $permissions,
    Translator::class => $translator,
];

if ($db instanceof SimplePdo) {
    $substitutions[SimplePdo::class] = $db;
}

$container = $container->addRule('*', [
    'substitutions' => $substitutions,
]);

// Shared rules for classes resolved by name (belt + suspenders)
$container = $container->addRule(Config::class, ['shared' => true]);
$container = $container->addRule(Environment::class, ['shared' => true]);
$container = $container->addRule(Session::class, ['shared' => true]);
$container = $container->addRule(Permissions::class, ['shared' => true]);
$container = $container->addRule(Translator::class, ['shared' => true]);
$container = $container->addRule(OrderCreator::class, ['shared' => true]);
$container = $container->addRule(OrderWorkflow::class, ['shared' => true]);
$container = $container->addRule(\App\Utils\Dashboard::class, ['shared' => true]);
$container = $container->addRule(ArchiveManager::class, ['shared' => true]);
$container = $container->addRule(\App\Utils\AuditLogger::class, ['shared' => true]);
$container = $container->addRule(\App\Utils\AdminJournal::class, ['shared' => true]);
$container = $container->addRule(\App\Utils\EmailRequestLimiter::class, ['shared' => true]);
$container = $container->addRule(\App\Utils\EmailVerification::class, ['shared' => true]);
$container = $container->addRule(\App\Utils\LocalEmail::class, ['shared' => true]);
if ($db instanceof SimplePdo) {
    $container = $container->addRule(SimplePdo::class, ['shared' => true]);
}

$app->registerContainerHandler(function ($class, $params) use ($container) {
    return $container->create($class, $params);
});

// Helper for non-route code: $app->make(SomeClass::class)
$app->map('make', function ($class, $params = []) use ($container) {
    return $container->create($class, $params);
});
