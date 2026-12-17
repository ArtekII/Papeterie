<?php

/**
 * Application routes.
 *
 * @var \flight\net\Router $router
 * @var \flight\Engine $app
 * @var \App\Utils\Config $config
 * @var \Dice\Dice $container
 */

use App\Controller\Api\V1\OrderControllerV1;
use App\Controller\Api\V2\OrderControllerV2;
use App\Controller\ClientController;
use App\Controller\OrderController;
use App\Controller\HomeController;
use App\Controller\ProductController;
use App\Controller\AuthController;
use App\Controller\PreferencesController;
use App\Controller\ArchiveController;
use App\Controller\AdminController;
use App\Middleware\ApiAuthMiddleware;
use App\Middleware\ApiAuthMiddlewareV2;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\DeprecationMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use flight\net\Router;

/** @var PermissionMiddleware $guard */
$guard = $container->create(PermissionMiddleware::class);

$router->group('', function (Router $router) use ($guard) {
    $router->get('/connexion', [AuthController::class, 'showLogin'])->addMiddleware($guard->requiring('auth.login'));
    $router->post('/connexion', [AuthController::class, 'login'])->addMiddleware($guard->requiring('auth.login'));
   
    $router->get('/mot-de-passe-oublie', [AuthController::class, 'showForgotPassword'])->addMiddleware($guard->requiring('auth.forgot_password'));
    $router->post('/mot-de-passe-oublie', [AuthController::class, 'sendResetLink'])->addMiddleware($guard->requiring('auth.forgot_password'));
    $router->get('/mot-de-passe-reinitialiser/@token', [AuthController::class, 'showResetPassword'])->addMiddleware($guard->requiring('auth.reset_password'));
    $router->post('/mot-de-passe-reinitialiser/@token', [AuthController::class, 'resetPassword'])->addMiddleware($guard->requiring('auth.reset_password'));
    $router->get('/email/confirmer/@token', [AuthController::class, 'showEmailConfirmation']);
    $router->post('/email/confirmer/@token', [AuthController::class, 'confirmEmail']);

    $router->group('', function (Router $router) use ($guard) {
        $router->get('/email/verification', [AuthController::class, 'verificationPage']);
        $router->post('/email/renvoyer', [AuthController::class, 'resendVerification']);
        $router->get('/compte', [AuthController::class, 'account']);
        $router->get('/preferences', [PreferencesController::class, 'index'])->addMiddleware($guard->requiring('profile.update'));
        $router->post('/preferences', [PreferencesController::class, 'save'])->addMiddleware($guard->requiring('profile.update'));
        $router->get('/admin/journal', [AdminController::class, 'journal'])->addMiddleware($guard->requiring('audit.view'));
        $router->get('/admin/utilisateurs', [AdminController::class, 'users'])->addMiddleware($guard->requiring('roles.assign'));
        $router->post('/admin/utilisateurs/@id:[0-9]+/role', [AdminController::class, 'changeRole'])->addMiddleware($guard->requiring('roles.assign'));
        $router->post('/compte', [AuthController::class, 'updateProfile'])->addMiddleware($guard->requiring('profile.update'));
        $router->post('/compte/mot-de-passe', [AuthController::class, 'changePassword'])->addMiddleware($guard->requiring('profile.change_password'));
        $router->get('/archives', [ArchiveController::class, 'index'])->addMiddleware($guard->requiring('archives.view'));
        $router->get('/archives/@type/@id:[0-9]+/archiver', [ArchiveController::class, 'confirmArchive'])->addMiddleware($guard->requiring('archives.view'));
        $router->post('/archives/@type/@id:[0-9]+/archiver', [ArchiveController::class, 'archive'])->addMiddleware($guard->requiring('archives.view'));
        $router->get('/archives/@type/@id:[0-9]+/supprimer', [ArchiveController::class, 'confirmPurge'])->addMiddleware($guard->requiring('archives.purge'));
        $router->post('/archives/@type/@id:[0-9]+/supprimer', [ArchiveController::class, 'purge'])->addMiddleware($guard->requiring('archives.purge'));
        $router->post('/deconnexion', [AuthController::class, 'logout'])->addMiddleware($guard->requiring('auth.logout'));

        $router->get('/commandes', [OrderController::class, 'index'])->addMiddleware($guard->requiring('orders.view'));
        $router->get('/commandes/nouvelle', [OrderController::class, 'create'])->addMiddleware($guard->requiring('orders.create'));
        $router->post('/commandes', [OrderController::class, 'store'])->addMiddleware($guard->requiring('orders.create'));
        $router->get('/commandes/@id:[0-9]+/modifier', [OrderController::class, 'edit'])->addMiddleware($guard->requiring('orders.update_own'));
        $router->post('/commandes/@id:[0-9]+', [OrderController::class, 'update'])->addMiddleware($guard->requiring('orders.update_own'));
        $router->post('/commandes/@id:[0-9]+/statut', [OrderController::class, 'changeStatus'])->addMiddleware($guard->requiring('orders.update_own'));
        $router->get('/commandes/@id:[0-9]+', [OrderController::class, 'show'])->addMiddleware($guard->requiring('orders.view'));

        $router->get('/clients', [ClientController::class, 'index'])->addMiddleware($guard->requiring('clients.view'));
        $router->get('/clients/nouveau', [ClientController::class, 'create'])->addMiddleware($guard->requiring('clients.create'));
        $router->post('/clients', [ClientController::class, 'store'])->addMiddleware($guard->requiring('clients.create'));
        $router->get('/clients/@id:[0-9]+', [ClientController::class, 'show'])->addMiddleware($guard->requiring('clients.view'));
        $router->get('/clients/@id:[0-9]+/modifier', [ClientController::class, 'edit'])->addMiddleware($guard->requiring('clients.update'));
        $router->post('/clients/@id:[0-9]+', [ClientController::class, 'update'])->addMiddleware($guard->requiring('clients.update'));
        $router->get('/clients/@id:[0-9]+/supprimer', [ClientController::class, 'deleteConfirm'])->addMiddleware($guard->requiring('clients.delete'));
        $router->post('/clients/@id:[0-9]+/supprimer', [ClientController::class, 'destroy'])->addMiddleware($guard->requiring('clients.delete'));

        $router->get('/produits', [ProductController::class, 'index'])->addMiddleware($guard->requiring('products.view'));
        $router->get('/produits/nouveau', [ProductController::class, 'create'])->addMiddleware($guard->requiring('products.create'));
        $router->post('/produits', [ProductController::class, 'store'])->addMiddleware($guard->requiring('products.create'));
        $router->get('/produits/@id:[0-9]+', [ProductController::class, 'show'])->addMiddleware($guard->requiring('products.view'));
        $router->get('/produits/@id:[0-9]+/modifier', [ProductController::class, 'edit'])->addMiddleware($guard->requiring('products.update'));
        $router->post('/produits/@id:[0-9]+', [ProductController::class, 'update'])->addMiddleware($guard->requiring('products.update'));
    }, [AuthMiddleware::class, CsrfMiddleware::class]);

    $router->get('/inscription', [AuthController::class, 'showRegister'])->addMiddleware($guard->requiring('auth.register'));
    $router->post('/inscription', [AuthController::class, 'register'])->addMiddleware($guard->requiring('auth.register'));
    $router->get('/inscription/terminee', [AuthController::class, 'registered'])->addMiddleware($guard->requiring('auth.register'));

    $router->get('/', [HomeController::class, 'index']);

    $router->get('/hello/@name', [HomeController::class, 'hello']);

    $router->group('/api/v1', function (Router $router) {
        $router->get('/commandes', [OrderControllerV1::class, 'index']);
        $router->get('/commandes/@id:[0-9]+', [OrderControllerV1::class, 'show']);
        $router->post('/commandes', [OrderControllerV1::class, 'store']);
        $router->put('/commandes/@id:[0-9]+', [OrderControllerV1::class, 'update']);
        $router->delete('/commandes/@id:[0-9]+', [OrderControllerV1::class, 'destroy']);
    }, [DeprecationMiddleware::class, ApiAuthMiddleware::class]);

    $router->group('/api/v2', function (Router $router) {
        $router->get('/commandes', [OrderControllerV2::class, 'index']);
        $router->get('/commandes/@id:[0-9]+', [OrderControllerV2::class, 'show']);
        $router->post('/commandes', [OrderControllerV2::class, 'store']);
        $router->put('/commandes/@id:[0-9]+', [OrderControllerV2::class, 'update']);
        $router->delete('/commandes/@id:[0-9]+', [OrderControllerV2::class, 'destroy']);
    }, [ApiAuthMiddlewareV2::class]);
}, [SecurityHeadersMiddleware::class]);
