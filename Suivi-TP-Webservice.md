# Suivi — TP Webservices REST avec versions

**Binôme** : ArtekII ETU004248, nyaina30 ETU004026
**Classe / promotion** : Groupe B P18
**Dépôt Git** : https://github.com/ArtekII/Papeterie.git
**Branche** : `etape-1-webservice` · **Tag initial** : `v0`

> Remplissez ce fichier au fil du TP, après chaque partie. Il sera récupéré en fin de séance.
> Statuts possibles : `À faire` · `En cours` · `Fait` · `Bloqué`

---

## 1. Avancement

| Partie | Intitulé | Statut | Temps passé (min) | Commit (hash court) |
|--------|----------|--------|-------------------|---------------------|
| 0 | Préparation | Fait | 25 | aa01b2a, 2fad04b |
| 1 | Isoler le modèle | Fait | 20 | e0384bb |
| 2 | Première route API v1 | Fait | 35 | fe2dff0 |
| 3 | Codes HTTP et erreurs JSON | Fait | 25 | 42d2e4c |
| 4 | POST, PUT, DELETE | Fait | 30 | e57acec |
| 5 | Validation et format d'erreur v1 | Fait | 5 | e57acec |
| 6 | Pourquoi versionner (exercice) | Fait | 10 | 071e539 |
| 7 | Version 2 | Fait | 35 | 00ecb71 |
| 8 | Dépréciation de la v1 | Fait | 25 | b71710b |
| 9 | Documentation | Fait | 3 | 41ba374 |
| 10 | Facultatif | Non traité (facultatif) | | |

---

## 2. Preuves de fonctionnement

Collez, pour chaque partie terminée, la commande `curl` utilisée et les premières lignes de la réponse (code de statut compris).

### Partie 0 — Préparation

```
git tag v0
git switch -c etape-1-webservice
curl -i http://127.0.0.1:8000/            -> 200, page d'accueil HTML
curl -i http://127.0.0.1:8000/commandes   -> 303 (redirection vers /connexion, route protégée)
composer check                            -> OK (269 tests, PHPStan sans erreur)
```

### Partie 1 — Isoler le modèle

```
vendor/bin/phpunit tests/Unit/OrderStatusHistoryTest.php -> OK (2 tests, 9 assertions)
composer check                                           -> OK (271 tests, 3374 assertions, PHPStan sans erreur)
grep -E "runQuery|SELECT |INSERT |UPDATE |DELETE FROM" app/Controller -> aucun résultat
```

### Partie 2 — `GET /api/v1/commandes`

```
API_TOKEN=test-token php -d variables_order=EGPCS -S 127.0.0.1:8002 -t public
curl -i -H "Authorization: Bearer wrong" http://127.0.0.1:8002/api/v1/commandes
  -> 401, Content-Type: application/json, {"erreur":"Jeton Bearer invalide"}

curl -i -H "Authorization: Bearer test-token" http://127.0.0.1:8002/api/v1/commandes
  -> 200, Content-Type: application/json
  -> [{"id":3,"client":"Miora Tiana","auteur":"Admin","date_cmd":"2026-12-11 11:24:07","statut":"delivered","lignes":1,"montant":600}, ...]

curl -i -H "Authorization: Bearer test-token" http://127.0.0.1:8002/api/v1/commandes/1
  -> 200, {"id":1,"client":"Rakoto Andry","auteur":"Vendeur","date_cmd":"2026-12-01 10:00:00","statut":"validated","lignes":[...],"montant":800}

composer check -> OK (281 tests, 3431 assertions, PHPStan sans erreur)
```

### Partie 3 — 404 JSON

