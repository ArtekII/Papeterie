<?php

declare(strict_types=1);

namespace App\Utils;

final class Translator
{
    public const DEFAULT_LOCALE = 'fr';
    /** @var list<string> */
    public const SUPPORTED_LOCALES = ['fr', 'en'];

    /** @var string */
    private $langDir;
    /** @var string */
    private $locale;
    /** @var array<string, string> */
    private $messages = [];
    /** @var array<string, string> */
    private $fallback = [];

    public function __construct(string $langDir, string $locale = self::DEFAULT_LOCALE)
    {
        $this->langDir = rtrim($langDir, DIRECTORY_SEPARATOR);
        $this->fallback = $this->load(self::DEFAULT_LOCALE);
        $this->setLocale($locale);
    }

    public function setLocale(string $locale): void
    {
        $locale = in_array($locale, self::SUPPORTED_LOCALES, true) ? $locale : self::DEFAULT_LOCALE;
        $this->locale = $locale;
        $this->messages = $locale === self::DEFAULT_LOCALE ? $this->fallback : $this->load($locale);
    }

    public function locale(): string
    {
        return $this->locale;
    }

    /** @param array<string, int|float|string> $params */
    public function trans(string $key, array $params = []): string
    {
        $message = $this->messages[$key] ?? $this->fallback[$key] ?? $key;
        foreach ($params as $name => $value) {
            $message = str_replace(':' . $name, (string) $value, $message);
        }
        return $message;
    }

    /** @return array<string, string> */
    private function load(string $locale): array
    {
        $path = $this->langDir . DIRECTORY_SEPARATOR . $locale . '.php';
        $messages = require $path;
        if (!is_array($messages)) {
            throw new \RuntimeException('Invalid language file: ' . $path);
        }
        $result = [];
        foreach ($messages as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }
        return $result;
    }
}
