<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\User;

class EmailVerification
{
    /** @var LocalEmail */
    private $mail;

    public function __construct(LocalEmail $mail)
    {
        $this->mail = $mail;
    }

    public function issue(User $user, ?string $newEmail = null): void
    {
        $target = $newEmail ?? $user->pending_email ?? $user->email;
        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', time() + 3600);
        $user->copyFrom([
            'pending_email' => $target === $user->email ? null : $target,
            'email_verification_token' => hash('sha256', $token),
            'email_verification_expires_at' => $expires,
        ])->save();
        $this->mail->send('verification', [
            'destinataire' => $target,
            'lien' => $this->mail->link('email/confirmer/' . $token),
            'expiration' => $expires,
        ]);
        if ($target !== $user->email) {
            $this->mail->send('changement-adresse', [
                'destinataire' => $user->email,
                'message' => "Une modification de votre adresse a été demandée. Votre adresse actuelle reste utilisable jusqu'à confirmation de la nouvelle. Si vous n'êtes pas à l'origine de cette demande, changez votre mot de passe.",
            ]);
        }
    }
}
