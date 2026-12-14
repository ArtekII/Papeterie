<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\ArchiveManager;
use App\Utils\Config;
use App\Utils\Navigation;
use DomainException;
use flight\Engine;
use flight\Session;

class ArchiveController
{
    /** @var Engine */
    private $app;
    /** @var Session */
    private $session;
    /** @var Config */
    private $config;
    /** @var ArchiveManager */
    private $archives;

    public function __construct(Engine $app, Session $session, Config $config, ArchiveManager $archives)
    {
        $this->app = $app;
        $this->session = $session;
        $this->config = $config;
        $this->archives = $archives;
    }

    public function index(): void
    {
        $query = $this->app->request()->query;
        $type = is_string($query['type'] ?? null) ? $query['type'] : 'clients';
        $archived = ($query['etat'] ?? '') === 'archives';
        $rawPage = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            $types = $this->archives->typesFor($this->actorId());
            $data = $this->archives->listing($this->actorId(), $type, $archived, $rawPage !== false ? $rawPage : 1);
        } catch (DomainException $exception) {
            $this->app->halt($exception->getCode(), $exception->getMessage());
            return;
        }
        $notice = $this->session->get('archive_notice');
        $this->session->delete('archive_notice');
        $this->app->render('archives/index', $data + [
            'types' => $types,
            'entity_type' => $type,
            'archived' => $archived,
            'notice' => is_string($notice) ? $notice : '',
        ]);
    }

    public function confirmArchive(string $type, string $id): void
    {
        $this->confirmation($type, $id, false);
    }

    public function archive(string $type, string $id): void
    {
        $this->submit($type, $id, false);
    }

    public function confirmPurge(string $type, string $id): void
    {
        $this->confirmation($type, $id, true);
    }

    public function purge(string $type, string $id): void
    {
        $this->submit($type, $id, true);
    }

    public function restore(string $type, string $rawId): void
    {
        $id = $this->id($rawId);
        if ($id === null) {
            return;
        }

        try {
            $this->archives->restore($this->actorId(), $type, $id);
        } catch (DomainException $exception) {
            $this->app->halt(
                $exception->getCode(),
                $exception->getMessage()
            );
            return;
        }

        $this->session->set('archive_notice', 'Élément restauré.');
        $this->app->response()->status(303);
        $this->app->response()->header(
            'Location',
            $this->config->baseUrl() . Navigation::listPath('archives', [
                'type' => $type,
                'etat' => 'archives',
            ])
        );
    }

    private function submit(string $type, string $rawId, bool $permanent): void
    {
        $id = $this->id($rawId);
        if ($id === null) return;
        $confirmed = $this->app->request()->data['confirmed'] === '1';
        try {
            // Authorization and object state are checked even when confirmation is missing.
            $this->archives->describe($this->actorId(), $type, $id, $permanent);
            if ($permanent && !$confirmed) {
                $this->app->response()->status(422);
                $this->confirmation($type, $rawId, true, 'Confirmez la suppression définitive avant de continuer.');
                return;
            }
            if ($permanent) $this->archives->purge($this->actorId(), $type, $id);
            else $this->archives->archive($this->actorId(), $type, $id);
        } catch (DomainException $exception) {
            if (in_array($exception->getCode(), [403, 404], true)) {
                $this->app->halt($exception->getCode(), $exception->getMessage());
            } else {
                $this->app->response()->status($exception->getCode());
                $this->confirmation($type, $rawId, $permanent, $exception->getMessage(), $confirmed);
            }
            return;
        }
        $this->session->set('archive_notice', $permanent ? 'Élément supprimé définitivement.' : 'Élément archivé.');
        $this->app->response()->status(303);
        $candidate = $this->app->request()->data['return_to'] ?? $this->session->get('navigation.archives');
        $path = Navigation::returnPath('archives', $candidate);
        $query = [];
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $query = ['type' => $type, 'etat' => $permanent ? 'archives' : 'actifs'] + $query;
        $this->app->response()->header('Location', $this->config->baseUrl() . Navigation::listPath('archives', $query));
    }

    private function confirmation(string $type, string $rawId, bool $permanent, string $error = '', bool $confirmed = false): void
    {
        $id = $this->id($rawId);
        if ($id === null) return;
        try {
            $record = $this->archives->describe($this->actorId(), $type, $id, $permanent);
        } catch (DomainException $exception) {
            $this->app->halt($exception->getCode(), $exception->getMessage());
            return;
        }
        $this->app->render('archives/confirm', [
            'record' => $record,
            'entity_type' => $type,
            'permanent' => $permanent,
            'action_error' => $error,
            'confirmed' => $confirmed,
        ]);
    }

    private function id(string $raw): ?int
    {
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->app->halt(404, 'Élément introuvable.');
            return null;
        }
        return $id;
    }

    private function actorId(): int
    {
        $id = $this->session->get('user_id');
        return is_int($id) ? $id : 0;
    }
}
