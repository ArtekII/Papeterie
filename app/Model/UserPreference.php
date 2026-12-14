<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use flight\database\SimplePdo;

/**
 * One preferences row per account (server-side, so it survives logout).
 *
 * @property int    $id
 * @property int    $user_id
 * @property string $language
 * @property int    $notifications_enabled
 * @property string $created_at
 * @property string $updated_at
 */
class UserPreference extends ActiveRecord
{
    public const DEFAULT_LANGUAGE = 'fr';
    public const SUPPORTED_LANGUAGES = ['fr', 'en'];

    public function __construct(SimplePdo $db)
    {
        parent::__construct($db, 'user_preferences', ['timestamps' => true]);
    }

    /** @return array{language: string, notifications_enabled: int} */
    public static function defaults(): array
    {
        return [
            'language' => self::DEFAULT_LANGUAGE,
            'notifications_enabled' => 1,
        ];
    }

    public function findByUserId(int $userId): ?self
    {
        $this->eq('user_id', $userId)->find();
        return $this->isHydrated() ? $this : null;
    }

    public function language(): string
    {
        return in_array($this->language, self::SUPPORTED_LANGUAGES, true)
            ? $this->language
            : self::DEFAULT_LANGUAGE;
    }

    public function notificationsEnabled(): bool
    {
        return (int) $this->notifications_enabled === 1;
    }
}
