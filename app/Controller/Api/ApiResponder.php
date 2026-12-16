<?php

declare(strict_types=1);

namespace App\Controller\Api;

use flight\Engine;

class ApiResponder
{
    /** @var Engine */
    protected $app;

    public function __construct(Engine $app)
    {
        $this->app = $app;
    }

    /** @param mixed $data */
    public function ok($data, int $code = 200): void
    {
        $this->app->json($data, $code);
    }

    public function error(string $message, int $code): void
    {
        $this->ok(['erreur' => $message], $code);
    }

    public function haltError(string $message, int $code): void
    {
        $this->app->jsonHalt(['erreur' => $message], $code);
    }
}
