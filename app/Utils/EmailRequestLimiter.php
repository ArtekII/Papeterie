<?php

declare(strict_types=1);

namespace App\Utils;

use flight\database\SimplePdo;

class EmailRequestLimiter
{
    /** @var SimplePdo */
    private $db;

    public function __construct(SimplePdo $db)
    {
        $this->db = $db;
    }

    /** Returns zero when accepted, otherwise the number of seconds to wait. */
    public function request(string $email, string $purpose = 'reset', ?int $now = null): int
    {
        $now = $now ?? time();
        $hash = hash('sha256', $purpose . ':' . strtolower(trim($email)));
        $this->db->runQuery('DELETE FROM password_reset_requests WHERE requested_at <= ?', [$now - 900]);
        // A single SQLite write statement serializes the count and insertion across connections.
        $statement = $this->db->runQuery(
            'INSERT INTO password_reset_requests (email_hash, requested_at)
             SELECT ?, ? WHERE (SELECT COUNT(*) FROM password_reset_requests WHERE email_hash = ? AND requested_at > ?) < 3',
            [$hash, $now, $hash, $now - 900]
        );
        if ($statement->rowCount() === 1) {
            return 0;
        }
        $oldest = (int) $this->db->fetchField('SELECT MIN(requested_at) FROM password_reset_requests WHERE email_hash = ? AND requested_at > ?', [$hash, $now - 900]);
        return max(1, $oldest + 900 - $now);
    }
}
