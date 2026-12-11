<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\AuthController;
use App\Utils\Config;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\Session;
use PDO;
use PHPUnit\Framework\TestCase;

class AuthControllerTest extends TestCase
{
    /** @var SimplePdo */
    private $db;
    /** @var Session&\PHPUnit\Framework\MockObject\MockObject */
    private $session;
    /** @var Engine */
    private $app;
    /** @var Response */
    private $response;
    /** @var array<string, mixed> */
    private $rendered = [];
    /** @var string */
    private $template = '';

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sql = file_get_contents(__DIR__ . '/../../migrations/20261208092844_create_papeterie_schema.sql');
        self::assertIsString($sql);
        $this->db->exec($sql);
        $this->session = $this->createMock(Session::class);
        $values = ['registration_csrf' => 'valid-token'];
        $this->session->method('get')->willReturnCallback(static function (string $key) use (&$values) {
            return $values[$key] ?? null;
        });
        $this->session->method('set')->willReturnCallback(function (string $key, $value) use (&$values): Session {
            $values[$key] = $value;
            return $this->session;
        });
        $this->session->method('delete')->willReturnCallback(function (string $key) use (&$values): Session {
            unset($values[$key]);
            return $this->session;
        });
        $this->session->method('clear')->willReturnCallback(function () use (&$values): Session {
            $values = [];
            return $this->session;
        });
        $this->app = new Engine();
        $this->response = new Response();
        $this->app->map('response', function (): Response { return $this->response; });
        $this->app->map('render', function (string $template, array $data = []): void {
            $this->template = $template;
            $this->rendered = $data;
        });
        $this->app->map('halt', function (int $status): void { $this->response->status($status); });
    }

    /** @param array<string, mixed> $overrides */
    private function submit(array $overrides = []): void
    {
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->data = new \flight\util\Collection(array_merge([
            'csrf_token' => 'valid-token', 'name' => ' Alice ', 'email' => ' ALICE@EXAMPLE.COM ',
            'password' => 'long-password-123', 'password_confirmation' => 'long-password-123',
        ], $overrides));
        $this->app->map('request', static function () use ($request): Request { return $request; });
        $this->controller()->register();
    }

    private function controller(): AuthController
    {
        return new AuthController($this->app, $this->db, $this->session, new Config(['app' => ['base_url' => '/shop']]));
    }

    private function userCount(): int
    {
        $statement = $this->db->query('SELECT COUNT(*) FROM users');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        return (int) $statement->fetchColumn();
    }

    public function testRegistrationHashesPasswordAndForcesUserRole(): void
    {
        $this->submit(['role' => 'admin']);
        $statement = $this->db->query('SELECT * FROM users');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('Alice', $row['name']);
        self::assertSame('alice@example.com', $row['email']);
        self::assertSame('user', $row['role']);
        self::assertTrue(password_verify('long-password-123', $row['password_hash']));
        self::assertSame('/shop/inscription/terminee', $this->response->getHeader('Location'));
        self::assertSame(303, $this->response->status());
        self::assertNull($this->session->get('registration_csrf'));
        $this->controller()->registered();
        self::assertSame('auth/registered', $this->template);
        self::assertNull($this->session->get('registration_complete'));
    }

    public function testCsrfRejectionCreatesNoAccount(): void
    {
        $this->submit(['csrf_token' => ['invalid']]);
        self::assertSame(403, $this->response->status());
        self::assertSame(0, $this->userCount());
    }

    public function testInvalidInputKeepsOnlyNonSecretFields(): void
    {
        $this->submit(['email' => 'invalid', 'password_confirmation' => 'different']);
        self::assertSame(422, $this->response->status());
        self::assertSame('Alice', $this->rendered['name']);
        self::assertSame('invalid', $this->rendered['email']);
        self::assertArrayNotHasKey('password', $this->rendered);
        self::assertCount(2, $this->rendered['errors']);
        self::assertSame(0, $this->userCount());
    }

    public function testRegistrationAssociatesEachValidationErrorWithItsField(): void
    {
        $this->submit(['name' => '', 'email' => 'invalid', 'password' => 'short', 'password_confirmation' => 'different']);

        self::assertSame(422, $this->response->status());
        self::assertSame(['name', 'email', 'password', 'password_confirmation'], array_keys($this->rendered['field_errors']));
        self::assertSame(array_values($this->rendered['field_errors']), $this->rendered['errors']);
        self::assertSame('invalid', $this->rendered['email']);
        self::assertArrayNotHasKey('password', $this->rendered);
        self::assertArrayNotHasKey('password_confirmation', $this->rendered);
        self::assertSame(0, $this->userCount());
    }

    /** @dataProvider registrationPasswords */
    public function testRegistrationMatchesHtmlMinimumAndEnforcesTheByteMaximum(string $password, bool $valid): void
    {
        $this->submit(['password' => $password, 'password_confirmation' => $password]);

        self::assertSame($valid ? 303 : 422, $this->response->status());
        self::assertSame($valid ? 1 : 0, $this->userCount());
        if (!$valid) {
            self::assertArrayHasKey('password', $this->rendered['field_errors']);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function registrationPasswords(): array
    {
        return [
            'short accented password despite 12 bytes' => [str_repeat('é', 6), false],
            'accented minimum' => [str_repeat('é', 12), true],
            'exactly 72 bytes' => [str_repeat('é', 36), true],
            'more than 72 bytes' => [str_repeat('é', 37), false],
            'ASCII below minimum' => [str_repeat('a', 11), false],
            'ASCII byte maximum' => [str_repeat('a', 72), true],
            'ASCII above maximum' => [str_repeat('a', 73), false],
            'emoji below HTML minimum' => [str_repeat('😀', 3), false],
            'emoji at HTML minimum' => [str_repeat('😀', 6), true],
        ];
    }

    public function testRegistrationRequiresConfirmationEvenWhenBothPasswordsAreEmpty(): void
    {
        $this->submit(['password' => '', 'password_confirmation' => '']);
        self::assertSame(422, $this->response->status());
        self::assertSame(['password', 'password_confirmation'], array_keys($this->rendered['field_errors']));
        self::assertSame(0, $this->userCount());
    }

    public function testRegistrationAllowsAnAccentedNameWithinTheHtmlLimit(): void
    {
        $name = str_repeat('é', 150);
        $this->submit(['name' => $name]);
        self::assertSame(303, $this->response->status());
        self::assertSame($name, $this->db->fetchField('SELECT name FROM users'));
    }

    public function testRegistrationRejectsNamesAboveTheHtmlLimitAndKeepsInput(): void
    {
        $name = str_repeat('😀', 76);
        $this->submit(['name' => $name]);
        self::assertSame(422, $this->response->status());
        self::assertArrayHasKey('name', $this->rendered['field_errors']);
        self::assertSame($name, $this->rendered['name']);
        self::assertSame(0, $this->userCount());
    }

    public function testExpiredRegistrationKeepsOnlyTheNonSecretInput(): void
    {
        $this->submit(['csrf_token' => 'invalid']);
        self::assertSame(403, $this->response->status());
        self::assertSame('Alice', $this->rendered['name']);
        self::assertSame('alice@example.com', $this->rendered['email']);
        self::assertSame(['form'], array_keys($this->rendered['field_errors']));
        self::assertArrayNotHasKey('password', $this->rendered);
    }

    public function testDuplicateEmailIsRejected(): void
    {
        $this->submit();
        $this->session->set('registration_csrf', 'valid-token');
        $this->submit();
        self::assertSame(422, $this->response->status());
        self::assertSame(['Cette adresse email est déjà utilisée.'], $this->rendered['errors']);
        self::assertSame(['email' => 'Cette adresse email est déjà utilisée.'], $this->rendered['field_errors']);
        self::assertSame(1, $this->userCount());
    }

    public function testShortPasswordAndArrayFieldsAreRejected(): void
    {
        $this->submit(['name' => [], 'email' => [], 'password' => 'short', 'password_confirmation' => 'short']);
        self::assertSame(422, $this->response->status());
        self::assertCount(3, $this->rendered['errors']);
    }

    public function testFormCreatesCsrfTokenAndConfirmationRequiresSuccessfulRegistration(): void
    {
        $this->session->delete('registration_csrf');
        $this->controller()->showRegister();
        self::assertSame('auth/register', $this->template);
        self::assertIsString($this->rendered['csrf_token']);
        self::assertSame(64, strlen($this->rendered['csrf_token']));
        self::assertSame($this->session->get('registration_csrf'), $this->rendered['csrf_token']);
        $this->controller()->registered();
        self::assertSame('/shop/inscription', $this->response->getHeader('Location'));
    }

    private function seedUser(): void
    {
        $this->submit();
        $this->session->set('auth_csrf', 'login-token');
    }

    /** @param array<string, mixed> $overrides */
    private function login(array $overrides = []): void
    {
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->data = new \flight\util\Collection(array_merge([
            'email' => ' ALICE@EXAMPLE.COM ', 'password' => 'long-password-123', 'csrf_token' => 'login-token',
        ], $overrides));
        $this->app->map('request', static function () use ($request): Request { return $request; });
        $this->controller()->login();
    }

    public function testLoginAuthenticatesAndRegeneratesSession(): void
    {
        $this->seedUser();
        $this->session->expects($this->once())->method('regenerate')->with(true)->willReturnSelf();
        $this->login();
        self::assertIsInt($this->session->get('user_id'));
        self::assertNull($this->session->get('auth_csrf'));
        self::assertSame('/shop/compte', $this->response->getHeader('Location'));
        $this->controller()->account();
        self::assertSame('auth/account', $this->template);
        self::assertSame('alice@example.com', $this->rendered['email']);
        self::assertArrayNotHasKey('password_hash', $this->rendered);
    }

    public function testWrongUnknownAndDeletedAccountsHaveSameError(): void
    {
        $this->seedUser();
        $this->login(['password' => 'wrong-password']);
        $error = $this->rendered['error'];
        self::assertSame(422, $this->response->status());
        self::assertSame(['email' => $error, 'password' => $error], $this->rendered['field_errors']);
        $this->login(['email' => 'unknown@example.com']);
        self::assertSame($error, $this->rendered['error']);
        self::assertSame(['email' => $error, 'password' => $error], $this->rendered['field_errors']);
        $this->db->exec("UPDATE users SET deleted_at = '2026-12-08'");
        $this->login();
        self::assertSame($error, $this->rendered['error']);
        self::assertNull($this->session->get('user_id'));
    }

    public function testLoginRejectsCsrfAndMalformedInput(): void
    {
        $this->seedUser();
        $this->login(['csrf_token' => []]);
        self::assertSame(403, $this->response->status());
        self::assertSame('alice@example.com', $this->rendered['email']);
        self::assertSame([], $this->rendered['field_errors']);
        $this->login(['email' => [], 'password' => []]);
        self::assertSame(422, $this->response->status());
        self::assertSame(['email', 'password'], array_keys($this->rendered['field_errors']));
        self::assertNull($this->session->get('user_id'));
    }

    public function testSuccessfulLoginRemainsPossibleAfterRepeatedFailures(): void
    {
        $this->seedUser();
        for ($i = 0; $i < 6; $i++) {
            $this->login(['password' => 'incorrect']);
            self::assertSame(422, $this->response->status());
            self::assertNull($this->session->get('user_id'));
        }
        $this->login();
        self::assertIsInt($this->session->get('user_id'));
        self::assertSame('/shop/compte', $this->response->getHeader('Location'));
    }

    public function testLogoutRequiresCsrfThenClearsAuthentication(): void
    {
        $this->seedUser();
        $this->session->set('user_id', 1);
        $this->login(['csrf_token' => 'invalid']);
        $this->controller()->logout();
        self::assertSame(403, $this->response->status());
        self::assertSame(1, $this->session->get('user_id'));
        $this->session->expects($this->once())->method('regenerate')->with(true)->willReturnSelf();
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->data = new \flight\util\Collection(['csrf_token' => 'login-token']);
        $this->app->map('request', static function () use ($request): Request { return $request; });
        $this->controller()->logout();
        self::assertNull($this->session->get('user_id'));
        self::assertNull($this->session->get('auth_csrf'));
        self::assertSame('/shop/connexion', $this->response->getHeader('Location'));
    }

    public function testMiddlewareStopsGuestsAndDeletedUsers(): void
    {
        $middleware = new \App\Middleware\AuthMiddleware($this->app, $this->session, $this->db, new Config(['app' => ['base_url' => '/shop']]));
        self::assertFalse($middleware->before([]));
        self::assertSame('/shop/connexion', $this->response->getHeader('Location'));
        $this->seedUser();
        $this->session->set('user_id', 1);
        self::assertTrue($middleware->before([]));
        $this->db->exec("UPDATE users SET deleted_at = '2026-12-08'");
        self::assertFalse($middleware->before([]));
        self::assertNull($this->session->get('user_id'));
    }

    public function testLoginFormCreatesTokenAndNeverRepopulatesPassword(): void
    {
        $this->controller()->showLogin();
        self::assertSame('auth/login', $this->template);
        self::assertIsString($this->rendered['csrf_token']);
        self::assertSame(64, strlen($this->rendered['csrf_token']));
        self::assertArrayNotHasKey('password', $this->rendered);
    }

    public function testLoginRefreshesOutdatedPasswordHash(): void
    {
        $this->seedUser();
        $oldHash = password_hash('long-password-123', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db->runQuery('UPDATE users SET password_hash = ?', [$oldHash]);
        $this->login();
        $row = $this->db->fetchRow('SELECT password_hash FROM users');
        self::assertNotNull($row);
        self::assertNotSame($oldHash, $row['password_hash']);
        self::assertTrue(password_verify('long-password-123', $row['password_hash']));
        self::assertFalse(password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT));
    }

    public function testNavigationAndAccountTemplatesEscapeOutput(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $context = ['base_url' => '/shop/', 'csp_nonce' => 'nonce', 'authenticated' => false,
            'error' => '', 'email' => 'alice@example.com', 'csrf_token' => 'token'];
        $html = $twig->render('auth/login.twig', $context);
        self::assertStringContainsString('action="/shop/connexion"', $html);
        self::assertStringContainsString('autocomplete="current-password"', $html);
        self::assertStringNotContainsString('api/posts', $html);
        self::assertStringNotContainsString('>Posts<', $html);
        self::assertStringNotContainsString('>Home<', $html);
        self::assertStringNotContainsString('href="/shop/clients"', $html);
        // Guests get the centred sign-in card from the mockup, without the app sidebar.
        self::assertStringNotContainsString('app-sidebar', $html);
        self::assertStringContainsString('href="/shop/inscription"', $html);
        self::assertStringContainsString('<div class="brand">Papeterie</div>', $html);
        $context['authenticated'] = true;
        $context['permissions'] = (new \App\Utils\Permissions())->forRole('user');
        $context['logout_csrf'] = 'logout-token';
        $context['name'] = '<script>alert(1)</script>';
        $context['current_user'] = ['name' => '<b>Hery</b>', 'role' => 'manager'];
        $html = $twig->render('auth/account.twig', $context);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;Hery&lt;/b&gt;', $html);
        self::assertStringContainsString('>Gestionnaire<', $html);
        self::assertStringContainsString('class="active" aria-current="page">Mon profil<', $html);
        self::assertStringContainsString('action="/shop/deconnexion"', $html);
        self::assertStringContainsString('logout-token', $html);
        self::assertStringContainsString('href="/shop/clients"', $html);
        self::assertStringNotContainsString('>Inscription<', $html);
    }
}
