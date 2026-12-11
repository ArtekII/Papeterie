# Papeterie

## Prerequis

- PHP **8.2 ou superieur**
- Extensions PHP : `pdo`, `pdo_sqlite`, `mbstring`, `json` et `session`.
- Pour les tests PHPUnit : `dom`, `xml`, `xmlwriter` et `tokenizer`.

SQLite fonctionne avec un fichier local.

## Installation

Depuis la racine du projet :

```bash
composer install
```

La configuration fournie utilise SQLite et le fichier `database.sqlite` à la
racine.

Créer les tables et charger les données de démonstration :

```bash
php runway migrate
```

Si la base contient déjà des données importées manuellement, le chargement des
données de démonstration peut échouer sur un email existant. Ne supprimez pas
votre base : vérifiez son état et l’historique `_migrations` avant de continuer.

## Lancement

```bash
php -S localhost:8000 -t public/
```

Ouvrir **http://localhost:8000** dans le navigateur. Garder le terminal ouvert ;
utiliser **Ctrl+C** pour arrêter le serveur de développement.


## Comptes de démonstration

Disponibles après application du seed, si leurs mots de passe n’ont pas été modifiés :

| Rôle | Email | Mot de passe |
|---|---|---|
| Administrateur | `admin@papeterie.test` | `password` |
| Utilisateur | `user@papeterie.test` | `password` |

La connexion est accessible sur `/connexion` et l’inscription sur `/inscription`.
Ces comptes sont réservés au développement local.

## Archivage et suppression

Avec un compte gestionnaire ou administrateur, ouvrir **Archives** dans le menu
(`/archives`). Choisir le type de données et afficher les éléments actifs pour
les archiver, ou les éléments archivés pour consulter la corbeille. L’archivage
conserve l’historique des commandes.

La suppression définitive est réservée à l’administrateur, après confirmation.
Elle est bloquée si d’autres données référencent l’élément. Les commandes
livrées sont conservées ; seuls les brouillons et les commandes annulées peuvent
être supprimés définitivement, avec leurs lignes.

Les [règles sur les données liées](schema.md#suppressions-et-données-liées)
précisent les cas autorisés et les blocages. Cette fonctionnalité utilise les
colonnes existantes : aucune nouvelle migration n’est nécessaire.

Vérification : `composer check` (PHPUnit et PHPStan).
