<?php

declare(strict_types=1);

namespace App\Utils;

final class Navigation
{
    private const KEYS = [
        'clients' => ['q', 'sort', 'direction', 'page'],
        'produits' => ['q', 'category_id', 'sort', 'direction', 'page'],
        'commandes' => ['q', 'status', 'date_from', 'date_to', 'sort', 'direction', 'page'],
        'archives' => ['type', 'etat', 'page'],
    ];

    /** @param array<array-key, mixed> $query */
    public static function listPath(string $section, array $query): string
    {
        $values = [];
        foreach (self::KEYS[$section] ?? [] as $key) {
            $value = $query[$key] ?? null;
            if ((is_string($value) || is_int($value)) && strlen((string) $value) <= 1000) {
                $values[$key] = (string) $value;
            }
        }
        return $section . ($values === [] ? '' : '?' . http_build_query($values, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Only local list paths from the matching section are accepted.
     * @param mixed $candidate
     */
    public static function returnPath(string $section, $candidate): string
    {
        if (!is_string($candidate) || strlen($candidate) > 4096
            || preg_match('/[\x00-\x20\\\\]/', $candidate) === 1) {
            return $section;
        }
        $parts = parse_url($candidate);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host'])
            || isset($parts['fragment']) || ($parts['path'] ?? '') !== $section) {
            return $section;
        }
        $query = [];
        parse_str($parts['query'] ?? '', $query);
        return self::listPath($section, $query);
    }
}
