<?php

declare(strict_types=1);

namespace App\Utils;

use DomainException;

class OrderValidationException extends DomainException
{
    /** @var list<string> */
    private $errors;

    /** @param list<string> $errors */
    public function __construct(array $errors)
    {
        parent::__construct('La commande contient des erreurs.');
        $this->errors = $errors;
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
