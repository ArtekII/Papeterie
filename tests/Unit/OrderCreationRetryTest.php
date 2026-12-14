<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\AuditLogger;
use App\Utils\OrderCreator;
use App\Utils\OrderValidationException;
use App\Utils\Permissions;
use DomainException;
use flight\database\SimplePdo;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArchiveFixture;

final class OrderCreationRetryTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var OrderCreator */
    private $creator;

    protected function setUp(): void
    {
        $this->db = ArchiveFixture::database();
        $this->creator = new OrderCreator($this->db, new Permissions(), new AuditLogger($this->db));
    }

    /** @return list<array{product_id:string,quantity:string}> */
    private function rows(): array
    {
        return [['product_id' => '1', 'quantity' => '2'], ['product_id' => '2', 'quantity' => '3']];
    }

    public function testRetryReturnsSameOrderWithoutDuplicatingLinesOrHistory(): void
    {
        $key = str_repeat('a', 64);
        $id = $this->creator->create(3, '1', $this->rows(), $key);
        $this->db->exec('UPDATE products SET price = 999 WHERE id = 1');
        self::assertSame($id, $this->creator->create(3, '1', $this->rows(), $key));
        self::assertSame(5, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders'));
        self::assertSame(2, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines WHERE order_id = ?', [$id]));
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_status_history WHERE order_id = ?', [$id]));
        self::assertSame(800.0, (float) $this->db->fetchField('SELECT total FROM orders WHERE id = ?', [$id]));
    }

    public function testChangedPayloadWithSameKeyIsRejected(): void
    {
        $this->creator->create(3, '1', $this->rows(), str_repeat('a', 64));
        $this->expectException(DomainException::class);
        $this->expectExceptionCode(409);
        $this->creator->create(3, '2', $this->rows(), str_repeat('a', 64));
    }

    public function testKeysAreScopedToTheActorAndNewKeysAllowNewOrders(): void
    {
        $first = $this->creator->create(3, '1', $this->rows(), str_repeat('a', 64));
        self::assertNotSame($first, $this->creator->create(2, '1', $this->rows(), str_repeat('a', 64)));
        self::assertNotSame($first, $this->creator->create(3, '1', $this->rows(), str_repeat('b', 64)));
    }

    public function testValidationRollsBackReservationAndAllowsCorrection(): void
    {
        try {
            $this->creator->create(3, '999', $this->rows(), str_repeat('a', 64));
            self::fail('Invalid client accepted');
        } catch (OrderValidationException $exception) {
            self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM order_creation_requests'));
        }
        self::assertGreaterThan(4, $this->creator->create(3, '1', $this->rows(), str_repeat('a', 64)));
    }

    /** @dataProvider removedOrders */
    public function testRemovedOrderCannotBeRecreatedByRetry(bool $purge): void
    {
        $id = $this->creator->create(3, '1', $this->rows(), str_repeat('a', 64));
        if ($purge) {
            $this->db->runQuery('DELETE FROM order_status_history WHERE order_id = ?', [$id]);
            $this->db->runQuery('DELETE FROM order_lines WHERE order_id = ?', [$id]);
            $this->db->runQuery('DELETE FROM orders WHERE id = ?', [$id]);
        } else {
            $this->db->runQuery('UPDATE orders SET deleted_at = CURRENT_TIMESTAMP WHERE id = ?', [$id]);
        }
        $this->expectException(DomainException::class);
        $this->expectExceptionCode(409);
        $this->creator->create(3, '1', $this->rows(), str_repeat('a', 64));
    }

    /** @return list<array{bool}> */
    public function removedOrders(): array { return [[false], [true]]; }

    public function testRetryReloadsActorPermission(): void
    {
        $this->creator->create(3, '1', $this->rows(), str_repeat('a', 64));
        $this->db->exec('UPDATE users SET deleted_at = CURRENT_TIMESTAMP WHERE id = 3');
        $this->expectException(DomainException::class);
        $this->expectExceptionCode(403);
        $this->creator->create(3, '1', $this->rows(), str_repeat('a', 64));
    }
}
