<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\FormValidation;
use PHPUnit\Framework\TestCase;

class FormValidationTest extends TestCase
{
    public function testLengthsMatchHtmlForAsciiAccentsAndSupplementaryCharacters(): void
    {
        self::assertSame(0, FormValidation::length(''));
        self::assertSame(12, FormValidation::length('Motdepasse12'));
        self::assertSame(6, FormValidation::length(str_repeat('é', 6)));
        self::assertSame(12, FormValidation::length(str_repeat('😀', 6)));
        self::assertSame(150, FormValidation::length(str_repeat('😀', 75)));
    }
}
