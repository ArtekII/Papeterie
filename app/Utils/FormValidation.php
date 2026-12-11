<?php

declare(strict_types=1);

namespace App\Utils;

final class FormValidation
{
    /** Match HTML minlength/maxlength: supplementary Unicode characters count twice. */
    public static function length(string $value): int
    {
        return (int) (strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2);
    }
}
