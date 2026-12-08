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
}