```
API_TOKEN=test-token php -d variables_order=EGPCS -S 127.0.0.1:8004 -t public
curl -i -H "Authorization: Bearer test-token" http://127.0.0.1:8004/api/v1/commandes/99999
  -> 404, Content-Type: application/json, {"erreur":"Commande introuvable"}

curl -i http://127.0.0.1:8004/api/v1/inconnu
  -> 404, Content-Type: application/json, {"erreur":"Route introuvable"}

curl -i -X POST -H "Authorization: Bearer test-token" http://127.0.0.1:8004/api/v1/commandes
  -> 405, Allow: GET, HEAD, OPTIONS, {"erreur":"Méthode non autorisée"}

composer check -> OK (286 tests, 3444 assertions, PHPStan sans erreur)
```

### Partie 4 — POST / PUT / DELETE

```
create.json : {"client_id":1,"lines":[{"product_id":1,"quantity":2}]}
update.json : {"lines":[{"product_id":1,"quantity":3}]}

curl.exe -i -H "Authorization: Bearer smoke-token" -H "Content-Type: application/json" --data-binary @create.json http://127.0.0.1:60040/api/v1/commandes
  -> HTTP/1.1 201 Created, Content-Type: application/json, Location: /api/v1/commandes/2
  -> {"id":2,"client":"Rakoto Andry","auteur":"Admin",...,"statut":"draft",...,"montant":1000}

curl.exe -i -X PUT -H "Authorization: Bearer smoke-token" -H "Content-Type: application/json" --data-binary @update.json http://127.0.0.1:60040/api/v1/commandes/2
  -> HTTP/1.1 200 OK, montant : 1500, quantité : 3

curl.exe -i -X DELETE -H "Authorization: Bearer smoke-token" http://127.0.0.1:60040/api/v1/commandes/2
  -> HTTP/1.1 204 No Content, corps vide

curl.exe -i -H "Authorization: Bearer smoke-token" http://127.0.0.1:60040/api/v1/commandes/2
  -> HTTP/1.1 404 Not Found, {"erreur":"Commande introuvable"}

curl.exe -i -X POST -H "Content-Type: application/json" --data-binary @create.json http://127.0.0.1:60040/api/v1/commandes
  -> HTTP/1.1 401 Unauthorized, {"erreur":"Jeton Bearer invalide"}

composer check -> OK (322 tests, 3700 assertions, PHPStan sans erreur)
```

### Partie 5 — Validation (400)

```powershell
$url = 'http://localhost:8000/api/v1/commandes'
$casInvalides = @(
  '{"client_id":999999,"lines":[{"product_id":1,"quantity":1}]}',
  '{"client_id":1,"lines":[]}',
  '{"client_id":'
)

foreach ($corps in $casInvalides) {
  try {
    Invoke-RestMethod -Method Post -Uri $url `
      -Headers $headers -ContentType 'application/json' -Body $corps
  }
  catch {
    "HTTP $([int]$_.Exception.Response.StatusCode)"
  }
}
```

```json
{"erreur":"La commande doit contenir entre 1 et 100 lignes."}
```

```powershell
$commande = Invoke-RestMethod -Method Post -Uri $url `
  -Headers $headers -ContentType 'application/json' `
  -Body '{"client_id":1,"lines":[{"product_id":1,"quantity":2}]}'

'{"lines":[{"product_id":1,"quantity":-5}]}' |
  curl.exe -i -X PUT "$url/$($commande.id)" `
    -H "Authorization: $($headers.Authorization)" `
    -H "Content-Type: application/json" --data-binary '@-'
```

Réponse constatée :

```
HTTP/1.1 400 Bad Request
{"erreur":"Ligne 1 : la quantité doit être un entier entre 1 et 1 000 000."}
```


### Partie 7 — Liste v2 avec pagination et filtre

Vérification HTTP sur des bases temporaires :

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tests/Api/run.ps1
```

Résultat constaté :

```
v1: all 8 response bodies and statuses are identical.
v2: 14 HTTP calls and response formats verified.
composer check -> OK (345 tests, 3869 assertions, PHPStan sans erreur)
```

L'appel de liste exécuté par `tests/v2.sh` est :

```bash
curl -i -H "Authorization: Bearer $API_TOKEN" \
  "$API_TEST_URL/api/v2/commandes?page=1&limite=5&statut=validated"
```



