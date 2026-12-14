# Papeterie

## Prerequis

- PHP **8.2 ou superieur**
- Composer **2** disponible dans le terminal.
- Extensions PHP : `pdo`, `pdo_sqlite`, `mbstring`, `json` et `session`.
- Pour les tests PHPUnit : `dom`, `xml`, `xmlwriter` et `tokenizer`.

SQLite fonctionne avec un fichier local.

## Installation

Depuis la racine du projet :

```bash
composer install
```

Créer la configuration si elle manque, sans remplacer une configuration existante :

```bash
php -r "if (!file_exists('app/config/config.php')) { copy('app/config/config_sample.php', 'app/config/config.php'); }"
```

Le modèle `app/config/config_sample.php` utilise SQLite et le fichier
`database.sqlite` à la racine. Une variable définie dans `.env` ou dans
l’environnement peut remplacer la configuration, notamment `DB_DRIVER` et
`DB_SQLITE_PATH`. Aucun serveur MySQL n’est nécessaire pour cette installation.
Les migrations métier fournies sont pour **SQLite**.

Créer les tables et charger les données de démonstration :

```bash
php runway migrate
```

Cette commande crée les tables et applique le seed une seule fois grâce à la
table `_migrations`. Lors d’une mise à jour, relancer cette même commande pour
appliquer uniquement les nouvelles migrations. Ne pas réimporter le seed.

Si la base contient déjà des données importées manuellement, le chargement des
données de démonstration peut échouer sur un email existant. Ne supprimez pas
votre base : vérifiez son état et l’historique `_migrations` avant de continuer.

## Lancement

```bash
php -S localhost:8000 -t public/
```

La commande `composer start` lance également ce serveur.

Ouvrir **http://localhost:8000** dans le navigateur. Garder le terminal ouvert ;
utiliser **Ctrl+C** pour arrêter le serveur de développement.


## Comptes de démonstration

Disponibles après `php runway migrate` sur une base neuve, si leurs mots de passe
n’ont pas été modifiés :

| Rôle | Email | Mot de passe |
|---|---|---|
| Administrateur | `admin@papeterie.test` | `password` |
| Vendeur (`user`) | `user@papeterie.test` | `password` |

La connexion est accessible sur `/connexion` et l’inscription sur `/inscription`.
Ces comptes sont réservés au développement local.

## Alertes du tableau de bord

Les gestionnaires et administrateurs voient une alerte **Stock bas** sur le tableau
de bord lorsque des produits actifs ont un stock inférieur ou égal au seuil. Le
seuil vaut `10` par défaut ; il se règle avec `dashboard.low_stock_threshold` dans
`app/config/config.php` ou avec la variable `DASHBOARD_LOW_STOCK_THRESHOLD`. Le
lien de l’alerte ouvre la liste des produits filtrée (`produits?stock_max=…`).
Le comptage est effectué par la base de données.

Ils voient aussi une alerte **Commandes en retard** lorsque des commandes
**validées** (non archivées) ont été passées il y a au moins `7` jours. Le délai se
règle avec `dashboard.late_order_days` ou la variable `DASHBOARD_LATE_ORDER_DAYS`.
Le lien ouvre la liste filtrée des commandes validées jusqu’à la date limite
(`commandes?status=validated&date_to=…`). Les brouillons, commandes livrées,
annulées et archivées ne sont pas comptés. Le comptage est effectué par la base de
données, avec le même filtre que la liste liée.

## Fichiers SQL

- `migrations/` : référence utilisée par `php runway migrate`, avec historique.
- [schema.sql](schema.sql) : schéma SQLite actuel, avec les six tables métier et le suivi des demandes de lien.
- [seed.sql](seed.sql) : données de démonstration avec leurs adresses déjà vérifiées.
- [schema.md](schema.md) : description des champs et règles de suppression.

## Vérification e-mail et réinitialisation

Après cette mise à jour, lancer `php runway migrate` pour ajouter les champs de vérification et la table de limitation. Les comptes déjà présents sont marqués comme vérifiés ; les nouvelles inscriptions doivent confirmer leur adresse avant d’accéder aux clients, produits, commandes et archives. Le profil, le renvoi du lien et la déconnexion restent accessibles.

L’envoi est **simulé en développement** (`app.env = development`) : ouvrir `app/log/email-verification.json` pour récupérer le dernier lien de vérification, ou `app/log/email-reinitialisation.json` pour la réinitialisation. Ouvrir le lien de vérification puis cliquer sur **Confirmer mon adresse**. Les liens de vérification expirent après une heure et sont à usage unique ; un renvoi invalide le précédent lien. Le dossier `app/log` est créé si nécessaire et n’est pas public.

Les liens utilisent `APP_URL` (par défaut `http://localhost:8000`, sans chemin), puis `FLIGHT_BASE_URL` si l’application est dans un sous-dossier. Aucun e-mail réel n’est envoyé : un transport de messagerie devra être configuré pour la production.

Dans le profil, saisir la nouvelle adresse et le mot de passe actuel. L’ancienne adresse reste l’identifiant de connexion jusqu’à la confirmation de la nouvelle. `email-changement-adresse.json` simule la notification à l’ancienne adresse. Si la nouvelle adresse est prise entre-temps, la confirmation échoue sans remplacer l’ancienne.

Les demandes de réinitialisation sont limitées à **3 par adresse sur 15 minutes glissantes**, même pour une adresse inconnue ou un compte archivé. La quatrième retourne HTTP 429 avec `Retry-After`. Les liens de vérification utilisent un quota distinct identique, partagé entre inscription, renvoi et changement d’adresse. Les formulaires invalides ne consomment pas le quota.

Vérification rapide : créer un compte, constater le blocage de `/clients`, confirmer le lien simulé, puis accéder à `/clients`. Tester ensuite un changement d’adresse et vérifier que l’ancien e-mail fonctionne jusqu’à confirmation. `composer check` couvre également les liens expirés, les réutilisations, les conflits d’adresse et les quotas.

