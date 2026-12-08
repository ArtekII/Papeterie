<?php

/**
 * Application routes.
 *
 * @var \flight\net\Router $router
 * @var \flight\Engine $app
 * @var \App\Utils\Config $config
 */

use App\Controller\ClientController;
use App\Controller\HomeController;
use App\Controller\PostController;
use App\Middleware\SecurityHeadersMiddleware;
use App\Utils\DatabaseFactory;
use flight\net\Router;

$router->group('', function (Router $router) {
    $router->get('/', [HomeController::class, 'index']);

    $router->get('/hello/@name', [HomeController::class, 'hello']);

    $router->get('/clients', [ClientController::class, 'index']);
    $router->get('/clients/nouveau', [ClientController::class, 'create']);
    $router->post('/clients', [ClientController::class, 'store']);
    $router->get('/clients/@id:[0-9]+', [ClientController::class, 'show']);
    $router->get('/clients/@id:[0-9]+/modifier', [ClientController::class, 'edit']);
    $router->post('/clients/@id:[0-9]+', [ClientController::class, 'update']);
    $router->get('/clients/@id:[0-9]+/supprimer', [ClientController::class, 'deleteConfirm']);
    $router->post('/clients/@id:[0-9]+/supprimer', [ClientController::class, 'destroy']);
}, [SecurityHeadersMiddleware::class]);
