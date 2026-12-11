<?php

declare(strict_types=1);

namespace App\Utils;

class LocalEmail
{
    /** @var Config */
    private $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function link(string $path): string
    {
        return rtrim((string) $this->config->get('app.url', 'http://localhost:8000'), '/')
            . $this->config->baseUrl() . $path;
    }

    /** @param array<string, string> $message */
    public function send(string $kind, array $message): void
    {
        // Local demonstration only; a real mail transport must replace this for production.
        if ($this->config->env() !== 'development') {
            return;
        }
        if (!in_array($kind, ['verification', 'changement-adresse', 'reinitialisation'], true)) {
            throw new \InvalidArgumentException('Type de message inconnu.');
        }
        $directory = dirname(__DIR__) . '/log';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Impossible de créer le dossier des messages.");
        }
        $json = json_encode($message, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($directory . '/email-' . $kind . '.json', $json, LOCK_EX) === false) {
            throw new \RuntimeException("Impossible de simuler l'envoi.");
        }
    }
}
