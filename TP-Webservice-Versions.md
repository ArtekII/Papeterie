# TP — Webservices REST avec versions (FlightPHP)

**Niveau** : L3 — travail en binôme
**Durée estimée** : 3 h
**Outils** : PHP 8+, FlightPHP 3, SQLite, Git, curl ou Postman
**IA** : autorisée. L'usage est à noter dans le fichier de suivi (`Suivi-TP-Webservice.md`).

---

## 1. Contexte et objectif

L'application Papeterie (version 0) affiche des pages HTML générées par FlightPHP et Twig à partir d'une base SQLite. Les données ne sont accessibles que par ces pages.

Dans ce TP, vous allez :

1. exposer les mêmes données en JSON par des **webservices REST** ;
2. faire évoluer l'API en ajoutant une **version 2**, sans casser les clients de la **version 1**.

Règle d'or du TP : **le modèle n'est écrit qu'une seule fois**. Les pages web et l'API appellent les mêmes classes de modèle. Seule la couche de sortie change (HTML ou JSON).

```
GET /commandes          → App\Controller\OrderController          → App\Model\Order + OrderCreator → SQLite → HTML (Twig)
GET /api/v1/commandes   → App\Controller\Api\V1\OrderControllerV1 → App\Model\Order + OrderCreator → SQLite → JSON (format v1)
GET /api/v2/commandes   → App\Controller\Api\V2\OrderControllerV2 → App\Model\Order + OrderCreator → SQLite → JSON (format v2)
```

> Ressource retenue : **les commandes** (table `orders`), qui est la ressource principale de l'application. Le modèle partagé est `App\Model\Order` ; les règles métier déjà partagées avec le formulaire web sont `App\Utils\OrderCreator`, `OrderWorkflow` et `ArchiveManager`.

### Correspondance des champs

| Champ brut (`orders`) | Champ API | Remarque |
|-----------------------|-----------|----------|
| `id` | `id` | entier |
| `clients.name` (jointure) | `client` | nom du client, pas `client_id` |
| `total` (`NUMERIC`) | `montant` | montant entier en Ariary dans la v1, objet `{valeur, devise}` dans la v2 |
| `status` | `statut` | `draft`, `validated`, `delivered`, `cancelled` |
| `ordered_at` (`AAAA-MM-JJ HH:MM:SS`) | `date_cmd` | date seule `AAAA-MM-JJ` ; renommée `date_commande` en v2 |

### Compétences visées

- Concevoir des routes REST cohérentes (ressources, verbes, codes HTTP).
- Séparer modèle, contrôleur et présentation.
- Distinguer un changement compatible d'un changement cassant.
- Faire cohabiter plusieurs versions d'une API et organiser le retrait de l'ancienne.

---

## 2. Organisation du code

Structure retenue (adaptée aux conventions du dépôt — voir `AGENTS.md`) :

```
app/
├── config/
│   ├── routes.php                 ← groupes /api/v1 et /api/v2 et leurs middleware
│   └── services.php               ← ApiResponder partagé, erreurs/notFound JSON
├── Controller/
│   ├── OrderController.php        ← pages HTML existantes
│   └── Api/
│       ├── ApiResponder.php       ← réponses JSON (Engine injecté, pas de Flight::)
│       ├── ApiErrorHandler.php    ← 404/405/500 JSON sous /api
│       ├── V1/OrderControllerV1.php
│       ├── V1/OrderPresenterV1.php
│       ├── V2/OrderControllerV2.php
│       └── V2/OrderPresenterV2.php
├── Middleware/
│   ├── ApiAuthMiddleware.php      ← Bearer token
│   └── DeprecationMiddleware.php  ← en-têtes de retrait de la v1
├── Model/
│   └── Order.php                  ← accès base partagé (ActiveRecord)
└── Utils/
    ├── OrderCreator.php           ← création/modification + validation partagée
    ├── OrderWorkflow.php          ← statuts
    └── ArchiveManager.php         ← suppression douce + audit
docs/API.md
tests/v1.sh, tests/v2.sh, tests/Unit/Api*Test.php
```

