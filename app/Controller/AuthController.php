<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\User;
use App\Utils\Config;
use App\Utils\FormValidation;
use App\Utils\EmailRequestLimiter;
use App\Utils\EmailVerification;
use App\Utils\LocalEmail;
use App\Utils\AuditLogger;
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
    /** @var EmailRequestLimiter */
    private $limiter;
    /** @var EmailVerification */
    private $verification;
    /** @var LocalEmail */
    private $mail;
    /** @var AuditLogger */
    private $audit;

    /** @param Engine $app */
    public function __construct(Engine $app, SimplePdo $db, Session $session, Config $config, EmailRequestLimiter $limiter, EmailVerification $verification, LocalEmail $mail, AuditLogger $audit)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->config = $config;
        $this->limiter = $limiter;
        $this->verification = $verification;
        $this->mail = $mail;
        $this->audit = $audit;
    }

    public function showRegister(): void
    {
        $this->form();
    }

    public function register(): void
    {
        $data = $this->app->request()->data;
        $name = is_string($data['name']) ? trim($data['name']) : '';
        $email = is_string($data['email']) ? strtolower(trim($data['email'])) : '';
        $token = $data['csrf_token'];
        $expected = $this->session->get('registration_csrf');
        if (!is_string($token) || !is_string($expected) || !hash_equals($expected, $token)) {
            $this->app->response()->status(403);
            $this->form(['form' => 'Le formulaire a expiré. Veuillez réessayer.'], $name, $email);
            return;
        }

        $password = is_string($data['password']) ? $data['password'] : '';
        $confirmation = is_string($data['password_confirmation']) ? $data['password_confirmation'] : '';
        $errors = [];
        if ($name === '' || FormValidation::length($name) > 150) {
            $errors['name'] = 'Le nom est obligatoire et doit contenir au maximum 150 caractères.';
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Veuillez saisir une adresse email valide.';
        }
        if (FormValidation::length($password) < 12 || strlen($password) > 72 || strpos($password, "\0") !== false) {
            $errors['password'] = 'Le mot de passe doit contenir au moins 12 caractères et au maximum 72 octets, sans caractère nul.';
        }
        if ($confirmation === '' || $password !== $confirmation) {
            $errors['password_confirmation'] = 'Les mots de passe ne correspondent pas.';
        }
        if ($errors === [] && (new User($this->db))->emailExists($email)) {
            $errors['email'] = 'Cette adresse email est déjà utilisée.';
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
            $this->form(['email' => 'Cette adresse email est déjà utilisée.'], $name, $email);
            return;
        }
        if ($this->limiter->request($email, 'verification') === 0) {
            $this->verification->issue($user);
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
        $email = is_string($data['email']) ? strtolower(trim($data['email'])) : '';
        if (!$this->validAuthToken($data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->loginForm('Le formulaire a expiré. Veuillez réessayer.', $email);
            return;
        }
        $password = is_string($data['password']) ? $data['password'] : '';
        $fieldErrors = [];
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $fieldErrors['email'] = 'Veuillez saisir une adresse email valide.';
        }
        if ($password === '' || strlen($password) > 72 || strpos($password, "\0") !== false) {
            $fieldErrors['password'] = 'Le mot de passe est obligatoire, limité à 72 octets et sans caractère nul.';
        }
        if ($fieldErrors !== []) {
            $this->audit->loginFailed(null);
            $this->app->response()->status(422);
            $this->loginForm('Adresse e-mail ou mot de passe incorrect. Vérifiez vos informations et réessayez.', $email, $fieldErrors);
            return;
        }
        $user = (new User($this->db))->activeByEmail($email);
        // Run a password verification even when the account does not exist.
        $hash = $user !== null ? $user->password_hash : '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $valid = password_verify($password, $hash);
        if (!$valid || $user === null) {
            $this->audit->loginFailed($user !== null ? (int) $user->id : null);
            $this->app->response()->status(422);
            $message = 'Adresse e-mail ou mot de passe incorrect. Vérifiez vos informations et réessayez.';
            $this->loginForm($message, $email, ['email' => $message, 'password' => $message]);
            return;
        }
        if (password_needs_rehash($user->password_hash, PASSWORD_DEFAULT)) {
            $user->password_hash = password_hash($password, PASSWORD_DEFAULT);
            $user->save();
        }
        $this->session->clear();
        $this->session->regenerate(true);
        $this->session->set('user_id', (int) $user->id);
        $this->session->set('profile_notice', 'Vous êtes connecté.');
        $this->redirect($user->email_verified_at === null ? 'email/verification' : 'compte', 303);
    }

    public function account(): void
    {
        $user = $this->accountUser();
        if ($user !== null) {
            $this->accountForm($user);
        }
    }

    public function updateProfile(): void
    {
        $user = $this->accountUser();
        if ($user === null) {
            return;
        }
        $data = $this->app->request()->data;
        $name = is_string($data['name']) ? trim($data['name']) : '';
        $email = is_string($data['email']) ? strtolower(trim($data['email'])) : '';
        if (!$this->validAuthToken($data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->accountForm($user, ['form' => 'Le formulaire a expiré. Rechargez la page.'], [], $name, $email);
            return;
        }
        $errors = [];
        if (array_key_exists('role', $data->getData())) {
            $errors['form'] = 'Le rôle ne peut pas être modifié depuis le profil.';
        }
        if ($name === '' || FormValidation::length($name) > 150) {
            $errors['name'] = 'Le nom est obligatoire et doit contenir au maximum 150 caractères.';
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Veuillez saisir une adresse email valide.';
        } elseif ($this->emailUsedByAnother($email, (int) $user->id)) {
            $errors['email'] = 'Cette adresse email est déjà utilisée.';
        }
        if (!isset($errors['email']) && $email !== $user->email) {
            $current = is_string($data['current_password']) ? $data['current_password'] : '';
            if ($current === '' || strlen($current) > 72 || strpos($current, "\0") !== false || !password_verify($current, $user->password_hash)) {
                $errors['current_password'] = 'Confirmez votre mot de passe actuel pour changer d’adresse.';
            }
        }
        if ($errors === [] && $email !== $user->email) {
            $wait = $this->limiter->request($email, 'verification');
            if ($wait > 0) {
                $this->app->response()->status(429);
                $this->app->response()->header('Retry-After', (string) $wait);
                $this->accountForm($user, ['email' => 'Trop de demandes. Réessayez dans 15 minutes.'], [], $name, $email);
                return;
            }
        }
        if ($errors === []) {
            // Fixed fields only; the account id always comes from the session.
            $user->copyFrom(['name' => $name]);
            try {
                $user->save();
                if ($email !== $user->email) {
                    $this->verification->issue($user, $email);
                }
            } catch (PDOException $exception) {
                if (!in_array((string) $exception->getCode(), ['23000', '23505'], true)
                    || !$this->emailUsedByAnother($email, (int) $user->id)) {
                    throw $exception;
                }
                $errors['email'] = 'Cette adresse email est déjà utilisée.';
            }
        }
        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->accountForm($user, $errors, [], $name, $email);
            return;
        }
        $this->session->set('profile_notice', $email !== $user->email
            ? 'Un lien de vérification a été envoyé à la nouvelle adresse. Votre ancienne adresse reste active jusqu’à confirmation.'
            : 'Votre profil a été mis à jour.');
        $this->redirect('compte');
    }

    public function changePassword(): void
    {
        $user = $this->accountUser();
        if ($user === null) {
            return;
        }
        $data = $this->app->request()->data;
        if (!$this->validAuthToken($data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->accountForm($user, [], ['form' => 'Le formulaire a expiré. Rechargez la page.']);
            return;
        }
        $current = is_string($data['current_password']) ? $data['current_password'] : '';
        $password = is_string($data['password']) ? $data['password'] : '';
        $confirmation = is_string($data['password_confirmation']) ? $data['password_confirmation'] : '';
        $errors = [];
        if (array_key_exists('role', $data->getData())) {
            $errors['form'] = 'Le rôle ne peut pas être modifié depuis le profil.';
        }
        if ($current === '' || strlen($current) > 72 || strpos($current, "\0") !== false
            || !password_verify($current, $user->password_hash)) {
            $errors['current_password'] = 'Le mot de passe actuel est incorrect.';
        }
        if (FormValidation::length($password) < 12 || strlen($password) > 72 || strpos($password, "\0") !== false) {
            $errors['password'] = 'Au moins 12 caractères et au maximum 72 octets, sans caractère nul.';
        }
        if ($confirmation === '' || $password !== $confirmation) {
            $errors['password_confirmation'] = 'Les mots de passe ne correspondent pas.';
        }
        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->accountForm($user, [], $errors);
            return;
        }
        $user->copyFrom([
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'pending_email' => null, 'email_verification_token' => null, 'email_verification_expires_at' => null,
        ])->save();
        $this->session->regenerate(true);
        $this->session->delete('auth_csrf');
        $this->session->set('profile_notice', 'Votre mot de passe a été modifié.');
        $this->redirect('compte');
    }

    private function accountUser(): ?User
    {
        $id = $this->session->get('user_id');
        $user = is_int($id) ? (new User($this->db))->activeById($id) : null;
        if ($user === null) {
            $this->session->delete('user_id');
            $this->redirect('connexion');
        }
        return $user;
    }

    private function emailUsedByAnother(string $email, int $id): bool
    {
        $other = new User($this->db);
        $other->eq('email', $email)->find();
        return $other->isHydrated() && (int) $other->id !== $id;
    }

    /**
     * @param array<string, string> $profileErrors
     * @param array<string, string> $passwordErrors
     */
    private function accountForm(User $user, array $profileErrors = [], array $passwordErrors = [], ?string $name = null, ?string $email = null): void
    {
        $token = $this->session->get('auth_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('auth_csrf', $token);
        }
        $notice = $this->session->get('profile_notice');
        $this->session->delete('profile_notice');
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('auth/account', [
            'name' => $name ?? $user->name, 'email' => $email ?? $user->email,
            'csrf_token' => $token, 'notice' => is_string($notice) ? $notice : '',
            'profile_errors' => $profileErrors, 'password_errors' => $passwordErrors,
            'pending_email' => $user->pending_email, 'email_verified' => $user->email_verified_at !== null,
        ]);
    }

    public function showForgotPassword(): void
    {
        $token = $this->session->get('auth_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('auth_csrf', $token);
        }
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('auth/forgot_password', ['csrf_token' => $token]);
    }

    public function sendResetLink(): void
    {
        $data = $this->app->request()->data;
        $email = is_string($data['email']) ? strtolower(trim($data['email'])) : '';
        if (!$this->validAuthToken($data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->showForgotPassword();
            return;
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->app->response()->status(422);
            $this->showForgotPassword();
            return;
        }
        $wait = $this->limiter->request($email);
        if ($wait > 0) {
            $this->app->response()->status(429);
            $this->app->response()->header('Retry-After', (string) $wait);
            $this->app->render('auth/forgot_password', [
                'csrf_token' => $data['csrf_token'], 'email' => $email,
                'error' => 'Trop de demandes pour cette adresse. Réessayez dans 15 minutes.',
            ]);
            return;
        }
        $user = (new User($this->db))->activeByEmail($email);
        if ($user !== null) {
            $token = bin2hex(random_bytes(32));
            $user->password_reset_token = $token;
            $user->password_reset_expires_at = (new \DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s');
            $user->save();
            $this->mail->send('reinitialisation', [
                'destinataire' => $email,
                'lien' => $this->mail->link('mot-de-passe-reinitialiser/' . $token),
                'expiration' => $user->password_reset_expires_at,
            ]);
        }
        // This request displays its feedback here, rather than on the login page.
        $this->session->delete('auth_notice');
        $this->session->delete('auth_error');
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('auth/forgot_password', [
            'csrf_token' => $data['csrf_token'], 'email' => $email,
            'notice' => 'Si un compte correspond à cette adresse, un lien de réinitialisation vous sera envoyé.',
        ]);
    }

    public function showResetPassword(string $token): void
    {
        if ((new User($this->db))->activeByPasswordResetToken($token) === null) {
            $this->invalidResetLink($token);
            return;
        }
        $this->resetForm($token);
    }

    public function resetPassword(string $token): void
    {
        $data = $this->app->request()->data;
        if (!$this->validAuthToken($data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->resetForm($token, [], 'Le formulaire a expiré. Rechargez la page avant de réessayer.');
            return;
        }
        $user = (new User($this->db))->activeByPasswordResetToken($token);
        if ($user === null) {
            $this->invalidResetLink($token);
            return;
        }
        $password = is_string($data['password']) ? $data['password'] : '';
        $confirmation = is_string($data['password_confirmation']) ? $data['password_confirmation'] : '';
        $errors = [];
        if (FormValidation::length($password) < 12 || strlen($password) > 72 || strpos($password, "\0") !== false) {
            $errors['password'] = 'Au moins 12 caractères et au maximum 72 octets, sans caractère nul.';
        }
        if ($confirmation === '' || $password !== $confirmation) {
            $errors['password_confirmation'] = 'Les mots de passe ne correspondent pas.';
        }
        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->resetForm($token, $errors);
            return;
        }
        if (!$user->consumePasswordResetToken($token, password_hash($password, PASSWORD_DEFAULT))) {
            $this->invalidResetLink($token);
            return;
        }
        $this->session->delete('auth_csrf');
        $this->session->regenerate(true);
        $this->session->set('auth_notice', 'Votre mot de passe a été réinitialisé. Vous pouvez maintenant vous connecter.');
        $this->redirect('connexion');
    }

    private function invalidResetLink(string $token): void
    {
        $this->app->response()->status(400);
        $this->resetForm($token, [], 'Le lien de réinitialisation est invalide ou a expiré.', true);
    }

    /** @param array<string, string> $fieldErrors */
    private function resetForm(string $token, array $fieldErrors = [], string $error = '', bool $invalidToken = false): void
    {
        $csrfToken = $this->session->get('auth_csrf');
        if (!is_string($csrfToken)) {
            $csrfToken = bin2hex(random_bytes(32));
            $this->session->set('auth_csrf', $csrfToken);
        }
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('auth/reset_password', [
            'token' => $token, 'csrf_token' => $csrfToken, 'field_errors' => $fieldErrors,
            'error' => $error, 'invalid_token' => $invalidToken,
        ]);
    }

    public function verificationPage(): void
    {
        $user = $this->accountUser();
        if ($user === null) {
            return;
        }
        $notice = $this->session->get('verification_notice');
        $this->session->delete('verification_notice');
        $this->verificationForm($user, is_string($notice) ? $notice : '');
    }

    public function resendVerification(): void
    {
        $user = $this->accountUser();
        if ($user === null) {
            return;
        }
        if (!$this->validAuthToken($this->app->request()->data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->verificationForm($user, '', 'Le formulaire a expiré. Rechargez la page.');
            return;
        }
        if ($user->email_verified_at !== null && $user->pending_email === null) {
            $this->redirect('compte');
            return;
        }
        $wait = $this->limiter->request($user->pending_email ?? $user->email, 'verification');
        if ($wait > 0) {
            $this->app->response()->status(429);
            $this->app->response()->header('Retry-After', (string) $wait);
            $this->verificationForm($user, '', 'Trop de demandes. Réessayez dans 15 minutes.');
            return;
        }
        $this->verification->issue($user);
        $this->session->set('verification_notice', 'Un nouveau lien de vérification a été envoyé.');
        $this->redirect('email/verification');
    }

    private function verificationForm(User $user, string $notice = '', string $error = ''): void
    {
        $token = $this->session->get('auth_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('auth_csrf', $token);
        }
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('auth/verify_email', [
            'email' => $user->pending_email ?? $user->email, 'csrf_token' => $token,
            'email_verified' => $user->email_verified_at !== null && $user->pending_email === null,
            'notice' => $notice, 'error' => $error,
        ]);
    }

    public function showEmailConfirmation(string $token): void
    {
        $this->emailConfirmationForm($token);
    }

    public function confirmEmail(string $token): void
    {
        if (!$this->validAuthToken($this->app->request()->data['csrf_token'])) {
            $this->app->response()->status(403);
            $this->emailConfirmationForm($token, 'Le formulaire a expiré. Rechargez la page.');
            return;
        }
        $user = (new User($this->db))->activeByEmailVerificationToken($token);
        try {
            $confirmed = $user !== null && $user->confirmEmail($token);
        } catch (PDOException $exception) {
            if (!in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw $exception;
            }
            $this->app->response()->status(409);
            $this->emailConfirmationForm($token, 'Cette adresse est désormais utilisée par un autre compte. Choisissez une autre adresse depuis votre profil.');
            return;
        }
        if (!$confirmed) {
            $this->emailConfirmationForm($token);
            return;
        }
        $this->session->delete('auth_csrf');
        $this->session->regenerate(true);
        // Confirmation never logs in the owner of the link in another user's session.
        $this->app->response()->header('Cache-Control', 'no-store');
        $this->app->render('auth/confirm_email', ['confirmed' => true]);
    }

    private function emailConfirmationForm(string $token, string $error = ''): void
    {
        $valid = (new User($this->db))->activeByEmailVerificationToken($token) !== null;
        if (!$valid) {
            $this->app->response()->status(400);
            $error = 'Le lien de vérification est invalide ou a expiré.';
        }
        $csrf = $this->session->get('auth_csrf');
        if (!is_string($csrf)) {
            $csrf = bin2hex(random_bytes(32));
            $this->session->set('auth_csrf', $csrf);
        }
        $this->app->response()->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        $this->app->render('auth/confirm_email', [
            'token' => $token, 'csrf_token' => $csrf, 'valid_token' => $valid, 'error' => $error, 'confirmed' => false,
        ]);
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
        $this->session->set('auth_notice', 'Vous êtes déconnecté.');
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

    /** @param array<string, string> $fieldErrors */
    private function loginForm(string $error = '', string $email = '', array $fieldErrors = []): void
    {
        $token = $this->session->get('auth_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('auth_csrf', $token);
        }
        $this->app->response()->header('Cache-Control', 'no-store');
        $notice = $this->session->get('auth_notice');
        $this->session->delete('auth_notice');
        $this->app->render('auth/login', ['error' => $error, 'email' => $email, 'csrf_token' => $token, 'field_errors' => $fieldErrors,
            'notice' => is_string($notice) ? $notice : '']);
    }

    /** @param array<string, string> $errors */
    private function form(array $errors = [], string $name = '', string $email = ''): void
    {
        $token = $this->session->get('registration_csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('registration_csrf', $token);
        }
        $this->app->render('auth/register', [
            'errors' => array_values($errors), 'field_errors' => $errors,
            'name' => $name, 'email' => $email, 'csrf_token' => $token,
        ]);
    }
}
