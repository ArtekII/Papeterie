<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Config;
use App\Utils\DatabaseFactory;
use PDOException;
use PHPUnit\Framework\TestCase;

class DatabaseFactoryTest extends TestCase
{
    public function testSqliteForeignKeysApplyToRuntimeConnections(): void
    {
        $db = DatabaseFactory::create(new Config(['database' => ['driver' => 'sqlite', 'file_path' => ':memory:']]));
        $statement = $db->query('PRAGMA foreign_keys');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        self::assertSame(1, (int) $statement->fetchColumn());
        $db->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $db->exec('CREATE TABLE child (parent_id INTEGER REFERENCES parent(id))');
        $this->expectException(PDOException::class);
        $db->exec('INSERT INTO child (parent_id) VALUES (999)');
    }
}
