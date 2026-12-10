<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\User;
use App\Utils\Config;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use PDOException;

class AuthController
{
    /** @var Engine */
    private $app;
    /** @var SimplePdo */
    private $db;
    /** @var Session */
    private $session;
    /** @var Config */
    private $config;

    /** @param Engine $app */
    public function __construct(Engine $app, SimplePdo $db, Session $session, Config $config)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->config = $config;
    }

    public function showRegister(): void
    {
        $this->form();
    }

    public function register(): void
    {
        $data = $this->app->request()->data;
        $token = $data['csrf_token'];
        $expected = $this->session->get('registration_csrf');
        if (!is_string($token) || !is_string($expected) || !hash_equals($expected, $token)) {
            $this->app->response()->status(403);
            $this->form(['Le formulaire a expiré. Veuillez réessayer.']);
            return;
        }

        $name = is_string($data['name']) ? trim($data['name']) : '';
        $email = is_string($data['email']) ? strtolower(trim($data['email'])) : '';
        $password = is_string($data['password']) ? $data['password'] : '';
        $confirmation = is_string($data['password_confirmation']) ? $data['password_confirmation'] : '';
        $errors = [];
        if ($name === '' || strlen($name) > 150) {
            $errors[] = 'Le nom est obligatoire et doit contenir au maximum 150 octets.';
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Veuillez saisir une adresse email valide.';
        }
        if (strlen($password) < 12 || strlen($password) > 72 || strpos($password, "\0") !== false) {
            $errors[] = 'Le mot de passe doit contenir entre 12 et 72 octets, sans caractère nul.';
        }
        if ($password !== $confirmation) {
            $errors[] = 'Les mots de passe ne correspondent pas.';
        }
        if ($errors === [] && (new User($this->db))->emailExists($email)) {
            $errors[] = 'Cette adresse email est déjà utilisée.';
        }
        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->form($errors, $name, $email);
            return;
        }

        $user = new User($this->db);
        $user->name = $name;
        $user->email = $email;
        $user->password_hash = password_hash($password, PASSWORD_DEFAULT);
        $user->role = 'user';
        try {
            $user->insert();
        } catch (PDOException $exception) {
            // A concurrent request can reserve this email after the initial check.
            if (!in_array((string) $exception->getCode(), ['23000', '23505'], true)
                || !(new User($this->db))->emailExists($email)) {
                throw $exception;
            }
            $this->app->response()->status(422);
            $this->form(['Cette adresse email est déjà utilisée.'], $name, $email);
            return;
        }
        $this->session->delete('registration_csrf');
        $this->session->set('registration_complete', true);
        $this->redirect('inscription/terminee', 303);
    }

    public function registered(): void
    {
        if ($this->session->get('registration_complete') !== true) {
            $this->redirect('inscription');
            return;
        }
        $this->session->delete('registration_complete');
        $this->app->render('auth/registered');
    }

    public function showLogin(): void
    {
        $this->loginForm();
    }

    public function login(): void
    {
        $data = $this->app->request()->data;
        if (!$this->validAuthToken($data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->loginForm('Le formulaire a expiré. Veuillez réessayer.');
            return;
        }
        $email = is_string($data['email']) ? strtolower(trim($data['email'])) : '';
        $password = is_string($data['password']) ? $data['password'] : '';
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $password === '' || strlen($password) > 72 || strpos($password, "\0") !== false) {
            $this->app->response()->status(422);
            $this->loginForm('Adresse e-mail ou mot de passe incorrect. Vérifiez vos informations et réessayez.', $email);
            return;
        }
        $user = (new User($this->db))->activeByEmail($email);
        // Run a password verification even when the account does not exist.
        $hash = $user !== null ? $user->password_hash : '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $valid = password_verify($password, $hash);
        if (!$valid || $user === null) {
            $this->app->response()->status(422);
            $this->loginForm('Adresse e-mail ou mot de passe incorrect. Vérifiez vos informations et réessayez.', $email);
            return;
        }
        if (password_needs_rehash($user->password_hash, PASSWORD_DEFAULT)) {
            $user->password_hash = password_hash($password, PASSWORD_DEFAULT);
            $user->save();
        }
        $this->session->clear();
        $this->session->regenerate(true);
        $this->session->set('user_id', (int) $user->id);
        $this->redirect('compte', 303);
    }

    public function account(): void
    {
        $id = $this->session->get('user_id');
        $user = is_int($id) ? (new User($this->db))->activeById($id) : null;
        if ($user === null) {
            $this->session->delete('user_id');
            $this->redirect('connexion');
            return;
        }
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('auth/account', ['name' => $user->name, 'email' => $user->email]);
    }

    public function logout(): void
    {
        if (!$this->validAuthToken($this->app->request()->data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->app->response()->write('Le formulaire a expiré. Rechargez la page avant de réessayer.');
            return;
        }
        $this->session->clear();
        $this->session->regenerate(true);
        $this->redirect('connexion', 303);
    }

    private function redirect(string $path, int $status = 303): void
    {
        $this->app->response()->status($status);
        $this->app->response()->header('Location', $this->config->baseUrl() . $path);
    }

    /** @param mixed $token */
    private function validAuthToken($token): bool
    {
        $expected = $this->session->get('auth_csrf');
        return is_string($token) && is_string($expected) && hash_equals($expected, $token);
    }

    private function loginForm(string $error = '', string $email = ''): void
    {
        $token = $this->session->get('auth_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('auth_csrf', $token);
        }
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('auth/login', ['error' => $error, 'email' => $email, 'csrf_token' => $token]);
    }

    /** @param list<string> $errors */
    private function form(array $errors = [], string $name = '', string $email = ''): void
    {
        $token = $this->session->get('registration_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('registration_csrf', $token);
        }
        $this->app->render('auth/register', [
            'errors' => $errors, 'name' => $name, 'email' => $email, 'csrf_token' => $token,
        ]);
    }
}
