<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Client;
use App\Utils\FormValidation;
use App\Utils\Navigation;
use App\Utils\ArchiveManager;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

/**
 * Clients: reads the request, validates it and renders the page.
 * Every database access goes through the Client model.
 */
class ClientController
{
    private const PER_PAGE = 10;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Session|null */
    private $session;
    /** @var ArchiveManager */
    private $archives;

    /**
     * @param Engine $app
     */
    public function __construct(Engine $app, SimplePdo $db, ArchiveManager $archives, ?Session $session = null)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->archives = $archives;
    }

    public function index(): void
    {
        $rawSearch = $this->app->request()->query['q'] ?? '';
        $search = is_string($rawSearch) ? trim($rawSearch) : '';
        $search = mb_substr($search, 0, 100);

        $rawSort = $this->app->request()->query['sort'] ?? 'name';

        $sort = is_string($rawSort)
            && array_key_exists($rawSort, Client::SORT_COLUMNS)
            ? $rawSort
            : 'name';

        $rawDirection = $this->app->request()->query['direction'] ?? 'asc';
        $direction = $rawDirection === 'desc' ? 'desc' : 'asc';

        $page = (int) ($this->app->request()->query['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }

        $total = $this->clients()->countActive($search);        
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * self::PER_PAGE;

        $this->app->render('clients/index', [
            'q' => $search,
            'clients' => $this->forView(
                $this->clients()->activePage(
                    self::PER_PAGE,
                    $offset,
                    $search,
                    $sort,
                    $direction)),            
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
            'first' => $total === 0 ? 0 : $offset + 1,
            'last' => min($offset + self::PER_PAGE, $total),
            'flash' => $this->pullFlash(),
            'sort' => $sort,
            'direction' => $direction,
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
        $input = $this->readClientInput();
        $errors = $this->validateClient($input);

        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->app->render('clients/form', [
                'client' => $input,
                'errors' => $errors,
                'mode' => 'create',
            ]);
            return;
        }

        $client = $this->clients();
        $this->fill($client, $input);
        $client->insert();

        $this->flash('Client enregistré.');
        $this->app->redirect($this->clientsUrl());
    }

    /**
     * @param string|int $id
     */
    public function show($id): void
    {
        $client = $this->clients()->activeById((int) $id);
        if ($client === null) {
            $this->notFound((int) $id);
            return;
        }

        $this->app->render('clients/show', [
            'client' => $client->toArray(),
        ]);
    }

    /**
     * @param string|int $id
     */
    public function edit($id): void
    {
        $client = $this->clients()->activeById((int) $id);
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
        $client = $this->clients()->activeById($id);
        if ($client === null) {
            $this->notFound($id);
            return;
        }

        $input = $this->readClientInput();
        $input['id'] = $id;
        $errors = $this->validateClient($input, $id);

        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->app->render('clients/form', [
                'client' => $input,
                'errors' => $errors,
                'mode' => 'edit',
            ]);
            return;
        }

        $this->fill($client, $input);
        $client->save();

        $this->flash('Client mis à jour.');
        $this->app->redirect($this->clientsUrl());
    }

    /**
     * @param string|int $id
     */
    public function deleteConfirm($id): void
    {
        $client = $this->clients()->activeById((int) $id);
        if ($client === null) {
            $this->notFound((int) $id);
            return;
        }

        $this->app->render('clients/delete', [
            'client' => $client->toArray(),
        ]);
    }

    /**
     * @param string|int $id
     */
    public function destroy($id): void
    {
        $id = (int) $id;
        $client = $this->clients()->activeById($id);
        if ($client === null) {
            $this->notFound($id);
            return;
        }

        $actorId = $this->session !== null ? $this->session->get('user_id') : null;
        try {
            $this->archives->archive(is_int($actorId) ? $actorId : 0, 'clients', $id);
        } catch (\DomainException $exception) {
            $this->app->halt($exception->getCode(), $exception->getMessage());
            return;
        }

        $this->flash('Client supprimé.');
        $this->app->redirect($this->clientsUrl());
    }

    /** A fresh model: ActiveRecord keeps query state, so each lookup starts clean. */
    private function clients(): Client
    {
        return new Client($this->db);
    }

    /**
     * Views get plain arrays: Twig would otherwise call ActiveRecord's query
     * methods when a column is empty (client.email on a NULL e-mail).
     *
     * @param list<Client> $clients
     * @return list<array<string, mixed>>
     */
    private function forView(array $clients): array
    {
        return array_map(static function (Client $client): array {
            return $client->toArray();
        }, $clients);
    }

    /** @param array{name:string,email:?string,phone:?string,address:?string,id?:int} $input */
    private function fill(Client $client, array $input): void
    {
        $client->name = $input['name'];
        $client->email = $input['email'];
        $client->phone = $input['phone'];
        $client->address = $input['address'];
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
     * @return array{id:int,name:string,email:?string,phone:?string,address:?string}
     */
    private function clientToFormData(Client $client): array
    {
        return [
            'id' => (int) $client->id,
            'name' => (string) $client->name,
            'email' => $client->email,
            'phone' => $client->phone,
            'address' => $client->address,
        ];
    }

    /**
     * @return array{name:string,email:?string,phone:?string,address:?string}
     */
    private function readClientInput(): array
    {
        $data = $this->app->request()->data;

        return [
            'name' => $this->inputString($data->name ?? null),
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
        $trimmed = $this->inputString($value);
        if ($trimmed === '') {
            return null;
        }

        return $trimmed;
    }

    /** @param mixed $value */
    private function inputString($value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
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
        } elseif (FormValidation::length($client['name']) > 150) {
            $errors['name'] = 'Le nom est trop long (150 caractères max.).';
        }

        if ($client['email'] !== null) {
            if (FormValidation::length($client['email']) > 150) {
                $errors['email'] = "L'email est trop long (150 caractères max.).";
            } elseif (filter_var($client['email'], FILTER_VALIDATE_EMAIL) === false) {
                $errors['email'] = "L'email n'est pas valide.";
            } elseif ($this->clients()->emailTaken($client['email'], $ignoreId ?? 0)) {
                $errors['email'] = 'Cet email est déjà utilisé par un autre client.';
            }
        }

        if ($client['phone'] !== null && FormValidation::length($client['phone']) > 30) {
            $errors['phone'] = 'Le téléphone est trop long (30 caractères max.).';
        }

        if ($client['address'] !== null && FormValidation::length($client['address']) > 255) {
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

        $path = Navigation::returnPath('clients', $this->app->request()->data->return_to ?? ($this->session !== null ? $this->session->get('navigation.clients') : null));
        $this->app->response()->status(303);
        return rtrim($baseUrl, '/') . '/' . $path;
    }
}
