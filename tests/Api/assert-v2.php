<?php

declare(strict_types=1);

/** @return array<string, mixed> */
function apiTestResponse(string $directory, string $name): array
{
    $body = file_get_contents($directory . '/' . $name . '.json');
    if ($body === false) { throw new RuntimeException('Missing HTTP response: ' . $name); }
    $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) { throw new RuntimeException('Invalid response object: ' . $name); }
    return $data;
}

$directory = $argv[1] ?? '';
$list = apiTestResponse($directory, '01-list');
if ($list['meta'] !== ['page' => 1, 'limite' => 5, 'total' => 1]
    || count($list['data']) !== 1
    || $list['data'][0]['montant'] !== ['valeur' => 800, 'devise' => 'MGA']
    || !isset($list['data'][0]['date_commande']) || isset($list['data'][0]['date_cmd'])) {
    throw new RuntimeException('Invalid v2 list format.');
}
if (apiTestResponse($directory, '02-empty') !== ['data' => [], 'meta' => ['page' => 1, 'limite' => 10, 'total' => 0]]) {
    throw new RuntimeException('Invalid empty v2 list.');
}
$created = apiTestResponse($directory, '05-create');
$updated = apiTestResponse($directory, '07-update');
if ($created['data']['id'] !== 2 || $created['data']['montant']['valeur'] !== 1000
    || $updated['data']['montant']['valeur'] !== 1500) {
    throw new RuntimeException('Invalid v2 write response.');
}
$validation = apiTestResponse($directory, '06-validation');
if ($validation['erreur']['code'] !== 'VALIDATION' || !isset($validation['erreur']['champs']['lines.0.quantity'])) {
    throw new RuntimeException('Missing v2 field validation error.');
}
foreach (['04-missing' => 'NOT_FOUND', '09-deleted' => 'NOT_FOUND', '10-query' => 'VALIDATION',
    '11-json' => 'VALIDATION', '12-route' => 'NOT_FOUND', '13-method' => 'METHOD_NOT_ALLOWED', '14-auth' => 'UNAUTHORIZED'] as $name => $code) {
    if (apiTestResponse($directory, $name)['erreur']['code'] !== $code) {
        throw new RuntimeException('Invalid v2 error format: ' . $name);
    }
}
if (file_get_contents($directory . '/08-delete.json') !== '') { throw new RuntimeException('204 must have no body.'); }
echo "v2: 14 HTTP calls and response formats verified.\n";