> Le sujet propose `Flight::json()` et `app/api/`. Ici la façade `Flight::` est interdite dans la couche applicative : les contrôleurs reçoivent `flight\Engine` par injection et appellent `$this->app->json()`. Les routes restent dans `app/config/routes.php`.

Table de départ (extrait de `migrations/20261208092844_create_papeterie_schema.sql`) :

```sql
CREATE TABLE IF NOT EXISTS orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    client_id INTEGER NOT NULL REFERENCES clients(id),
    user_id INTEGER NOT NULL REFERENCES users(id),
    status TEXT NOT NULL DEFAULT 'draft',
    total NUMERIC NOT NULL DEFAULT 0,
    ordered_at TEXT NOT NULL DEFAULT (datetime('now')),
    created_at TEXT,
    updated_at TEXT,
    deleted_at TEXT
);
```

Les lignes sont dans `order_lines` (`product_id`, `quantity`, `unit_price`, `line_total`). Le prix unitaire et le total sont calculés côté serveur par `OrderCreator` : le client n'envoie que `client_id` et `lines[]`.

---

## Partie 0 — Préparation 

1. Posez le tag sur l'état initial : `git tag v0`.
2. Créez la branche : `git switch -c etape-1-webservice`.
3. Vérifiez que l'application démarre : `composer start`.
4. Vérifiez que `curl` fonctionne :
   ```bash
   curl -i http://127.0.0.1:8000/                  # 200, page d'accueil HTML
   curl -i http://127.0.0.1:8000/commandes         # 303 vers /connexion (route protégée)
   ```
5. Vérifiez le socle avant toute évolution : `composer check` doit être vert.

> Dans ce dépôt, `composer check` échouait au départ : les tests Twig construisaient un `Environment` sans la fonction `t()` utilisée par `layout.twig`, et PHPStan signalait une clé `notifications` de type `int` dans un tableau d'erreurs `string`. Corrigé dans le commit `2fad04b`.

**Vérification** : page HTML présente (ou redirection vers la connexion pour une route protégée), tag `v0` existe, `composer check` vert.

---

## Partie 1 — Isoler le modèle

Dans ce dépôt, les routes et les vues ne contiennent pas de SQL. La seule requête SQL restante était dans `app/Controller/OrderController.php` : l'historique des statuts d'une commande.

### Travail à faire

1. Ajoutez `forOrder(int $orderId): array` dans `app/Model/OrderStatusHistory.php`. La classe étend déjà `flight\ActiveRecord` et reçoit `SimplePdo` par injection.

```php
<?php
public function forOrder(int $orderId): array
{
    $this->select('order_status_history.*, users.name AS user_name');
    $this->join('users', 'users.id = order_status_history.user_id');
    $this->eq('order_id', $orderId);
    $this->order('order_status_history.created_at ASC, order_status_history.id ASC');
    /** @var list<self> $rows */
    $rows = $this->findAll();

    // Retourne une liste de tableaux avec id, order_id, old_status,
    // new_status, user_id, created_at et user_name.
}
```

2. Appelez cette méthode depuis `renderOrder()` :

```php
'status_history' => (new OrderStatusHistory($this->db))->forOrder($id),
```

3. Ajoutez `tests/Unit/OrderStatusHistoryTest.php` avec une base SQLite en mémoire : la méthode ne retourne que les lignes de la commande demandée, dans l'ordre chronologique, avec le nom de l'utilisateur.

4. Autorisez le nouveau fichier de test dans `.gitignore` (`!tests/Unit/OrderStatusHistoryTest.php`), car les tests unitaires du dépôt sont suivis explicitement.

### Vérification

- `vendor/bin/phpunit tests/Unit/OrderStatusHistoryTest.php` → `OK (2 tests)`.
- `composer check` → `OK (271 tests, 3374 assertions)`, PHPStan sans erreur.
- La page de détail d'une commande affiche toujours l'historique des statuts et les noms d'utilisateurs.
- Aucune requête SQL ne reste dans `app/Controller/*.php` ni dans `app/views/*.twig`.

### Pièges

