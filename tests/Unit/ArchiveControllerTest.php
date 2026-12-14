<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ArchiveController;
use App\Utils\ArchiveManager;
use App\Utils\Config;
use App\Utils\Permissions;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use flight\Session;
use flight\util\Collection;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArchiveFixture;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class ArchiveControllerTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var Engine */
    private $app;
    /** @var Response */
    private $response;
    /** @var ArchiveController */
    private $controller;
    /** @var array<string, mixed> */
    private $values = ['user_id' => 1];
    /** @var array<string, mixed> */
    private $rendered = [];
    /** @var string */
    private $template = '';

    protected function setUp(): void
    {
        $this->db = ArchiveFixture::database();
        $this->app = new Engine();
        $this->response = new Response();
        $this->app->map('response', function (): Response { return $this->response; });
        $this->app->map('render', function (string $template, array $data = []): void {
            $this->template = $template;
            $this->rendered = $data;
        });
        $this->app->map('halt', function (int $status, string $message = ''): void {
            $this->response->status($status);
            $this->response->write($message);
        });
        $session = $this->createMock(Session::class);
        $session->method('get')->willReturnCallback(function (string $key) { return $this->values[$key] ?? null; });
        $session->method('set')->willReturnCallback(function (string $key, $value) use ($session): Session {
            $this->values[$key] = $value;
            return $session;
        });
        $session->method('delete')->willReturnCallback(function (string $key) use ($session): Session {
            unset($this->values[$key]);
            return $session;
        });
        $this->controller = new ArchiveController($this->app, $session, new Config(['app' => ['base_url' => '/shop']]),
            new ArchiveManager($this->db, new Permissions(), new \App\Utils\AuditLogger($this->db)));
        $this->request();
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $data
     */
    private function request(array $query = [], array $data = []): void
    {
        $request = (object) ['query' => new Collection($query), 'data' => new Collection($data)];
        $this->app->map('request', static function () use ($request) { return $request; });
    }

    private function html(string $role = 'admin'): string
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        return $twig->render($this->template . '.twig', [
            'base_url' => '/shop/', 'csp_nonce' => 'nonce', 'authenticated' => true, 'current_user' => null,
            'logout_csrf' => 'csrf', 'form_csrf' => 'csrf', 'permissions' => (new Permissions())->forRole($role),
        ] + $this->rendered);
    }

    public function testIndexAndConfirmationGetDoNotMutateAnyData(): void
    {
        $this->controller->index();
        self::assertSame('archives/index', $this->template);
        self::assertSame(2, $this->rendered['total']);
        self::assertCount(5, $this->rendered['types']);
        self::assertStringContainsString('/shop/archives/clients/2/archiver', $this->html());
        $this->controller->confirmArchive('clients', '2');
        self::assertSame('archives/confirm', $this->template);
        $html = $this->html();
        self::assertStringContainsString('method="post"', $html);
        self::assertStringContainsString('name="csrf_token" value="csrf"', $html);
        self::assertStringContainsString('/shop/js/forms.js" nonce="nonce"', $html);
        self::assertNull($this->db->fetchField('SELECT deleted_at FROM clients WHERE id = 2'));
    }

    public function testArchivePostRedirectsAndShowsASingleSuccessNotice(): void
    {
        $this->controller->archive('clients', '2');
        self::assertSame(303, $this->response->status());
        self::assertSame('/shop/archives?type=clients&etat=actifs', $this->response->getHeader('Location'));
        self::assertNotNull($this->db->fetchField('SELECT deleted_at FROM clients WHERE id = 2'));
        $this->controller->index();
        self::assertNotSame('', $this->rendered['notice']);
        $this->controller->index();
        self::assertSame('', $this->rendered['notice']);
    }

    public function testPurgeRequiresAnExplicitConfirmationAndPreservesTheRecordUntilThen(): void
    {
        $this->db->exec("UPDATE clients SET deleted_at = '2026-12-11' WHERE id = 2");
        $this->controller->confirmPurge('clients', '2');
        $html = $this->html();
        self::assertStringContainsString('type="checkbox" name="confirmed" value="1" required', $html);
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM clients WHERE id = 2'));
        foreach ([[], ['confirmed' => ['1']]] as $data) {
            $this->request([], $data);
            $this->controller->purge('clients', '2');
            self::assertSame(422, $this->response->status());
            self::assertStringContainsString('aria-invalid="true" aria-describedby="action-error"', $this->html());
            self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM clients WHERE id = 2'));
        }
        $this->request([], ['confirmed' => '1']);
        $this->controller->purge('clients', '2');
        self::assertSame(303, $this->response->status());
        self::assertSame('/shop/archives?type=clients&etat=archives', $this->response->getHeader('Location'));
        self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM clients WHERE id = 2'));
    }

    public function testManagerCannotPurgeEvenWithAForgedPostOrDirectUrl(): void
    {
        $this->values['user_id'] = 2;
        $this->db->exec("UPDATE clients SET deleted_at = '2026-12-11' WHERE id = 2");
        $this->request(['type' => 'clients', 'etat' => 'archives']);
        $this->controller->index();
        self::assertArrayNotHasKey('users', $this->rendered['types']);
        self::assertStringNotContainsString('/clients/2/supprimer', $this->html('manager'));
        $this->controller->confirmPurge('clients', '2');
        self::assertSame(403, $this->response->status());
        $this->request([], ['confirmed' => '1']);
        $this->controller->purge('clients', '2');
        self::assertSame(403, $this->response->status());
        self::assertSame(1, (int) $this->db->fetchField('SELECT COUNT(*) FROM clients WHERE id = 2'));
    }

    public function testBlockedRelationsShowTheReasonAndNoDestructiveForm(): void
    {
        $this->db->exec("UPDATE clients SET deleted_at = '2026-12-11' WHERE id = 1");
        $this->controller->confirmPurge('clients', '1');
        self::assertNotSame('', $this->rendered['record']['blocked_reason']);
        self::assertStringNotContainsString('action="/shop/archives/clients/1/supprimer"', $this->html());
        $this->request([], ['confirmed' => '1']);
        $this->controller->purge('clients', '1');
        self::assertSame(409, $this->response->status());
        self::assertStringContainsString('role="alert"', $this->html());
        self::assertSame(4, (int) $this->db->fetchField('SELECT COUNT(*) FROM orders WHERE client_id = 1'));
    }

    public function testIndexRejectsUnknownTypesAndUnauthorizedAccounts(): void
    {
        $this->request(['type' => 'clients; DROP TABLE users']);
        $this->controller->index();
        self::assertSame(404, $this->response->status());
        $this->request();
        foreach ([0, 3] as $id) {
            $this->values['user_id'] = $id;
            $this->controller->index();
            self::assertSame(403, $this->response->status());
        }
        $this->values['user_id'] = 1;
        $this->controller->confirmArchive('clients', '99999999999999999999999999999');
        self::assertSame(404, $this->response->status());
    }

    public function testArchiveLabelsAreEscapedAndPaginationPreservesTheSelectedList(): void
    {
        $this->db->runQuery('UPDATE clients SET name = ? WHERE id = 2', ['<script>alert(1)</script>']);
        for ($id = 3; $id <= 30; $id++) {
            $this->db->runQuery('INSERT INTO clients (id, name) VALUES (?, ?)', [$id, 'Client ' . $id]);
        }
        $this->request(['type' => 'clients', 'etat' => 'actifs', 'page' => '2']);
        $this->controller->index();
        $html = $this->html();
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('type=clients&amp;etat=actifs&amp;page=1', $html);
        self::assertSame(2, $this->rendered['page']);
        self::assertStringContainsString('Aucun élément', $this->emptyArchivedListHtml());
    }

    private function emptyArchivedListHtml(): string
    {
        $this->request(['type' => 'clients', 'etat' => 'archives']);
        $this->controller->index();
        return $this->html();
    }

    public function testRestoreRedirectsBackToCorbeilleAndShowsSuccess(): void
    {
        $this->controller->archive('clients', '2');
        $this->controller->restore('clients', '2');
        self::assertSame(303, $this->response->status());
        self::assertSame('/shop/archives?type=clients&etat=archives', $this->response->getHeader('Location'));
        self::assertNull($this->db->fetchField('SELECT deleted_at FROM clients WHERE id=2'));
        self::assertSame('Élément restauré.', $this->values['archive_notice']);
        self::assertSame('restore', $this->db->fetchField('SELECT action FROM audit_logs ORDER BY id DESC LIMIT 1'));
    }
}
