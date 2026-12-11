<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Navigation;
use PHPUnit\Framework\TestCase;

class NavigationTest extends TestCase
{
    public function testOnlyTheListFiltersAreKeptAndEncoded(): void
    {
        self::assertSame('clients?q=Rasoa%20%26%20fils&sort=name&direction=desc&page=2', Navigation::listPath('clients', [
            'page' => 2, 'q' => 'Rasoa & fils', 'sort' => 'name', 'direction' => 'desc', 'csrf_token' => 'private', 'role' => 'admin',
        ]));
        self::assertSame('commandes?status=validated&date_from=2026-12-01&page=3', Navigation::returnPath('commandes',
            'commandes?status=validated&date_from=2026-12-01&page=3'));
        self::assertSame('produits?category_id=2', Navigation::returnPath('produits', 'produits?category_id=2&q[]=bad'));
    }

    /**
     * @dataProvider unsafePaths
     * @param mixed $candidate
     */
    public function testUntrustedReturnPathsCannotLeaveTheirList($candidate): void
    {
        self::assertSame('clients', Navigation::returnPath('clients', $candidate));
    }

    /** @return array<string, array{mixed}> */
    public static function unsafePaths(): array
    {
        return ['external' => ['https://example.com/clients'], 'protocol relative' => ['//example.com/clients'],
            'different list' => ['produits?page=2'], 'header injection' => ["clients?x=1\r\nX-Test: bad"],
            'array' => [[]], 'null' => [null], 'backslash' => ['clients\\evil'], 'fragment' => ['clients#evil'],
            'encoded traversal' => ['%63lients'], 'absolute path' => ['/clients']];
    }
}
