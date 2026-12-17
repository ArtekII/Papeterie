# API Papeterie

Base locale : `http://localhost:8000/api`. Versions : **v1 dépréciée**, **v2 stable**.
Configurer `API_TOKEN` et `API_USER_ID` dans `.env`, appliquer `php runway migrate`, puis lancer `composer start`.
Chaque appel exige `Authorization: Bearer <API_TOKEN>`. Les écritures utilisent les droits du compte `API_USER_ID`, actif et vérifié.

## Routes

Remplacer `{v}` par `v1` ou `v2`. Les réponses ont le type `application/json`, sauf le `204` sans corps.

| Méthode | URL | Action | Succès | Erreurs possibles |
|---|---|---|---|---|
| GET | `/api/{v}/commandes` | Lister les commandes actives | 200 | 400 (paramètres v2) |
| GET | `/api/{v}/commandes/{id}` | Lire une commande et ses lignes | 200 | 404 |
| POST | `/api/{v}/commandes` | Créer un brouillon | 201 + `Location` | 400, 403 |
| PUT | `/api/{v}/commandes/{id}` | Remplacer les lignes d'un brouillon | 200 | 400, 403, 404, 409 |
| DELETE | `/api/{v}/commandes/{id}` | Archiver une commande | 204 | 403, 404, 409 |

Erreurs communes : **401** jeton absent/invalide ; **503** API ou compte d'écriture non configuré ; **500** erreur interne ; **405** méthode interdite avec `Allow`.
Une commande archivée renvoie **404**. Un vendeur modifie ses propres brouillons ; gestionnaires/administrateurs modifient tous les brouillons et peuvent archiver. Une commande validée doit être livrée ou annulée avant archivage (**409**).

## Exemples curl — PowerShell

Exécuter avec `$v = 'v1'` ou `$v = 'v2'`. Adapter les identifiants aux données disponibles ; dates et valeurs des réponses ci-dessous sont illustratives.

```powershell
$base = 'http://localhost:8000/api'
$token = Read-Host 'API_TOKEN'
$auth = "Authorization: Bearer $token"
$v = 'v2'
```

**Créer** : les prix, totaux, auteur, date et statut initial sont calculés/fixés côté serveur. Les champs supplémentaires sont refusés.

```powershell
'{"client_id":1,"lines":[{"product_id":1,"quantity":2}]}' |
  curl.exe -i -H $auth -H 'Content-Type: application/json' --data-binary '@-' "$base/$v/commandes"
```

Réponse **201**, `Location: /api/{v}/commandes/2`. Exemple de corps v1 :

```json
{"id":2,"client":"Rakoto Andry","auteur":"Admin","date_cmd":"2026-12-17 10:00:00","statut":"draft","lignes":[{"produit":"Cahier 100 pages","quantite":2,"prix_unitaire":500,"montant":1000}],"montant":1000}
```

En v2 :

```json
{"data":{"id":2,"client":"Rakoto Andry","auteur":"Admin","date_commande":"2026-12-17 10:00:00","statut":"draft","lignes":[{"produit":"Cahier 100 pages","quantite":2,"prix_unitaire":{"valeur":500,"devise":"MGA"},"montant":{"valeur":1000,"devise":"MGA"}}],"montant":{"valeur":1000,"devise":"MGA"}}}
```

**Lire le détail** : remplacer `2` par l'identifiant reçu dans `Location`.

```powershell
$id = 2
curl.exe -i -H $auth "$base/$v/commandes/$id"
```

Réponse **200**, même corps que la création dans la version choisie.

**Lister** :

```powershell
curl.exe -i -H $auth "$base/v1/commandes"
curl.exe -i -H $auth "$base/v2/commandes?page=1&limite=5&statut=draft"
```

Réponses **200** possibles (un seul brouillon dans cet exemple) :

```json
[{"id":2,"client":"Rakoto Andry","auteur":"Admin","date_cmd":"2026-12-17 10:00:00","statut":"draft","lignes":1,"montant":1000}]
```

```json
{"data":[{"id":2,"client":"Rakoto Andry","auteur":"Admin","date_commande":"2026-12-17 10:00:00","statut":"draft","lignes":1,"montant":{"valeur":1000,"devise":"MGA"}}],"meta":{"page":1,"limite":5,"total":1}}
```

**Modifier** : le client reste inchangé ; les prix des lignes conservées restent ceux enregistrés.

```powershell
'{"lines":[{"product_id":1,"quantity":3}]}' |
  curl.exe -i -X PUT -H $auth -H 'Content-Type: application/json' --data-binary '@-' "$base/$v/commandes/$id"
```

Réponse **200**, même format que le détail, avec `quantite: 3`, montant de ligne et total à `1500` en v1, ou `{"valeur":1500,"devise":"MGA"}` en v2.

**Archiver** :

```powershell
curl.exe -i -X DELETE -H $auth "$base/$v/commandes/$id"
```

Réponse **204**, corps vide ; les lignes et l'historique sont conservés.

## Différences et validation

| Élément | v1 | v2 |
|---|---|---|
| Liste | Tableau brut, 20 premières commandes | `data` + `meta` |
| Détail/création/modification | Objet brut | Objet sous `data` |
| Date | `date_cmd` | `date_commande` (même horodatage) |
| Montants, y compris les lignes | Nombre entier en Ariary | Objet `{valeur, devise: "MGA"}` |
| Pagination | Aucun paramètre | `page=1`, `limite=10` par défaut ; limite 1–100 |
| Filtre | Aucun | `statut=draft`, `validated`, `delivered` ou `cancelled` |
| Erreur | `{"erreur":"message"}` | `{"erreur":{"code":"VALIDATION","message":"…","champs":{}}}` |

`meta.total` compte les commandes après filtrage. Liste/page vide : **200**, `[]` en v1 ou `data: []` avec `meta` en v2. Paramètres v2 invalides : **400**.
POST/PUT exigent 1–100 lignes, des produits existants autorisés, sans doublons, et des quantités entières de 1 à 1 000 000. POST exige aussi un client actif.

Une quantité négative renvoie **400** sans modifier les données. Exemple v2 :

```json
{"erreur":{"code":"VALIDATION","message":"La commande contient des erreurs.","champs":{"lines.0.quantity":"Ligne 1 : la quantité doit être un entier entre 1 et 1 000 000."}}}
```

Autres codes v2 : `UNAUTHORIZED`, `FORBIDDEN`, `NOT_FOUND`, `METHOD_NOT_ALLOWED`, `CONFLICT`, `INTERNAL_ERROR`, `UNAVAILABLE`. Sans détail de champs, `champs` vaut `{}`. Une version inconnue, par exemple `/api/v9/commandes`, renvoie **404** avec `{"erreur":"Route introuvable"}`.

## Dépréciation et migration

V1 dépréciée depuis le **17 décembre 2026** ; retrait annoncé le **30 juin 2027 à 23:59:59 GMT**. Ses routes ajoutent :

```http
Deprecation: true
Sunset: Wed, 30 Jun 2027 23:59:59 GMT
Link: </api/v2/commandes>; rel="successor-version"
```

Migration en cinq étapes :

1. Remplacer `/api/v1` par `/api/v2` et conserver le Bearer token.
2. Lire les résultats sous `data` et parcourir les pages via `meta`.
3. Remplacer `date_cmd` par `date_commande`.
4. Lire `montant.valeur` et `montant.devise`, également dans les lignes.
5. Lire `erreur.message` et `erreur.champs` ; les corps POST/PUT restent identiques.