- Avec ActiveRecord, `eq('order_status_history.order_id', ...)` échappe le point comme un identifiant unique : utiliser `eq('order_id', ...)`.
- La jointure `LEFT` sur `users` conserve les historiques dont l'utilisateur a été supprimé (`user_name` vaut alors `null`).

**Commit** : `e0384bb` — `refactor: isoler l'historique des statuts`

---

## Partie 2 — Première route API v1 : lecture

### Travail à faire

1. Ajoutez `api.token` et `api.user_id` dans `config_sample.php`, `.env.example` et `Config::ENV_MAP` (`API_TOKEN`, `API_USER_ID`). Le token réel reste dans `.env`, jamais dans le dépôt.
2. Créez `app/Middleware/ApiAuthMiddleware.php` : lecture de l'en-tête `Authorization` via `$app->request()`, comparaison avec `hash_equals()`, réponse JSON `401` si le jeton est absent ou invalide, `503` si l'API n'est pas configurée.
3. Ajoutez le groupe dans `app/config/routes.php`, à l'intérieur du groupe `SecurityHeadersMiddleware` :

```php
$router->group('/api/v1', function (Router $router) {
    $router->get('/commandes', [OrderControllerV1::class, 'index']);
    $router->get('/commandes/@id:[0-9]+', [OrderControllerV1::class, 'show']);
}, [ApiAuthMiddleware::class]);
```

Pas de `AuthMiddleware` ni de `CsrfMiddleware` : l'API est stateless et authentifiée par Bearer.

4. Créez `app/Controller/Api/V1/OrderControllerV1.php` avec `Engine` et `SimplePdo` injectés :

```php
public function index(): void
{
    $orders = (new Order($this->db))->activePage(20, 0);
    $this->app->json(OrderPresenterV1::many($orders), 200);
}

public function show(string $id): void
{
    // activeById(), puis json(..., 200) ou json(['erreur' => ...], 404)
}
```

Le paramètre reste `string` car Flight transmet les paramètres d'URL sous forme de chaînes.

5. Créez `app/Controller/Api/V1/OrderPresenterV1.php`. La v1 renvoie une liste JSON nue, sans enveloppe ni pagination : `id`, `client`, `auteur`, `date_cmd`, `statut`, `lignes` (nombre) et `montant` (entier en ariary). Pour un élément, `lignes` devient la liste détaillée des produits via `OrderLine::forOrder()`.
6. Ajoutez les tests `ApiAuthMiddlewareTest.php` et `OrderControllerV1Test.php`, plus les exceptions `.gitignore`, et vérifiez le câblage dans `RoutesTest.php`.

### Vérification

```bash
API_TOKEN=test-token php -d variables_order=EGPCS -S 127.0.0.1:8002 -t public
curl -i -H "Authorization: Bearer wrong" http://127.0.0.1:8002/api/v1/commandes
# 401, Content-Type: application/json, {"erreur":"Jeton Bearer invalide"}
curl -i -H "Authorization: Bearer test-token" http://127.0.0.1:8002/api/v1/commandes
# 200, Content-Type: application/json, liste des commandes actives
curl -i -H "Authorization: Bearer test-token" http://127.0.0.1:8002/api/v1/commandes/1
# 200, une commande avec ses lignes
```

### Questions

1. Quand la table est vide, l'API renvoie `[]` avec le statut `200` : c'est un JSON valide.
2. Les deux vues montrent les mêmes commandes actives, dans le même ordre, avec le même client et le même auteur. La page HTML formate les dates et les montants en `Ar`, affiche les libellés de statut et propose des actions ; le JSON garde la date brute `ordered_at`, un `montant` numérique et aucun lien d'interface.

**Commit** : `fe2dff0` — `feat: ajouter la lecture API v1`

---

## Partie 3 — Codes HTTP et ressource introuvable

Un webservice communique d'abord par ses **codes de statut**.

| Situation | Code |
|-----------|------|
| Lecture réussie | 200 |
| Création réussie | 201 |
| Suppression réussie (sans corps) | 204 |
| Données envoyées invalides | 400 |
| Ressource inexistante | 404 |
| Verbe non autorisé sur la route | 405 |
| Erreur interne | 500 |

