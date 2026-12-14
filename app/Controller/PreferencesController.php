<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\UserPreference;
use App\Utils\Config;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class PreferencesController
{
    /** @var Engine */
    private $app;
    /** @var SimplePdo */
    private $db;
    /** @var Session */
    private $session;
    /** @var Config */
    private $config;

    public function __construct(Engine $app, SimplePdo $db, Session $session, Config $config)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->config = $config;
    }

    public function index(): void
    {
        $userId = $this->userId();
        if ($userId === null) {
            return;
        }
        $preference = (new UserPreference($this->db))->findByUserId($userId);
        $noticeKey = $this->session->get('preferences_notice');
        $this->session->delete('preferences_notice');
        $notifications = $preference !== null ? $preference->notificationsEnabled() : true;
        $this->form(
            $preference !== null ? $preference->language() : UserPreference::DEFAULT_LANGUAGE,
            is_string($noticeKey) ? $noticeKey : '',
            [],
            $notifications
        );
    }

    public function save(): void
    {
        $userId = $this->userId();
        if ($userId === null) {
            return;
        }
        $data = $this->app->request()->data->getData();
        $language = is_string($data['language'] ?? null) ? $data['language'] : '';
        $notifications = isset($data['notifications']) && $data['notifications'] === '1' ? 1 : 0;
        if (!in_array($language, UserPreference::SUPPORTED_LANGUAGES, true)) {
            $this->app->response()->status(422);
            $current = (new UserPreference($this->db))->findByUserId($userId);
            $this->form(
                $current !== null ? $current->language() : UserPreference::DEFAULT_LANGUAGE,
                '',
                ['language' => 'preferences.error.language', 'notifications' => $notifications],
                null
            );
            return;
        }

        $preference = (new UserPreference($this->db))->findByUserId($userId);
        if ($preference === null) {
            $preference = new UserPreference($this->db);
            $preference->copyFrom(['user_id' => $userId, 'language' => $language, 'notifications_enabled' => $notifications])->save();
        } else {
            $preference->copyFrom(['language' => $language, 'notifications_enabled' => $notifications])->save();
        }

        $this->session->set('preferences_notice', 'preferences.saved');
        $this->app->redirect($this->config->baseUrl() . 'preferences');
    }

    private function userId(): ?int
    {
        $id = $this->session->get('user_id');
        return is_int($id) ? $id : null;
    }

    /** @param array<string, string> $errors */
    private function form(string $currentLanguage, string $noticeKey, array $errors, ?bool $notifications = null): void
    {
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('preferences/index', [
            'current_language' => $currentLanguage,
            'notice_key' => $noticeKey,
            'errors' => $errors,
            'languages' => ['fr' => 'Français', 'en' => 'English'],
            'notifications' => $notifications ?? true,
        ]);
    }
}
