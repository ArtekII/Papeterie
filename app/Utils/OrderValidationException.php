<?php

declare(strict_types=1);

namespace App\Utils;

use DomainException;

class OrderValidationException extends DomainException
{
    /** @var list<string> */
    private $errors;

    /** @var array<string, string> */
    private $fieldErrors;

    /**
     * @param list<string> $errors
     * @param array<string, string> $fieldErrors Field paths such as lines.0.quantity.
     */
    public function __construct(array $errors, array $fieldErrors = [])
    {
        parent::__construct('La commande contient des erreurs.');
        $this->errors = $errors;
        $this->fieldErrors = $fieldErrors;
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return array<string, string> */
    public function fieldErrors(): array
    {
        return $this->fieldErrors;
    }
}
