<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use flight\util\Collection;

class ClientController
{
    private const PER_PAGE = 10;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Session|null */
    private $session;

    /**
     * @param Engine $app
     */
    public function __construct(Engine $app, SimplePdo $db, ?Session $session = null)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
    }

    public function index(): void
    {
        $page = (int) ($this->app->request()->query['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }

        $totalRow = $this->db->fetchRow(
            'SELECT COUNT(*) AS total FROM clients WHERE deleted_at IS NULL'
        );
        $total = (int) ($totalRow['total'] ?? 0);
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $offset = ($page - 1) * self::PER_PAGE;
        $clients = $this->db->fetchAll(
            'SELECT c.*,
                    (SELECT COUNT(*) FROM orders o WHERE o.client_id = c.id AND o.deleted_at IS NULL) AS order_count
             FROM clients c
             WHERE c.deleted_at IS NULL
             ORDER BY LOWER(c.name), c.id
             LIMIT ? OFFSET ?',
            [self::PER_PAGE, $offset]
        );

        $this->app->render('clients/index', [
            'clients' => $clients,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
            'first' => $total === 0 ? 0 : $offset + 1,
            'last' => min($offset + self::PER_PAGE, $total),
            'flash' => $this->pullFlash(),
        ]);
    }

    public function create(): void
    {
        $this->app->render('clients/form', [
            'client' => $this->emptyClient(),
            'errors' => [],
            'mode' => 'create',
        ]);
    }

    public function store(): void
    {
        $client = $this->readClientInput();
        $errors = $this->validateClient($client);

        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->app->render('clients/form', [
                'client' => $client,
                'errors' => $errors,
                'mode' => 'create',
            ]);
            return;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->insert('clients', [
            'name' => $client['name'],
            'email' => $client['email'],
            'phone' => $client['phone'],
            'address' => $client['address'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->flash('Client enregistré.');
        $this->app->redirect($this->clientsUrl());
    }

    /**
     * @param string|int $id
     */
    public function show($id): void
    {
        $client = $this->findActiveClient((int) $id);
        if ($client === null) {
            $this->notFound((int) $id);
            return;
        }

        $this->app->render('clients/show', [
            'client' => $client,
        ]);
    }

    /**
     * @param string|int $id
     */
    public function edit($id): void
    {
        $client = $this->findActiveClient((int) $id);
        if ($client === null) {
            $this->notFound((int) $id);
            return;
        }

        $this->app->render('clients/form', [
            'client' => $this->clientToFormData($client),
            'errors' => [],
            'mode' => 'edit',
        ]);
    }

    /**
     * @param string|int $id
     */
    public function update($id): void
    {
        $id = (int) $id;
        $existing = $this->findActiveClient($id);
        if ($existing === null) {
            $this->notFound($id);
            return;
        }

        $client = $this->readClientInput();
        $client['id'] = $id;
        $errors = $this->validateClient($client, $id);

        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->app->render('clients/form', [
                'client' => $client,
                'errors' => $errors,
                'mode' => 'edit',
            ]);
            return;
        }

        $this->db->update('clients', [
            'name' => $client['name'],
            'email' => $client['email'],
            'phone' => $client['phone'],
            'address' => $client['address'],
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ? AND deleted_at IS NULL', [$id]);

        $this->flash('Client mis à jour.');
        $this->app->redirect($this->clientsUrl());
    }

    /**
     * @param string|int $id
     */
    public function deleteConfirm($id): void
    {
        $client = $this->findActiveClient((int) $id);
        if ($client === null) {
            $this->notFound((int) $id);
            return;
        }

        $this->app->render('clients/delete', [
            'client' => $client,
        ]);
    }

    /**
     * @param string|int $id
     */
    public function destroy($id): void
    {
        $id = (int) $id;
        $client = $this->findActiveClient($id);
        if ($client === null) {
            $this->notFound($id);
            return;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->update('clients', [
            'deleted_at' => $now,
            'updated_at' => $now,
        ], 'id = ? AND deleted_at IS NULL', [$id]);

        $this->flash('Client supprimé.');
        $this->app->redirect($this->clientsUrl());
    }

    private function findActiveClient(int $id): ?Collection
    {
        $client = $this->db->fetchRow(
            'SELECT * FROM clients WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );

        if ($client instanceof Collection) {
            return $client;
        }

        return null;
    }

    /**
     * @return array{name:string,email:?string,phone:?string,address:?string}
     */
    private function emptyClient(): array
    {
        return [
            'name' => '',
            'email' => '',
            'phone' => '',
            'address' => '',
        ];
    }

    /**
     * @param Collection $client
     * @return array{id:int,name:string,email:?string,phone:?string,address:?string}
     */
    private function clientToFormData(Collection $client): array
    {
        return [
            'id' => (int) ($client['id'] ?? 0),
            'name' => (string) ($client['name'] ?? ''),
            'email' => $client['email'] !== null ? (string) $client['email'] : null,
            'phone' => $client['phone'] !== null ? (string) $client['phone'] : null,
            'address' => $client['address'] !== null ? (string) $client['address'] : null,
        ];
    }

    /**
     * @return array{name:string,email:?string,phone:?string,address:?string,id?:int}
     */
    private function readClientInput(): array
    {
        $data = $this->app->request()->data;

        return [
            'name' => trim((string) ($data->name ?? '')),
            'email' => $this->nullableString($data->email ?? null),
            'phone' => $this->nullableString($data->phone ?? null),
            'address' => $this->nullableString($data->address ?? null),
        ];
    }

    /**
     * @param mixed $value
     */
    private function nullableString($value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));
        if ($trimmed === '') {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param array{name:string,email:?string,phone:?string,address:?string,id?:int} $client
     * @return array<string,string>
     */
    private function validateClient(array $client, ?int $ignoreId = null): array
    {
        $errors = [];

        if ($client['name'] === '') {
            $errors['name'] = 'Le nom est obligatoire.';
        } elseif (mb_strlen($client['name']) > 150) {
            $errors['name'] = 'Le nom est trop long (150 caractères max.).';
        }

        if ($client['email'] !== null) {
            if (mb_strlen($client['email']) > 150) {
                $errors['email'] = "L'email est trop long (150 caractères max.).";
            } elseif (filter_var($client['email'], FILTER_VALIDATE_EMAIL) === false) {
                $errors['email'] = "L'email n'est pas valide.";
            } else {
                $existing = $this->db->fetchRow(
                    'SELECT id FROM clients WHERE email = ? AND deleted_at IS NULL AND id != ?',
                    [$client['email'], $ignoreId ?? 0]
                );
                if ($existing !== null) {
                    $errors['email'] = 'Cet email est déjà utilisé par un autre client.';
                }
            }
        }

        if ($client['phone'] !== null && mb_strlen($client['phone']) > 30) {
            $errors['phone'] = 'Le téléphone est trop long (30 caractères max.).';
        }

        if ($client['address'] !== null && mb_strlen($client['address']) > 255) {
            $errors['address'] = "L'adresse est trop longue (255 caractères max.).";
        }

        return $errors;
    }

    private function notFound(int $id): void
    {
        $this->app->response()->status(404);
        $this->app->render('errors/not_found', [
            'message' => "Le client n° {$id} n’existe pas ou a été supprimé. Le lien est peut-être erroné.",
            'back_path' => 'clients',
            'back_label' => 'Retour à la liste des clients',
            'section' => 'clients',
        ]);
    }

    private function flash(string $message): void
    {
        if ($this->session !== null) {
            $this->session->set('clients_flash', $message);
        }
    }

    private function pullFlash(): ?string
    {
        if ($this->session === null) {
            return null;
        }
        $message = $this->session->get('clients_flash');
        if ($message === null) {
            return null;
        }
        $this->session->delete('clients_flash');

        return is_string($message) ? $message : null;
    }

    private function clientsUrl(): string
    {
        $baseUrl = (string) $this->app->get('flight.base_url');

        return rtrim($baseUrl, '/') . '/clients';
    }
}
