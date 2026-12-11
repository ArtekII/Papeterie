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

## Fichiers SQL

- `migrations/` : référence utilisée par `php runway migrate`, avec historique.
- [schema.sql](schema.sql) : copie du schéma métier SQLite actuel, avec les six tables.
- [seed.sql](seed.sql) : copie des données de démonstration de la migration de seed.
- [schema.md](schema.md) : description des champs et règles de suppression.