### Travail à faire

1. Le `404` de `OrderControllerV1::show()` existait déjà depuis la partie 2 ; il utilise maintenant le service commun de réponse JSON.
2. Créez `app/Controller/Api/ApiResponder.php` (Engine injecté, enregistré comme service partagé dans `services.php`) :

```php
public function ok($data, int $code = 200): void
{
    $this->app->json($data, $code);
}

public function error(string $message, int $code): void
{
    $this->ok(['erreur' => $message], $code);
}

public function haltError(string $message, int $code): void
{
    $this->app->jsonHalt(['erreur' => $message], $code);
}
```

`haltError()` sert au middleware d'authentification, qui doit arrêter la chaîne sans que Flight remplace le corps par son `403` par défaut.

3. Créez `app/Controller/Api/ApiErrorHandler.php` avec `notFound()`, `methodNotFound(Route $route)` et `serverError()`. Ces méthodes ne répondent en JSON que si l'URL commence par `/api` ; sinon elles laissent Flight et `errors/not_found.twig` gérer les pages HTML.
4. Dans `services.php`, branchez les handlers sur `notFound`, `methodNotFound` et `error`. Pour une méthode refusée, conservez l'en-tête `Allow` avant d'envoyer le JSON `405`.
5. Injectez `ApiResponder` dans `OrderControllerV1` et `ApiAuthMiddleware` (substitution Dice), afin que succès et erreurs aient exactement le même format.

### Vérification

```bash
API_TOKEN=test-token php -d variables_order=EGPCS -S 127.0.0.1:8004 -t public
curl -i -H "Authorization: Bearer test-token" http://127.0.0.1:8004/api/v1/commandes/99999
# 404, Content-Type: application/json, {"erreur":"Commande introuvable"}
curl -i http://127.0.0.1:8004/api/v1/inconnu
# 404, Content-Type: application/json, {"erreur":"Route introuvable"}
curl -i -X POST -H "Authorization: Bearer test-token" http://127.0.0.1:8004/api/v1/commandes
# 405, Allow: GET, HEAD, OPTIONS, {"erreur":"Méthode non autorisée"}
```

Les erreurs 500 de l'API passent aussi par `ApiResponder` : le visiteur reçoit `{"erreur":"Erreur interne"}` sans détail technique.

**Commit** : `42d2e4c` — `feat: uniformiser les erreurs API`

---

## Partie 4 — Écriture : POST, PUT, DELETE 

### Travail à faire

Ajoutez dans le groupe `/api/v1` :

| Verbe | Route | Action | Succès | Échecs |
|-------|-------|--------|--------|--------|
| POST | `/commandes` | créer | 201 + en-tête `Location` | 400 |
| PUT | `/commandes/@id` | modifier | 200 | 400, 404 |
| DELETE | `/commandes/@id` | supprimer | 204 | 404 |

Lecture du corps JSON dans le contrôleur :

```php
$data = json_decode(Flight::request()->getBody(), true);
if (!is_array($data)) {
    Reponse::erreur('Corps JSON invalide', 400);
    return;
}
```

Pour le `201`, ajoutez l'en-tête qui indique l'adresse de la nouvelle ressource :

```php
Flight::response()->header('Location', "/api/v1/commandes/$id");
```

### Vérification

```bash
# Création
curl -i -X POST http://localhost:8000/api/v1/commandes \
  -H "Content-Type: application/json" \
  -d '{"client":"Rakoto","montant":15000,"statut":"en_attente","date_cmd":"2026-12-15"}'

# Modification
curl -i -X PUT http://localhost:8000/api/v1/commandes/1 \
  -H "Content-Type: application/json" \
  -d '{"client":"Rakoto","montant":18000,"statut":"payee","date_cmd":"2026-12-15"}'

# Suppression
curl -i -X DELETE http://localhost:8000/api/v1/commandes/1
```

Après chaque appel, rechargez la page web `/commandes` : les changements doivent apparaître. C'est la preuve que web et API partagent le même modèle.

