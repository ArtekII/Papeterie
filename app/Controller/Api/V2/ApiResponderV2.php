<?php

declare(strict_types=1);

namespace App\Controller\Api\V2;

use App\Controller\Api\ApiResponder;

class ApiResponderV2 extends ApiResponder
{
    /** @param mixed $data */
    public function ok($data, int $code = 200): void
    {
        parent::ok(['data' => $data], $code);
    }

    /**
     * @param list<array<string, mixed>> $data
     * @param array{page: int, limite: int, total: int} $meta
     */
    public function page(array $data, array $meta): void
    {
        parent::ok(['data' => $data, 'meta' => $meta]);
    }

    public function error(string $message, int $code): void
    {
        parent::ok($this->errorPayload($message, $code), $code);
    }

    public function haltError(string $message, int $code): void
    {
        $this->app->jsonHalt($this->errorPayload($message, $code), $code);
    }

    /** @param array<string, string> $fields */
    public function validation(string $message, array $fields): void
    {
        parent::ok($this->errorPayload($message, 400, $fields), 400);
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function errorPayload(string $message, int $status, array $fields = []): array
    {
        $codes = [400 => 'VALIDATION', 401 => 'UNAUTHORIZED', 403 => 'FORBIDDEN',
            404 => 'NOT_FOUND', 405 => 'METHOD_NOT_ALLOWED', 409 => 'CONFLICT',
            500 => 'INTERNAL_ERROR', 503 => 'UNAVAILABLE'];
        return ['erreur' => [
            'code' => $codes[$status] ?? 'ERROR',
            'message' => $message,
            'champs' => (object) $fields,
        ]];
    }
}
