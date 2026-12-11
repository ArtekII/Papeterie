<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password_hash
 * @property string|null $deleted_at
 * @property string|null $password_reset_token
 * @property string|null $password_reset_expires_at
 * @property string $role
 * @method self select(string $fields)
 * @method self order(string $fields)
 */
class User extends ActiveRecord
{
    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'users');
    }

    public function activeByEmail(string $email): ?self
    {
        $this->eq('email', $email)->find();
        return $this->isHydrated() && $this->deleted_at === null ? $this : null;
    }

    public function activeById(int $id): ?self
    {
        $this->find($id);
        return $this->isHydrated() && $this->deleted_at === null ? $this : null;
    }

    public function emailExists(string $email): bool
    {
        return $this->eq('email', $email)->find()->isHydrated();
    }

    public function activeByPasswordResetToken(string $token): ?self
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return null;
        }
        $this->eq('password_reset_token', $token)->find();
        if (!$this->isHydrated() || $this->deleted_at !== null || $this->password_reset_expires_at === null) {
            return null;
        }
        $expiration = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $this->password_reset_expires_at);
        return $expiration !== false && $expiration->format('Y-m-d H:i:s') === $this->password_reset_expires_at
            && $expiration->getTimestamp() > time() ? $this : null;
    }

    public function consumePasswordResetToken(string $token, string $passwordHash): bool
    {
        if (!$this->isHydrated() || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        // One conditional UPDATE changes the password and consumes the token together.
        $changed = $this->resetQueryData()->eq('id', (int) $this->id)
            ->eq('password_reset_token', $token)->gt('password_reset_expires_at', $now)
            ->isNull('deleted_at')->updateAll([
                'password_hash' => $passwordHash,
                'password_reset_token' => null,
                'password_reset_expires_at' => null,
                'updated_at' => $now,
            ]);
        $this->resetQueryData();
        return $changed === 1;
    }
}
