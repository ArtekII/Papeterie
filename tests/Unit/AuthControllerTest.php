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
    /** @var \App\Utils\LocalEmail|null */
    private $mail;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sql = file_get_contents(__DIR__ . '/../../migrations/20261208092844_create_papeterie_schema.sql');
        self::assertIsString($sql);
        $this->db->exec($sql);
        $resetMigration = file_get_contents(__DIR__ . '/../../migrations/20261211000000_add_password_reset_columns.sql');
        self::assertIsString($resetMigration);
        $this->db->exec($resetMigration);
        $verificationMigration = file_get_contents(__DIR__ . '/../../migrations/20261211000001_email_verification_and_request_limits.sql');
        self::assertIsString($verificationMigration);
        $this->db->exec($verificationMigration);
        $auditMigration = file_get_contents(__DIR__ . '/../../migrations/20261211000002_audit_and_order_history.sql');
        self::assertIsString($auditMigration);
        $this->db->exec($auditMigration);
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
        $config = new Config(['app' => ['base_url' => '/shop']]);
        $mail = $this->mail ?? new \App\Utils\LocalEmail($config);
        return new AuthController($this->app, $this->db, $this->session, $config,
            new \App\Utils\EmailRequestLimiter($this->db), new \App\Utils\EmailVerification($mail), $mail, new \App\Utils\AuditLogger($this->db));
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
        $this->db->exec("UPDATE users SET email_verified_at = '2026-12-11 00:00:00'");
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

    public function testResetPasswordFormPassesTheLinkTokenAndCreatesASeparateCsrfToken(): void
    {
        $linkToken = str_repeat('a', 64);
        $this->seedPasswordReset($linkToken);
        $this->session->delete('auth_csrf');
        $this->controller()->showResetPassword($linkToken);
        self::assertSame('auth/reset_password', $this->template);
        self::assertSame($linkToken, $this->rendered['token']);
        self::assertIsString($this->rendered['csrf_token']);
        self::assertSame(64, strlen($this->rendered['csrf_token']));
        self::assertNotSame($linkToken, $this->rendered['csrf_token']);
        self::assertSame($this->session->get('auth_csrf'), $this->rendered['csrf_token']);
        self::assertSame('no-store', $this->response->getHeader('Cache-Control'));
        $csrfToken = $this->rendered['csrf_token'];
        $this->controller()->showResetPassword($linkToken);
        self::assertSame($csrfToken, $this->rendered['csrf_token']);
    }

    private function seedPasswordReset(string $token, ?string $expiration = null): void
    {
        $this->seedUser();
        $this->db->runQuery('UPDATE users SET password_reset_token = ?, password_reset_expires_at = ? WHERE id = 1',
            [$token, $expiration ?? date('Y-m-d H:i:s', time() + 3600)]);
    }

    /** @param array<string, mixed> $overrides */
    private function submitPasswordReset(string $token, array $overrides = []): void
    {
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->data = new \flight\util\Collection($overrides + [
            'csrf_token' => 'login-token', 'password' => 'new-password-456', 'password_confirmation' => 'new-password-456',
        ]);
        $this->app->map('request', static function () use ($request): Request { return $request; });
        $this->controller()->resetPassword($token);
    }

    public function testSuccessfulPasswordResetChangesOnlyThePasswordAndConsumesTheToken(): void
    {
        $token = str_repeat('a', 64);
        $this->seedPasswordReset($token);
        $this->session->expects($this->once())->method('regenerate')->with(true)->willReturnSelf();
        $this->submitPasswordReset($token, ['role' => 'admin', 'id' => 2, 'email' => 'other@example.com']);
        self::assertSame(303, $this->response->status());
        self::assertSame('/shop/connexion', $this->response->getHeader('Location'));
        $row = $this->db->fetchRow('SELECT * FROM users WHERE id = 1');
        self::assertNotNull($row);
        self::assertTrue(password_verify('new-password-456', $row['password_hash']));
        self::assertFalse(password_verify('long-password-123', $row['password_hash']));
        self::assertNull($row['password_reset_token']);
        self::assertNull($row['password_reset_expires_at']);
        self::assertSame('user', $row['role']);
        self::assertSame('alice@example.com', $row['email']);
        self::assertNull($this->session->get('user_id'));
        self::assertNull($this->session->get('auth_csrf'));
        $this->controller()->showLogin();
        self::assertStringContainsString('réinitialisé', $this->rendered['notice']);
    }

    /** @dataProvider rejectedResetStates */
    public function testInvalidResetLinksAreRejectedOnGetAndPostWithoutChangingThePassword(string $state): void
    {
        $token = str_repeat('a', 64);
        $this->seedPasswordReset($token);
        if ($state === 'expired') $this->db->runQuery('UPDATE users SET password_reset_expires_at = ?', [date('Y-m-d H:i:s', time() - 1)]);
        if ($state === 'used') $this->db->exec('UPDATE users SET password_reset_token = NULL, password_reset_expires_at = NULL');
        if ($state === 'archived') $this->db->exec("UPDATE users SET deleted_at = '2026-12-11'");
        if ($state === 'missing expiration') $this->db->exec('UPDATE users SET password_reset_expires_at = NULL');
        if ($state === 'invalid date') $this->db->exec("UPDATE users SET password_reset_expires_at = '9999-99-99 99:99:99'");
        if ($state === 'unknown') $token = str_repeat('b', 64);
        if ($state === 'malformed') $token = 'bad-token';
        $hash = $this->db->fetchField('SELECT password_hash FROM users');
        $this->controller()->showResetPassword($token);
        self::assertSame(400, $this->response->status());
        self::assertTrue($this->rendered['invalid_token']);
        self::assertStringContainsString('invalide ou a expiré', $this->rendered['error']);
        $this->submitPasswordReset($token);
        self::assertSame(400, $this->response->status());
        self::assertSame('auth/reset_password', $this->template);
        self::assertTrue($this->rendered['invalid_token']);
        self::assertSame($hash, $this->db->fetchField('SELECT password_hash FROM users'));
    }

    /** @return array<string, array{string}> */
    public static function rejectedResetStates(): array
    {
        return array_combine(['expired', 'used', 'archived', 'missing expiration', 'invalid date', 'unknown', 'malformed'],
            [['expired'], ['used'], ['archived'], ['missing expiration'], ['invalid date'], ['unknown'], ['malformed']]);
    }

    public function testResetCsrfAndConfirmationErrorsAreVisibleWithoutConsumingTheToken(): void
    {
        $token = str_repeat('a', 64);
        $this->seedPasswordReset($token);
        $hash = $this->db->fetchField('SELECT password_hash FROM users');
        $this->submitPasswordReset($token, ['csrf_token' => []]);
        self::assertSame(403, $this->response->status());
        self::assertStringContainsString('formulaire a expiré', $this->rendered['error']);
        $this->submitPasswordReset($token, ['password' => [], 'password_confirmation' => []]);
        self::assertSame(422, $this->response->status());
        self::assertSame(['password', 'password_confirmation'], array_keys($this->rendered['field_errors']));
        self::assertSame($token, $this->db->fetchField('SELECT password_reset_token FROM users'));
        self::assertSame($hash, $this->db->fetchField('SELECT password_hash FROM users'));
        self::assertArrayNotHasKey('password', $this->rendered);
        self::assertArrayNotHasKey('password_confirmation', $this->rendered);
    }

    /** @dataProvider registrationPasswords */
    public function testResetPasswordsFollowTheRegistrationRules(string $password, bool $valid): void
    {
        $token = str_repeat('a', 64);
        $this->seedPasswordReset($token);
        $this->submitPasswordReset($token, ['password' => $password, 'password_confirmation' => $password]);
        self::assertSame($valid ? 303 : 422, $this->response->status());
        self::assertTrue(password_verify($valid ? $password : 'long-password-123', (string) $this->db->fetchField('SELECT password_hash FROM users')));
    }

    public function testTwoRequestsThatAlreadyLoadedTheTokenCannotBothConsumeIt(): void
    {
        $token = str_repeat('a', 64);
        $this->seedPasswordReset($token);
        $first = (new \App\Model\User($this->db))->activeByPasswordResetToken($token);
        $second = (new \App\Model\User($this->db))->activeByPasswordResetToken($token);
        self::assertNotNull($first);
        self::assertNotNull($second);
        $firstHash = password_hash('first-password-123', PASSWORD_DEFAULT);
        self::assertTrue($first->consumePasswordResetToken($token, $firstHash));
        self::assertFalse($second->consumePasswordResetToken($token, password_hash('second-password-123', PASSWORD_DEFAULT)));
        self::assertSame($firstHash, $this->db->fetchField('SELECT password_hash FROM users'));
        $this->submitPasswordReset($token);
        self::assertSame(400, $this->response->status());
    }

    public function testTokenExpirationAndAccountStateAreRecheckedWhenConsuming(): void
    {
        $token = str_repeat('a', 64);
        $this->seedPasswordReset($token);
        $loaded = (new \App\Model\User($this->db))->activeByPasswordResetToken($token);
        self::assertNotNull($loaded);
        $hash = $this->db->fetchField('SELECT password_hash FROM users');
        foreach ([
            ['password_reset_expires_at', date('Y-m-d H:i:s', time() - 1)],
            ['password_reset_token', str_repeat('b', 64)], ['deleted_at', date('Y-m-d H:i:s')],
        ] as [$column, $value]) {
            $this->db->runQuery('UPDATE users SET password_reset_token = ?, password_reset_expires_at = ?, deleted_at = NULL',
                [$token, date('Y-m-d H:i:s', time() + 3600)]);
            $this->db->runQuery('UPDATE users SET ' . $column . ' = ?', [$value]);
            self::assertFalse($loaded->consumePasswordResetToken($token, password_hash('new-password-456', PASSWORD_DEFAULT)));
            self::assertSame($hash, $this->db->fetchField('SELECT password_hash FROM users'));
        }
    }

    /** @param array<string, mixed> $overrides */
    private function submitResetLinkRequest(array $overrides = []): void
    {
        $this->response->status(200);
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->data = new \flight\util\Collection($overrides + [
            'email' => 'alice@example.com', 'csrf_token' => 'login-token',
        ]);
        $this->app->map('request', static function () use ($request): Request { return $request; });
        $this->controller()->sendResetLink();
    }

    public function testResetLinkConfirmationAppearsOnTheRequestPageAndDoesNotLeakToLogin(): void
    {
        $this->seedUser();
        $this->session->set('auth_notice', 'Un lien de réinitialisation a été envoyé à votre adresse e-mail.');
        $this->session->set('auth_error', 'Ancien message');
        $this->submitResetLinkRequest(['email' => ' ALICE@EXAMPLE.COM ']);
        self::assertSame(200, $this->response->status());
        self::assertSame('auth/forgot_password', $this->template);
        self::assertSame('alice@example.com', $this->rendered['email']);
        self::assertSame('login-token', $this->rendered['csrf_token']);
        self::assertStringContainsString('un lien de réinitialisation', $this->rendered['notice']);
        self::assertSame(64, strlen((string) $this->db->fetchField('SELECT password_reset_token FROM users')));
        self::assertNull($this->session->get('auth_notice'));
        self::assertNull($this->session->get('auth_error'));
        $this->controller()->showLogin();
        self::assertSame('', $this->rendered['notice']);
    }

    public function testResetLinkRequestsShowTheSameConfirmationForKnownUnknownAndArchivedAccounts(): void
    {
        $this->seedUser();
        $this->submitResetLinkRequest();
        $notice = $this->rendered['notice'];
        $token = $this->db->fetchField('SELECT password_reset_token FROM users');
        $this->submitResetLinkRequest(['email' => 'unknown@example.com']);
        self::assertSame(200, $this->response->status());
        self::assertSame('auth/forgot_password', $this->template);
        self::assertSame($notice, $this->rendered['notice']);
        self::assertSame($token, $this->db->fetchField('SELECT password_reset_token FROM users'));
        $this->db->exec("UPDATE users SET deleted_at = '2026-12-11'");
        $this->submitResetLinkRequest();
        self::assertSame($notice, $this->rendered['notice']);
        self::assertSame($token, $this->db->fetchField('SELECT password_reset_token FROM users'));
        $this->controller()->showLogin();
        self::assertSame('', $this->rendered['notice']);
    }

    public function testForgotPasswordFormCreatesAndReusesASessionCsrfToken(): void
    {
        $this->controller()->showForgotPassword();
        self::assertSame('auth/forgot_password', $this->template);
        self::assertIsString($this->rendered['csrf_token']);
        self::assertSame(64, strlen($this->rendered['csrf_token']));
        $token = $this->rendered['csrf_token'];
        self::assertSame($this->session->get('auth_csrf'), $token);
        self::assertSame('no-store', $this->response->getHeader('Cache-Control'));
        $this->controller()->showForgotPassword();
        self::assertSame($token, $this->rendered['csrf_token']);
    }

    public function testLoginFormCreatesTokenAndNeverRepopulatesPassword(): void
    {
        $this->controller()->showLogin();
        self::assertSame('auth/login', $this->template);
        self::assertIsString($this->rendered['csrf_token']);
        self::assertSame(64, strlen($this->rendered['csrf_token']));
        self::assertArrayNotHasKey('password', $this->rendered);
    }

    public function testFailedLoginsNeverRecordPasswordsEmailsOrTokens(): void
    {
        $this->seedUser();
        $this->login(['password' => 'private-password-marker']);
        $this->login(['email' => 'unknown-private@example.com', 'password' => 'private-password-marker']);
        $this->login(['email' => [], 'password' => []]);
        $logs = $this->db->runQuery('SELECT * FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(3, $logs);
        self::assertSame(['login_failed', 'login_failed', 'login_failed'], array_column($logs, 'action'));
        self::assertSame([1, null, null], array_column($logs, 'user_id'));
        $json = json_encode($logs, JSON_THROW_ON_ERROR);
        foreach (['private-password-marker', 'unknown-private@example.com', 'login-token', 'long-password-123'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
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

    /** @param array<string, mixed> $data */
    private function submitAccount(string $action, array $data): void
    {
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->data = new \flight\util\Collection($data + ['csrf_token' => 'login-token']);
        $this->app->map('request', static function () use ($request): Request { return $request; });
        $this->controller()->$action();
    }

    private function authenticateForProfile(): void
    {
        $this->seedUser();
        $this->session->set('user_id', 1);
    }

    /** @param array<string, mixed> $data */
    private function emailAction(string $action, array $data = [], ?string $token = null): void
    {
        $this->response->status(200);
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $request->data = new \flight\util\Collection($data + ['csrf_token' => $this->session->get('auth_csrf')]);
        $this->app->map('request', static function () use ($request): Request { return $request; });
        if ($token === null) $this->controller()->$action();
        else $this->controller()->$action($token);
    }

    public function testRegistrationVerificationResendAndConfirmationAreComplete(): void
    {
        $messages = [];
        $mail = $this->getMockBuilder(\App\Utils\LocalEmail::class)
            ->setConstructorArgs([new Config(['app' => ['base_url' => '/shop']])])->onlyMethods(['send'])->getMock();
        $mail->method('send')->willReturnCallback(static function (string $kind, array $message) use (&$messages): void { $messages[$kind] = $message; });
        $this->mail = $mail;
        $this->submit();
        self::assertNull($this->db->fetchField('SELECT email_verified_at FROM users'));
        self::assertSame('alice@example.com', $messages['verification']['destinataire']);
        $first = basename($messages['verification']['lien']);
        self::assertSame(64, strlen($first));
        self::assertSame(hash('sha256', $first), $this->db->fetchField('SELECT email_verification_token FROM users'));
        $this->session->set('auth_csrf', 'login-token');
        $this->login();
        self::assertSame('/shop/email/verification', $this->response->getHeader('Location'));
        $this->emailAction('verificationPage');
        self::assertFalse($this->rendered['email_verified']);
        $this->emailAction('resendVerification', ['csrf_token' => 'wrong']);
        self::assertSame(403, $this->response->status());
        $this->emailAction('resendVerification');
        self::assertSame(303, $this->response->status());
        $second = basename($messages['verification']['lien']);
        self::assertNotSame($first, $second);
        self::assertNull((new \App\Model\User($this->db))->activeByEmailVerificationToken($first));
        $this->emailAction('showEmailConfirmation', [], $second);
        self::assertTrue($this->rendered['valid_token']);
        self::assertNull($this->db->fetchField('SELECT email_verified_at FROM users'), 'GET must not consume a link.');
        $this->emailAction('confirmEmail', ['csrf_token' => []], $second);
        self::assertSame(403, $this->response->status());
        $this->emailAction('confirmEmail', [], $second);
        self::assertTrue($this->rendered['confirmed']);
        self::assertNotNull($this->db->fetchField('SELECT email_verified_at FROM users'));
        self::assertNull($this->db->fetchField('SELECT email_verification_token FROM users'));
        self::assertNull($this->db->fetchField('SELECT email_verification_expires_at FROM users'));
        self::assertNull($this->session->get('auth_csrf'));
        $this->emailAction('showEmailConfirmation', [], $second);
        self::assertSame(400, $this->response->status());
        $this->emailAction('confirmEmail', [], $second);
        self::assertSame(400, $this->response->status());
    }

    public function testEmailChangeRequiresPasswordAndKeepsOldEmailUntilConfirmation(): void
    {
        $this->authenticateForProfile();
        $this->submitAccount('updateProfile', ['name' => 'Alice', 'email' => 'new@example.com']);
        self::assertSame(422, $this->response->status());
        self::assertArrayHasKey('current_password', $this->rendered['profile_errors']);
        self::assertNull($this->db->fetchField('SELECT pending_email FROM users'));
        $this->submitAccount('updateProfile', ['name' => 'Alice', 'email' => 'new@example.com', 'current_password' => 'long-password-123']);
        self::assertSame(303, $this->response->status());
        self::assertSame('alice@example.com', $this->db->fetchField('SELECT email FROM users'));
        self::assertSame('new@example.com', $this->db->fetchField('SELECT pending_email FROM users'));
        self::assertNotNull((new \App\Model\User($this->db))->activeByEmail('alice@example.com'));
        self::assertNull((new \App\Model\User($this->db))->activeByEmail('new@example.com'));
        $token = str_repeat('b', 64);
        $this->db->runQuery('UPDATE users SET email_verification_token = ?, password_reset_token = ?', [hash('sha256', $token), 'old-reset']);
        $this->session->delete('user_id');
        $this->emailAction('confirmEmail', [], $token);
        self::assertSame('new@example.com', $this->db->fetchField('SELECT email FROM users'));
        self::assertNull($this->db->fetchField('SELECT pending_email FROM users'));
        self::assertNull($this->db->fetchField('SELECT password_reset_token FROM users'));
        self::assertNull($this->session->get('user_id'), 'An email link must not log in its owner.');
        self::assertNull((new \App\Model\User($this->db))->activeByEmail('alice@example.com'));
        self::assertNotNull((new \App\Model\User($this->db))->activeByEmail('new@example.com'));
    }

    public function testVerificationResendIsLimitedAndGuestsCannotRequestIt(): void
    {
        $this->emailAction('resendVerification');
        self::assertSame('/shop/connexion', $this->response->getHeader('Location'));
        $this->submit();
        $this->session->set('user_id', 1);
        $this->emailAction('verificationPage');
        $this->emailAction('resendVerification');
        $this->emailAction('resendVerification');
        $previous = $this->db->fetchField('SELECT email_verification_token FROM users');
        $this->emailAction('resendVerification');
        self::assertSame(429, $this->response->status());
        self::assertGreaterThan(0, (int) $this->response->getHeader('Retry-After'));
        self::assertSame($previous, $this->db->fetchField('SELECT email_verification_token FROM users'));
    }

    public function testResetRequestsAreLimitedBeforeAccountLookupAndInvalidFormsDoNotCount(): void
    {
        $this->session->set('auth_csrf', 'login-token');
        $this->submitResetLinkRequest(['csrf_token' => 'wrong']);
        $this->submitResetLinkRequest(['email' => 'bad']);
        self::assertSame(0, (int) $this->db->fetchField('SELECT COUNT(*) FROM password_reset_requests'));
        for ($i = 0; $i < 3; $i++) $this->submitResetLinkRequest(['email' => ' UNKNOWN@EXAMPLE.COM ']);
        self::assertSame(200, $this->response->status());
        // A new controller and CSRF session token share the same database quota.
        $this->session->set('auth_csrf', 'another-session');
        $this->submitResetLinkRequest(['email' => 'unknown@example.com', 'csrf_token' => 'another-session']);
        self::assertSame(429, $this->response->status());
        self::assertSame(3, (int) $this->db->fetchField('SELECT COUNT(*) FROM password_reset_requests'));
        self::assertGreaterThan(0, (int) $this->response->getHeader('Retry-After'));
    }

    public function testVerificationTokensExpireAndAreConsumedAtomically(): void
    {
        $this->seedUser();
        $token = str_repeat('a', 64);
        foreach ([
            ['email_verification_expires_at', date('Y-m-d H:i:s', time() - 1)],
            ['email_verification_expires_at', null],
            ['email_verification_expires_at', '2026-99-99 00:00:00'],
            ['email_verification_token', hash('sha256', str_repeat('b', 64))],
            ['deleted_at', '2026-12-11'],
        ] as [$column, $value]) {
            $this->db->runQuery('UPDATE users SET email_verification_token = ?, email_verification_expires_at = ?, deleted_at = NULL',
                [hash('sha256', $token), date('Y-m-d H:i:s', time() + 3600)]);
            $loaded = (new \App\Model\User($this->db))->activeByEmailVerificationToken($token);
            self::assertNotNull($loaded);
            $this->db->runQuery('UPDATE users SET ' . $column . ' = ?', [$value]);
            self::assertNull((new \App\Model\User($this->db))->activeByEmailVerificationToken($token));
            self::assertFalse($loaded->confirmEmail($token));
        }
        $this->db->runQuery('UPDATE users SET email_verification_token = ?, email_verification_expires_at = ?, deleted_at = NULL',
            [hash('sha256', $token), date('Y-m-d H:i:s', time() + 3600)]);
        $first = (new \App\Model\User($this->db))->activeByEmailVerificationToken($token);
        $second = (new \App\Model\User($this->db))->activeByEmailVerificationToken($token);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertTrue($first->confirmEmail($token));
        self::assertFalse($second->confirmEmail($token));
        self::assertNull((new \App\Model\User($this->db))->activeByEmailVerificationToken('../bad'));
    }

    public function testEmailBecomingUnavailableBeforeConfirmationDoesNotReplaceTheOriginal(): void
    {
        $this->authenticateForProfile();
        $this->submitAccount('updateProfile', ['name' => 'Alice', 'email' => 'reserved@example.com', 'current_password' => 'long-password-123']);
        $token = str_repeat('a', 64);
        $this->db->runQuery('UPDATE users SET email_verification_token = ?', [hash('sha256', $token)]);
        $this->db->exec("INSERT INTO users (name, email, password_hash) VALUES ('Other', 'reserved@example.com', 'unused')");
        $this->emailAction('confirmEmail', [], $token);
        self::assertSame(409, $this->response->status());
        self::assertSame('alice@example.com', $this->db->fetchField('SELECT email FROM users WHERE id = 1'));
        self::assertNotNull($this->db->fetchField('SELECT email_verification_token FROM users WHERE id = 1'));
    }

    public function testRequestQuotaUsesARollingWindowAndSeparatePurposes(): void
    {
        $first = new \App\Utils\EmailRequestLimiter($this->db);
        $second = new \App\Utils\EmailRequestLimiter($this->db);
        self::assertSame(0, $first->request('alice@example.com', 'reset', 1000));
        self::assertSame(0, $second->request(' ALICE@EXAMPLE.COM ', 'reset', 1100));
        self::assertSame(0, $first->request('alice@example.com', 'reset', 1200));
        self::assertSame(600, $second->request('alice@example.com', 'reset', 1300));
        self::assertSame(0, $second->request('alice@example.com', 'verification', 1300));
        self::assertSame(0, $first->request('other@example.com', 'reset', 1300));
        self::assertSame(1, $first->request('alice@example.com', 'reset', 1899));
        self::assertSame(0, $first->request('alice@example.com', 'reset', 1900));
        self::assertSame(100, $second->request('alice@example.com', 'reset', 1900));
        self::assertSame(0, $second->request('alice@example.com', 'reset', 2000));
    }

    public function testRequestQuotaIsSharedByIndependentDatabaseConnections(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'papeterie-quota-');
        self::assertIsString($path);
        try {
            $firstDb = new SimplePdo('sqlite:' . $path);
            $secondDb = new SimplePdo('sqlite:' . $path);
            $sql = file_get_contents(__DIR__ . '/../../schema.sql');
            self::assertIsString($sql);
            $firstDb->exec($sql);
            $first = new \App\Utils\EmailRequestLimiter($firstDb);
            $second = new \App\Utils\EmailRequestLimiter($secondDb);
            self::assertSame(0, $first->request('shared@example.com', 'reset', 1000));
            self::assertSame(0, $second->request('shared@example.com', 'reset', 1000));
            self::assertSame(0, $first->request('shared@example.com', 'reset', 1000));
            self::assertSame(900, $second->request('shared@example.com', 'reset', 1000));
            self::assertSame(3, (int) $secondDb->fetchField('SELECT COUNT(*) FROM password_reset_requests'));
        } finally {
            unset($first, $second, $firstDb, $secondDb);
            unlink($path);
        }
    }

    public function testProfileUpdatesOnlyTheSessionAccountAndAllowedFields(): void
    {
        $this->authenticateForProfile();
        $this->db->runQuery('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)',
            ['Other', 'other@example.com', 'unchanged', 'admin']);
        $hash = $this->db->fetchField('SELECT password_hash FROM users WHERE id = 1');
        $this->submitAccount('updateProfile', ['name' => ' Alice Updated ', 'email' => ' NEW@EXAMPLE.COM ',
            'current_password' => 'long-password-123', 'id' => 2, 'user_id' => 2, 'password_hash' => 'injected', 'deleted_at' => '2026-12-11']);
        self::assertSame(303, $this->response->status());
        self::assertSame('/shop/compte', $this->response->getHeader('Location'));
        $row = $this->db->fetchRow('SELECT * FROM users WHERE id = 1');
        self::assertNotNull($row);
        self::assertSame('Alice Updated', $row['name']);
        self::assertSame('alice@example.com', $row['email']);
        self::assertSame('new@example.com', $row['pending_email']);
        self::assertSame('user', $row['role']);
        self::assertSame($hash, $row['password_hash']);
        self::assertNull($row['deleted_at']);
        self::assertSame('Other', $this->db->fetchField('SELECT name FROM users WHERE id = 2'));
        $this->controller()->account();
        self::assertNotSame('', $this->rendered['notice']);
        self::assertNull($this->session->get('profile_notice'));
    }

    public function testProfileAllowsOwnEmailButRejectsAnotherArchivedAccountsEmail(): void
    {
        $this->authenticateForProfile();
        $this->submitAccount('updateProfile', ['name' => 'Alice', 'email' => 'alice@example.com']);
        self::assertSame(303, $this->response->status());
        $this->db->runQuery('INSERT INTO users (name, email, password_hash, role, deleted_at) VALUES (?, ?, ?, ?, ?)',
            ['Other', 'taken@example.com', 'unused', 'user', '2026-12-11']);
        $this->submitAccount('updateProfile', ['name' => 'Kept input', 'email' => 'taken@example.com']);
        self::assertSame(422, $this->response->status());
        self::assertArrayHasKey('email', $this->rendered['profile_errors']);
        self::assertSame('Kept input', $this->rendered['name']);
        self::assertSame('taken@example.com', $this->rendered['email']);
        self::assertSame('alice@example.com', $this->db->fetchField('SELECT email FROM users WHERE id = 1'));
    }

    public function testProfileValidatesMalformedAndOverlongFields(): void
    {
        $this->authenticateForProfile();
        foreach ([['name' => [], 'email' => []], ['name' => str_repeat('😀', 76), 'email' => 'invalid']] as $data) {
            $this->submitAccount('updateProfile', $data);
            self::assertSame(422, $this->response->status());
            self::assertSame(['name', 'email'], array_keys($this->rendered['profile_errors']));
        }
        self::assertSame('Alice', $this->db->fetchField('SELECT name FROM users'));
    }

    /** @dataProvider profileRoleAttempts */
    public function testProfileAndPasswordRequestsRejectEverySubmittedRole(string $action, string $existingRole, mixed $role): void
    {
        $this->authenticateForProfile();
        $this->db->runQuery('UPDATE users SET role = ?', [$existingRole]);
        $hash = $this->db->fetchField('SELECT password_hash FROM users');
        $this->submitAccount($action, ['role' => $role, 'name' => 'Changed', 'email' => 'changed@example.com',
            'current_password' => 'long-password-123', 'password' => 'new-password-456', 'password_confirmation' => 'new-password-456']);
        self::assertSame(422, $this->response->status());
        self::assertArrayHasKey('form', $this->rendered[$action === 'updateProfile' ? 'profile_errors' : 'password_errors']);
        self::assertSame($existingRole, $this->db->fetchField('SELECT role FROM users'));
        self::assertSame('Alice', $this->db->fetchField('SELECT name FROM users'));
        self::assertSame($hash, $this->db->fetchField('SELECT password_hash FROM users'));
    }

    /** @return array<string, array{string, string, mixed}> */
    public static function profileRoleAttempts(): array
    {
        return [
            'profile elevation' => ['updateProfile', 'user', 'admin'],
            'profile null' => ['updateProfile', 'manager', null],
            'profile array' => ['updateProfile', 'admin', ['user']],
            'password elevation' => ['changePassword', 'user', 'admin'],
            'password null' => ['changePassword', 'manager', null],
            'password array' => ['changePassword', 'admin', ['user']],
        ];
    }

    public function testAccountActionsRejectGuestsArchivedAccountsAndInvalidCsrf(): void
    {
        foreach (['updateProfile', 'changePassword'] as $action) {
            $this->submitAccount($action, []);
            self::assertSame('/shop/connexion', $this->response->getHeader('Location'));
        }
        $this->authenticateForProfile();
        foreach (['updateProfile', 'changePassword'] as $action) {
            $this->submitAccount($action, ['csrf_token' => [], 'name' => 'Changed', 'email' => 'new@example.com']);
            self::assertSame(403, $this->response->status());
        }
        self::assertSame('Alice', $this->db->fetchField('SELECT name FROM users'));
        $this->db->exec("UPDATE users SET deleted_at = '2026-12-11'");
        foreach (['updateProfile', 'changePassword'] as $action) {
            $this->session->set('user_id', 1);
            $this->submitAccount($action, []);
            self::assertSame('/shop/connexion', $this->response->getHeader('Location'));
            self::assertNull($this->session->get('user_id'));
        }
    }

    public function testPasswordChangeRequiresCurrentPasswordAndNeverRepopulatesSecrets(): void
    {
        $this->authenticateForProfile();
        $hash = $this->db->fetchField('SELECT password_hash FROM users');
        $this->submitAccount('changePassword', ['current_password' => 'incorrect', 'password' => 'short', 'password_confirmation' => 'different']);
        self::assertSame(422, $this->response->status());
        self::assertSame(['current_password', 'password', 'password_confirmation'], array_keys($this->rendered['password_errors']));
        foreach (['current_password', 'password', 'password_confirmation', 'password_hash'] as $secret) {
            self::assertArrayNotHasKey($secret, $this->rendered);
        }
        self::assertSame($hash, $this->db->fetchField('SELECT password_hash FROM users'));
    }

    /** @dataProvider registrationPasswords */
    public function testPasswordChangeMatchesRegistrationRules(string $password, bool $valid): void
    {
        $this->authenticateForProfile();
        $this->submitAccount('changePassword', ['current_password' => 'long-password-123',
            'password' => $password, 'password_confirmation' => $password]);
        self::assertSame($valid ? 303 : 422, $this->response->status());
        $hash = (string) $this->db->fetchField('SELECT password_hash FROM users');
        self::assertTrue(password_verify($valid ? $password : 'long-password-123', $hash));
    }

    public function testPasswordChangeRotatesSessionAndOnlyChangesThePassword(): void
    {
        $this->authenticateForProfile();
        $this->db->exec("UPDATE users SET pending_email = 'unwanted@example.com', email_verification_token = 'unused', email_verification_expires_at = '2099-01-01 00:00:00'");
        $this->session->expects($this->once())->method('regenerate')->with(true)->willReturnSelf();
        $this->submitAccount('changePassword', ['current_password' => 'long-password-123', 'password' => 'new-password-456',
            'password_confirmation' => 'new-password-456', 'name' => 'Injected', 'id' => 2]);
        self::assertSame(303, $this->response->status());
        self::assertSame(1, $this->session->get('user_id'));
        self::assertNull($this->session->get('auth_csrf'));
        self::assertNull($this->db->fetchField('SELECT pending_email FROM users'));
        self::assertNull($this->db->fetchField('SELECT email_verification_token FROM users'));
        $hash = (string) $this->db->fetchField('SELECT password_hash FROM users');
        self::assertTrue(password_verify('new-password-456', $hash));
        self::assertFalse(password_verify('long-password-123', $hash));
        self::assertSame('Alice', $this->db->fetchField('SELECT name FROM users'));
        self::assertSame('user', $this->db->fetchField('SELECT role FROM users'));
        $this->controller()->account();
        self::assertNotSame('login-token', $this->rendered['csrf_token']);
        self::assertSame($this->session->get('auth_csrf'), $this->rendered['csrf_token']);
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
