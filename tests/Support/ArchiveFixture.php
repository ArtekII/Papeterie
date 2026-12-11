<?php

declare(strict_types=1);

namespace Tests\Support;

use flight\database\SimplePdo;
use PDO;
use RuntimeException;

final class ArchiveFixture
{
    public static function database(): SimplePdo
    {
        $db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = file_get_contents(__DIR__ . '/../../schema.sql');
        if ($schema === false) throw new RuntimeException('Test schema missing.');
        $db->exec($schema);
        $db->exec("INSERT INTO users (id, name, email, password_hash, role) VALUES
            (1, 'Admin', 'admin@example.test', 'unused', 'admin'),
            (2, 'Manager', 'manager@example.test', 'unused', 'manager'),
            (3, 'Seller', 'seller@example.test', 'unused', 'user'),
            (4, 'Other admin', 'other@example.test', 'unused', 'admin'),
            (5, 'Unused account', 'unused@example.test', 'unused', 'user')");
        $db->exec("INSERT INTO categories (id, name) VALUES (1, 'Used category'), (2, 'Free category')");
        $db->exec("INSERT INTO products (id, category_id, name, price, stock) VALUES
            (1, 1, 'Used product', 100, 10), (2, 1, 'Free product', 200, 20)");
        $db->exec("INSERT INTO clients (id, name, email) VALUES (1, 'Used client', 'client@example.test'), (2, 'Free client', NULL)");
        $db->exec("INSERT INTO orders (id, client_id, user_id, status, total, ordered_at) VALUES
            (1, 1, 3, 'draft', 100, '2026-12-01 12:00:00'),
            (2, 1, 3, 'validated', 100, '2026-12-02 12:00:00'),
            (3, 1, 3, 'delivered', 100, '2026-12-03 12:00:00'),
            (4, 1, 3, 'cancelled', 100, '2026-12-04 12:00:00')");
        $db->exec("INSERT INTO order_lines (order_id, product_id, quantity, unit_price, line_total) VALUES
            (1, 1, 1, 100, 100), (2, 1, 1, 100, 100), (3, 1, 1, 100, 100), (4, 1, 1, 100, 100)");
        $db->exec('UPDATE users SET email_verified_at = CURRENT_TIMESTAMP');
        return $db;
    }
}
