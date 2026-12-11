<?php

declare(strict_types=1);

namespace App\Controller;

use flight\Engine;

class ErrorController
{
    /** @var Engine */
    private $app;

    public function __construct(Engine $app)
    {
        $this->app = $app;
    }

    public function serverError(): void
    {
        $this->app->response()->clearBody()->status(500);
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('errors/server_error');
    }
}