### Pièges

- Répondre `200` à une création.
- Renvoyer un corps avec un `204`.
- Oublier de vérifier l'existence de la ressource avant `PUT` et `DELETE`.

**Commit** : `feat(api): création, modification, suppression`

---

## Partie 5 — Validation et format d'erreur v1 

### Travail à faire

1. Ajoutez dans le modèle une méthode de validation commune :

```php
public static function valider(array $data): array
{
    $erreurs = [];
    if (empty($data['client']))                       $erreurs['client']  = 'obligatoire';
    if (!isset($data['montant']) || $data['montant'] < 0) $erreurs['montant'] = 'entier positif attendu';
    // TODO : statut parmi une liste autorisée, date au format AAAA-MM-JJ
    return $erreurs;
}
```

2. Appelez-la dans `POST` et `PUT` ; en cas d'erreur, répondez `400`.
3. Appelez la **même méthode** dans le formulaire web. Une règle de gestion modifiée une fois s'applique alors partout.

**Format d'erreur de la v1 (imposé)** : un simple message.

```json
{ "erreur": "montant : entier positif attendu" }
```

> Ce format est volontairement limité. La version 2 l'améliorera (partie 7).

### Vérification

```bash
curl -i -X POST http://localhost:8000/api/v1/commandes \
  -H "Content-Type: application/json" -d '{"client":"","montant":-5}'
```

Réponse attendue : `400` et un message d'erreur JSON.

**Commit** : `feat(api): validation partagée`

---

## Partie 6 — Pourquoi versionner ? (20 min, lecture et exercice)

