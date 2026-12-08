<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Client;
use flight\database\SimplePdo;
use flight\Engine;

class ClientController
{
    private const PER_PAGE = 10;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /**
     * @param Engine $app
     */
    public function __construct(Engine $app, SimplePdo $db)
    {
        $this->app = $app;
        $this->db = $db;
    }

    public function index(): void
    {
        $page = (int) $this->app->request()->query['page'];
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
            'SELECT * FROM clients WHERE deleted_at IS NULL ORDER BY id DESC LIMIT ? OFFSET ?',
            [self::PER_PAGE, $offset]
        );

        $this->app->render('clients/index', [
            'clients' => $clients,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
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

        $this->app->redirect($this->clientsUrl());
    }

    /**
     * @param string|int $id
     */
    public function show($id): void
    {
        $client = $this->db->fetchRow(
            'SELECT * FROM clients WHERE id = ? AND deleted_at IS NULL',
            [(int) $id]
        );

        if ($client === null) {
            $this->app->halt(404, 'Client introuvable');
            return;
        }

        $this->app->render('clients/show', [
            'client' => $client,
        ]);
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
     * @return array{name:string,email:?string,phone:?string,address:?string}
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
     * @param array{name:string,email:?string,phone:?string,address:?string} $client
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

    private function clientsUrl(): string
    {
        $baseUrl = (string) $this->app->get('flight.base_url');

        return rtrim($baseUrl, '/') . '/clients';
    }
}
