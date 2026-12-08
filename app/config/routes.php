<?php

/**
 * Application routes.
 *
 * @var \flight\net\Router $router
 * @var \flight\Engine $app
 * @var \App\Utils\Config $config
 */

use App\Controller\HomeController;
use App\Controller\AuthController;
use App\Middleware\AuthMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use flight\net\Router;

$router->group('', function (Router $router) {
    $router->get('/connexion', [AuthController::class, 'showLogin']);
    $router->post('/connexion', [AuthController::class, 'login']);
    $router->group('', function (Router $router) {
        $router->get('/compte', [AuthController::class, 'account']);
        $router->post('/deconnexion', [AuthController::class, 'logout']);
    }, [AuthMiddleware::class]);

    $router->get('/inscription', [AuthController::class, 'showRegister']);
    $router->post('/inscription', [AuthController::class, 'register']);
    $router->get('/inscription/terminee', [AuthController::class, 'registered']);

    $router->get('/', [HomeController::class, 'index']);

    $router->get('/hello/@name', [HomeController::class, 'hello']);
}, [SecurityHeadersMiddleware::class]);