Votre API v1 est maintenant utilisée par des clients (une page Vue, une application mobile, le script d'un partenaire). Vous ne contrôlez pas leur calendrier de mise à jour. Si vous changez le format des réponses, ils cessent de fonctionner.

### Changement compatible ou cassant ?

- **Compatible** : un client existant continue de fonctionner sans modification (exemple : ajout d'un champ dans la réponse).
- **Cassant** : un client existant peut tomber en panne (exemple : renommer un champ).

### Exercice : classez ces changements

Pour chacun, indiquez « compatible » ou « cassant » dans le fichier de suivi, avec une phrase de justification.

1. Ajouter le champ `email` dans la réponse.
2. Renommer `date_cmd` en `date_commande`.
3. Passer `montant` de `15000` à `{ "valeur": 15000, "devise": "MGA" }`.
4. Ajouter un paramètre facultatif `?statut=payee` sur la liste.
5. Entourer la liste d'un objet `{ "data": [...] }`.
6. Faire renvoyer `404` au lieu de `200` avec une liste vide.

### Stratégies de versionnement

| Stratégie | Exemple | Avantage | Inconvénient |
|-----------|---------|----------|--------------|
| Dans l'URL | `/api/v2/commandes` | Visible, testable dans le navigateur | L'adresse d'une ressource change |
| En-tête | `Accept: application/vnd.monapp.v2+json` | Adresses stables | Moins visible, plus difficile à tester |
| Paramètre | `/commandes?version=2` | Simple à mettre en place | Mélange version et filtres |

**Choix pour ce TP : la version dans l'URL.**

---

## Partie 7 — Créer la version 2 

### Cahier des changements de la v2 (imposé)

| # | Changement | v1 | v2 |
|---|------------|----|----|
| 1 | Enveloppe de la réponse | `[ {...}, {...} ]` | `{ "data": [...], "meta": {...} }` |
| 2 | Nom du champ date | `date_cmd` | `date_commande` |
| 3 | Forme du montant | `15000` | `{ "valeur": 15000, "devise": "MGA" }` |
| 4 | Pagination | aucune | `?page=1&limite=10` + `meta` |
| 5 | Filtre | aucun | `?statut=payee` |
| 6 | Format d'erreur | `{ "erreur": "..." }` | `{ "erreur": { "code": "VALIDATION", "message": "...", "champs": {...} } }` |

Exemple de réponse v2 pour la liste :

```json
{
  "data": [
    {
      "id": 1,
      "client": "Rakoto",
      "montant": { "valeur": 15000, "devise": "MGA" },
      "statut": "payee",
      "date_commande": "2026-12-15"
    }
  ],
  "meta": { "page": 1, "limite": 10, "total": 42 }
}
```

### Architecture : un présentateur par version

Le modèle renvoie toujours les mêmes données brutes. Chaque version possède un **présentateur** qui transforme une ligne de base en objet JSON au format de la version.

```php
<?php
// api/v1/CommandePresenterV1.php
class CommandePresenterV1
{
    public static function presenter(array $c): array
    {
        return $c; // la v1 renvoie les champs tels que la base les fournit
    }
}

// api/v2/CommandePresenterV2.php
class CommandePresenterV2
{
    public static function presenter(array $c): array
    {
        return [
            'id'            => (int) $c['id'],
            'client'        => $c['client'],
            'montant'       => ['valeur' => (int) $c['montant'], 'devise' => 'MGA'],
            'statut'        => $c['statut'],
            'date_commande' => $c['date_cmd'],
        ];
    }
}
```

### Travail à faire

1. **Modèle** : ajoutez des paramètres facultatifs et une méthode de comptage. Ce changement doit rester **compatible** : les appels existants (sans paramètres) fonctionnent comme avant.

```php
public static function lister(?string $statut = null, ?int $limite = null, int $decalage = 0): array
{
    // TODO : ajouter WHERE statut = :statut si fourni,
    //        LIMIT / OFFSET si limite fournie
}

public static function compter(?string $statut = null): int
{
    // TODO
}
```

2. **Présentateur v1** : appliquez-le dans `CommandeControllerV1` (`array_map`), sans changer la réponse.
3. **Contrôleur v2** : créez `CommandeControllerV2` avec les six changements du cahier.
4. **Routes** : ajoutez le groupe `/api/v2` dans `api/routes.php`.
5. **Erreurs v2** : adaptez la validation pour renvoyer le détail champ par champ (`champs`).

### Test de non-régression (obligatoire)

Avant de toucher au modèle, écrivez `tests/v1.sh` avec au moins 6 appels `curl` sur la v1 et enregistrez les réponses :

```bash
#!/bin/bash
BASE=http://localhost:8000/api/v1
curl -s $BASE/commandes            > /tmp/v1_liste.json
curl -s $BASE/commandes/1          > /tmp/v1_une.json
# TODO : autres appels (404, création, validation)
```

Gardez ces fichiers comme référence, puis relancez le script après chaque modification de la partie 7 et comparez avec `diff`. **La v1 ne doit pas changer d'un octet** (sauf les en-têtes de dépréciation de la partie 8).

### Vérification

```bash
curl -s "http://localhost:8000/api/v2/commandes?page=1&limite=5&statut=payee"
curl -s  http://localhost:8000/api/v1/commandes      # inchangé
```

### Questions

1. Pourquoi n'est-il pas nécessaire de dupliquer le SQL entre la v1 et la v2 ?
2. Où modifier le code si une nouvelle règle de validation apparaît ? Combien de fichiers sont concernés ?
3. Quel changement du cahier aurait pu être ajouté à la v1 sans la casser ? Pourquoi ne l'a-t-on pas fait ?

**Commit** : `feat(api): version 2`

---

## Partie 8 — Annoncer le retrait de la v1 

Supprimer la v1 du jour au lendemain casserait les clients. La pratique courante consiste à **annoncer** le retrait par des en-têtes HTTP.

| En-tête | Rôle | Exemple |
|---------|------|---------|
| `Deprecation` | La version est dépréciée | `Deprecation: true` |
| `Sunset` | Date de retrait prévue | `Sunset: Wed, 30 Jun 2027 23:59:59 GMT` |
| `Link` | Adresse de la version de remplacement | `</api/v2/commandes>; rel="successor-version"` |

### Travail à faire

1. Créez `api/DeprecationMiddleware.php` :

```php
<?php
class DeprecationMiddleware
{
    public function before(): void
    {
        $r = Flight::response();
        $r->header('Deprecation', 'true');
        $r->header('Sunset', 'Wed, 30 Jun 2027 23:59:59 GMT');
        $r->header('Link', '</api/v2>; rel="successor-version"');
    }
}
```

2. Appliquez-le au groupe v1 (le troisième argument de `Flight::group` reçoit la liste des middlewares) :

```php
Flight::group('/api/v1', function () {
    // routes v1
}, [new DeprecationMiddleware()]);
```

3. Une version qui n'existe pas (`/api/v9/commandes`) doit renvoyer `404` en JSON (déjà couvert par la partie 3 : vérifiez-le).

### Vérification

```bash
curl -i http://localhost:8000/api/v1/commandes | head -n 12
```

Les en-têtes `Deprecation`, `Sunset` et `Link` doivent apparaître. Relancez ensuite `tests/v1.sh` : seul le corps doit être comparé, les en-têtes sont désormais différents.

**Commit** : `feat(api): dépréciation de la v1`

---

## Partie 9 — Documenter l'API 

Rédigez `docs/API.md` avec :

1. la liste des routes de chaque version (verbe, adresse, description, codes de retour) ;
2. un exemple `curl` et sa réponse pour chaque route ;
3. le tableau des différences entre v1 et v2 (reprenez le cahier de la partie 7) ;
4. le calendrier : date de dépréciation de la v1 et date de retrait (`Sunset`) ;
5. un conseil de migration d'un client v1 vers v2, en 5 lignes maximum.

---

## Partie 10 — Pour aller plus loin (facultatif)

1. Route `GET /api` qui liste les versions disponibles et leur état (`stable`, `dépréciée`).
2. En-tête de réponse `X-API-Version: 2` sur toutes les réponses.
3. Négociation par en-tête `Accept` en plus de l'URL.
4. Tests automatisés (PHPUnit ou script) qui échouent si un champ de la v1 change.
5. Documentation OpenAPI minimale (`openapi.yaml`) et affichage dans Swagger UI.

---

## Livrables

- Dépôt Git avec la branche `etape-1-webservice` et le tag `v1.0-api` posé en fin de TP.
- Code conforme à l'organisation de la section 2.
- `docs/API.md`.
- `tests/v1.sh` et `tests/v2.sh`.
- `Suivi-TP-Webservice.md` rempli.

### Critères de contrôle

| Critère | Points de contrôle |
|---------|--------------------|
| Modèle partagé | Aucun SQL dans les routes ni dans les contrôleurs d'API |
| Codes HTTP | 200, 201, 204, 400, 404 utilisés à bon escient |
| Versions | v1 identique à son comportement d'origine, v2 conforme au cahier |
| Dépréciation | En-têtes présents sur la v1 uniquement |
| Documentation | Un tiers extérieur peut utiliser l'API avec `API.md` seul |
| Historique Git | Un commit par partie, messages clairs |

---

## Aide-mémoire

### Lire le corps JSON, écrire la réponse

```php
$data = json_decode(Flight::request()->getBody(), true);
Flight::json($objet, 201);
Flight::response()->header('Location', '/api/v1/commandes/12');
```

### Paramètres d'URL (`?page=2&limite=10`)

```php
$page   = max(1, (int) (Flight::request()->query['page']   ?? 1));
$limite = min(100, (int) (Flight::request()->query['limite'] ?? 10));
$decalage = ($page - 1) * $limite;
```

### Erreurs fréquentes

| Symptôme | Cause probable |
|----------|----------------|
| Le corps reçu est vide | En-tête `Content-Type: application/json` absent dans la requête, ou lecture de `$_POST` au lieu du corps brut |
| Réponse HTML au lieu de JSON sur une erreur | Gestionnaire `notFound` ou d'erreurs non adapté aux routes `/api` |
| `PUT` renvoie 200 sur un identifiant inexistant | Existence non vérifiée avant la modification |
| La v1 a changé après la v2 | Modification du format dans le modèle au lieu du présentateur |
| Les en-têtes de dépréciation n'apparaissent pas | Middleware non passé en troisième argument du groupe |
