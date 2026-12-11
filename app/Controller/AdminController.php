<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\AdminJournal;
use App\Utils\Config;
use DomainException;
use flight\Engine;
use flight\Session;

class AdminController
{
    /** @var Engine */
    private $app;
    /** @var Session */
    private $session;
    /** @var Config */
    private $config;
    /** @var AdminJournal */
    private $journal;

    public function __construct(Engine $app, Session $session, Config $config, AdminJournal $journal)
    {
        $this->app = $app;
        $this->session = $session;
        $this->config = $config;
        $this->journal = $journal;
    }

    public function journal(): void
    {
        try {
            $data = $this->journal->listing($this->actorId(), $this->app->request()->query->getData());
        } catch (DomainException $exception) {
            $this->app->halt($exception->getCode(), $exception->getMessage());
            return;
        }
        $this->app->render('admin/journal', $data);
    }

    public function users(): void
    {
        $this->usersForm();
    }

    public function changeRole(string $id): void
    {
        $data = $this->app->request()->data;
        $expected = $this->session->get('auth_csrf');
        if (!is_string($data['csrf_token']) || !is_string($expected) || !hash_equals($expected, $data['csrf_token'])) {
            $this->app->halt(403, 'Le formulaire a expiré.');
            return;
        }
        try {
            $this->journal->changeRole($this->actorId(), (int) $id, is_string($data['role']) ? $data['role'] : '');
        } catch (DomainException $exception) {
            $this->app->response()->status($exception->getCode());
            $this->usersForm($exception->getMessage());
            return;
        }
        $this->app->response()->status(303);
        $path = (int) $id === $this->actorId() && $data['role'] !== 'admin' ? 'compte' : 'admin/journal?action=role_changed';
        $this->app->response()->header('Location', $this->config->baseUrl() . $path);
    }

    private function usersForm(string $error = ''): void
    {
        try {
            $users = $this->journal->users($this->actorId());
        } catch (DomainException $exception) {
            $this->app->halt($exception->getCode(), $exception->getMessage());
            return;
        }
        $this->app->render('admin/users', ['users' => $users, 'error' => $error]);
    }

    private function actorId(): int
    {
        $id = $this->session->get('user_id');
        return is_int($id) ? $id : 0;
    }
}