### Partie 8 — En-têtes de dépréciation sur la v1

```powershell
$token = Read-Host 'Ton API_TOKEN'
curl.exe -i -H "Authorization: Bearer $token" `
  http://localhost:8000/api/v1/commandes
```

```
HTTP/1.1 200 OK
Deprecation: true
Sunset: Wed, 30 Jun 2027 23:59:59 GMT
Link: </api/v2/commandes>; rel="successor-version"
Content-Type: application/json
```

```powershell
curl.exe -i -H "Authorization: Bearer $token" `
  http://localhost:8000/api/v2/commandes
# HTTP 200, Content-Type: application/json, aucun des trois en-têtes de dépréciation

curl.exe -i -H "Authorization: Bearer $token" `
  http://localhost:8000/api/v9/commandes
# HTTP 404, Content-Type: application/json
# {"erreur":"Route introuvable"}
```


---

## 3. Exercice de la partie 6 : classement des changements

| # | Changement | Compatible ou cassant | Justification (1 phrase) |
|---|------------|-----------------------|--------------------------|
| 1 | Ajouter le champ `email` | **Compatible** | Les champs existants restent disponibles, les clients peuvent ignorer le nouveau champ |
| 2 | Renommer `date_cmd` en `date_commande` | **Cassant** | Les clients qui lisent `date_cmd` ne le trouvent plus |
| 3 | Passer `montant` à un objet `{valeur, devise}` | **Cassant** | Les clients attendent un nombre et reçoivent maintenant un objet |
| 4 | Ajouter le paramètre facultatif `?statut=` | **Compatible** | Sans ce parametre, le comportement reste identique |
| 5 | Entourer la liste d'un objet `{ "data": [...] }` | **Cassant** | Les clients attendent directement un tableau a la racine |
| 6 | Renvoyer 404 au lieu d'une liste vide | **Cassant** | Une lecture auparavant reussie est desormais traitee comme une erreur |

---

## 4. Questions de réflexion

**Partie 2 — Que renvoie l'API quand la table est vide ? Est-ce du JSON valide ?**

Un tableau vide `[]` avec le statut `200` : oui, c'est un JSON valide. Le test `testIndexReturnsEmptyJsonArrayWhenNoActiveOrder()` le vérifie.

**Partie 2 — Comparez la page `/commandes` et la réponse JSON : quelles données sont identiques, lesquelles diffèrent ?**

Les mêmes commandes actives, le même ordre et les mêmes noms de client/auteur. La page formate les dates, les montants en `Ar`, les libellés de statut et ajoute des liens d'action ; le JSON conserve `date_cmd` brute, `montant` numérique et ne contient aucun lien HTML.

**Partie 7 — Pourquoi n'est-il pas nécessaire de dupliquer le SQL entre la v1 et la v2 ?**

Les deux versions appellent les mêmes modèles ActiveRecord et services métier.
Le filtrage, la pagination et le comptage existaient dans `Order` ; seules la
lecture des paramètres et la présentation des réponses changent.

**Partie 7 — Où modifier le code si une nouvelle règle de validation apparaît ? Combien de fichiers sont concernés ?**

Une règle métier sur le client ou les lignes se modifie dans
`app/Utils/OrderCreator.php` : un seul fichier de règles partagé par le web,
la v1 et la v2. Les tests de cette règle doivent également être mis à jour.

**Partie 7 — Quel changement du cahier aurait pu être ajouté à la v1 sans la casser ? Pourquoi ne l'a-t-on pas fait ?**

Le filtre facultatif `?statut=` aurait pu être ajouté sans changer les appels
qui ne le fournissent pas. Il est réservé à la v2 pour conserver le contrat v1
tel quel et regrouper les évolutions du TP dans la nouvelle version.

---

## 5. Test de non-régression de la v1

| Appel testé | Réponse identique avant/après la v2 ? (oui/non) | Si non, correction apportée |
|-------------|-----------------------------------------------|-----------------------------|
| Liste | oui | Corps et code identiques aux références de `tests/Api/expected-v1/`. |
| Un élément | oui | Comparaison exacte sur une fixture avec date fixe. |
| Élément inexistant (404) | oui | Message v1 conservé. |
| Création | oui | Corps et code identiques ; `Location` v1 également vérifié. |
| Validation (400) | oui | Message simple v1 conservé, sans détail v2. |
| Suppression | oui | `204` et corps vide conservés ; lecture suivante en `404`. |

---

## 6. Difficultés rencontrées

| Partie | Difficulté | Solution trouvée (ou question restée ouverte) |
|--------|------------|-----------------------------------------------|
| 0 | `composer check` échouait avant toute modification : 38 tests Twig sans fonction `t()`, plus une erreur PHPStan dans `PreferencesController`. | Alignement des tests sur `Tests\Support\TwigTestEnvironment` et suppression d'une clé `notifications` (entier) passée dans un tableau d'erreurs `string`. Commit `2fad04b`. |
| 1 | `eq('order_status_history.order_id', ...)` renvoyait 0 ligne : ActiveRecord échappe le point comme un identifiant unique. | Utilisation de `eq('order_id', ...)` ; le nom de colonne reste non ambigu avec la jointure sur `users`. |
| 1 | Le nouveau test `OrderStatusHistoryTest.php` était ignoré par `.gitignore` (`tests/Unit/*`). | Ajout d'une exception `!tests/Unit/OrderStatusHistoryTest.php`, puis vérification avec `git status --short --untracked-files=all`. |
| 2 | Un middleware qui renvoie `false` déclenche ensuite le `halt(403, 'Forbidden')` de Flight, ce qui écraserait le corps JSON d'erreur. | `ApiAuthMiddleware` appelle directement `jsonHalt()` avec le statut voulu, puis retourne `false` pour arrêter la chaîne. |
| 2 | Les variables d'environnement réelles ne sont pas copiées dans `$_ENV` quand aucun `.env` n'existe (selon `variables_order`). | Test curl lancé avec `php -d variables_order=EGPCS` ; en usage normal, renseigner `API_TOKEN` dans `.env`. |
| 3 | Le sujet propose `str_starts_with()` et une classe `Reponse` statique avec `Flight::json()`. | Préférence pour `strpos(...) === 0` (portable) et `ApiResponder` injecté ; les maps `notFound`/`methodNotFound` restent dans `services.php` avec `$app->map()`. |
| 5 | PowerShell affichait le statut HTTP sans le corps JSON ; `ErrorDetails.Message` restait vide. | Utilisation de `curl.exe -i` avec le JSON envoyé sur l'entrée standard (`--data-binary '@-'`) pour afficher le statut et le corps. |
| 5 | Le PUT de validation visait une commande déjà archivée et renvoyait `404`. | Création d'un nouveau brouillon avant le PUT invalide ; le test renvoie alors `400` avec le message attendu. |
| 7 | Les dates courantes du seed rendaient la comparaison HTTP non reproductible. | Date du seed et horloge des services figées uniquement dans la fixture isolée |
| | | |

---

## 7. Usage de l'IA

L'IA est autorisée. Notez chaque usage significatif.

| Partie | Outil utilisé | Demande formulée (résumé) | Réponse utilisée telle quelle, adaptée ou rejetée ? | Vérification faite (test, lecture, curl) |
|--------|---------------|---------------------------|------------------------------------------------------|-------------------------------------------|
| 0 | OpenCode (IA) | Lire les deux fiches TP, cartographier le projet et préparer un plan compatible avec les conventions du dépôt. | Adaptée : structure `app/api/` du sujet remplacée par `App\Controller\Api\...`, `Flight::` remplacé par injection de `Engine`. | Lecture des fichiers, exploration de `app/`, `composer check`, curl. |
| 1 | OpenCode (IA) | Extraire la requête SQL de l'historique des statuts vers `OrderStatusHistory` avec ActiveRecord et ajouter un test SQLite. | Adaptée : utilisation de `select()`, `join()`, `eq()`, `order()` et `findAll()` au lieu d'un `CommandeModel` statique générique. | `vendor/bin/phpunit tests/Unit/OrderStatusHistoryTest.php`, `composer check`, relecture de `app/views/orders/show.twig`. |
| 2 | OpenCode (IA) | Ajouter les routes `/api/v1/commandes`, le middleware Bearer, le presenter v1 et les tests. | Adaptée : `Flight::group()/Flight::json()` remplacés par `$router->group()` et `$app->json()` ; `show(string $id)` pour respecter le passage des paramètres par Flight. | `composer check` (281 tests), curl 401/200 sur un serveur local. |
| 3 | OpenCode (IA) | Centraliser les erreurs JSON et traiter 404/405/500 sous `/api`. | Adaptée : `api/Reponse.php` devenu `ApiResponder` injecté ; `ApiErrorHandler` testable séparément au lieu de fermetures `Flight::map()` dans les contrôleurs. | `composer check` (286 tests), curl 404/405 sur un serveur local. |
| 4 | Codex (IA) | Ajouter POST, PUT et DELETE en réutilisant les services métier et permissions de Papeterie. | Adaptée au schéma : `client_id`/`lines`, auteur configuré par `API_USER_ID`, montants calculés et suppression douce. | Tests des écritures, permissions et erreurs, curl 201/200/204/404/401 sur une base temporaire. |
| 5 | Codex (IA) | Vérifier la validation partagée | Adaptée à PowerShell : affichage du JSON avec `curl.exe` lorsque `ErrorDetails.Message` est vide ; réutilisation de la validation déjà implémentée en partie 4. | Tests manuels POST/PUT avec réponses `400` |
| 7 | Codex (IA) | Ajouter la v2 et vérifier la non-régression de la v1. | Adaptée aux modèles existants, aux statuts de Papeterie et à l'injection de dépendances ; scripts HTTP isolés utilisables depuis PowerShell. |  `composer check`, comparaison exacte de huit réponses v1. |
| 8 | Codex (IA) | Verifier le middleware de dépréciation et compléter les preuves dans le suivi. | Adaptée au dépôt : `Engine` et `Config` injectés, middleware limité au groupe v1, lien de remplacement compatible avec un sous-dossier. | comparaison des réponses v1, en-têtes confirmés manuellement, vérification HTTP de la v2 et de `/api/v9/commandes`. |
| | | | | |
| | | | | |

Question : citez une proposition de l'IA que vous avez dû corriger, et expliquez l'erreur.

Le sujet propose `Flight::json()` et une arborescence `app/api/`, `app/models/`. C'est conforme à la documentation Flight mais pas aux conventions du dépôt : l'AGENTS.md interdit la façade `Flight::` dans la couche applicative et impose `App\Controller`, `App\Model` et les routes dans `app/config/routes.php`. Le plan a donc été corrigé pour injecter `flight\Engine` et placer les contrôleurs API sous `app/Controller/Api/`.

---

## 8. Répartition du travail dans le binôme

| Membre | Parties principalement réalisées | Parties relues ou testées pour l'autre |
|--------|----------------------------------|----------------------------------------|
| 4026 | Partie 0 - 3 | Partie 0, 2,3 |
| 4248 | Partie 4 - 9 | |

---

## 9. Bilan

**Trois notions retenues :**

1. Partage des modeles et validations pour eviter de dupliquer le SQL
2. Utilisation des verbes HTTP et bon code status
3. Versionner les réponses avec des présentateurs et des tests de non-régression permet d'ajouter une v2 sans casser les clients de la v1.

**Une chose à améliorer dans votre API si vous aviez deux heures de plus :**

Remplacer le jeton Bearer unique par un jeton par client, révocable et lié à son propre utilisateur.
