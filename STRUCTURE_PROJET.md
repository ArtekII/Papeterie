# Principaux dossiers et fichiers du projet

## Dossiers principaux

| Dossier | Rôle |
|---|---|
| `app/Controller/` | Traite les requêtes et prépare les réponses. |
| `app/Model/` | Gère les données et leur accès en base. |
| `app/views/` | Contient les pages et modèles Twig. |
| `app/config/` | Contient la configuration, les routes et le démarrage de l’application. |
| `app/Middleware/` | Effectue des traitements autour des requêtes, comme l’ajout d’en-têtes de sécurité. |
| `app/Utils/` | Contient les classes utilitaires. |
| `app/commands/` | Contient les commandes exécutées dans le terminal. |
| `public/` | Dossier accessible par le navigateur, avec le point d’entrée du site. |
| `migrations/` | Contient les scripts SQL qui créent ou modifient la base de données. |
| `tests/` | Contient les tests automatisés. |
| `vendor/` | Contient les bibliothèques installées par Composer. |

## Fichiers essentiels

| Fichier | Rôle |
|---|---|
| `public/index.php` | Point d’entrée des requêtes web de l’application. |
| `app/config/bootstrap.php` | Initialise l’application et charge ses dépendances. |
| `app/config/routes.php` | Associe les URL aux méthodes des contrôleurs. |
| `app/config/services.php` | Configure les services : base de données, Twig, sessions, etc. |
| `app/config/config.php` | Définit les paramètres de l’application. |
| `app/config/config_sample.php` | Sert de modèle pour créer le fichier `config.php`. |
| `composer.json` | Déclare les dépendances et les commandes du projet. |
| `composer.lock` | Fixe les versions exactes des dépendances. |
| `database.sqlite` | Fichier de la base de données SQLite utilisée par défaut. |
| `runway` | Permet d’exécuter les commandes CLI du projet, par exemple `php runway migrate`. |
| `README.md` | Explique l’installation et l’utilisation du projet. |
| `AGENTS.md` | Définit les conventions à suivre par les assistants de développement. |
| `SECURITY.md` | Présente les règles de sécurité du projet. |

## Parcours d’une requête

1. Le navigateur envoie une requête à l’application.
2. `public/index.php` charge `app/config/bootstrap.php`.
3. Le bootstrap initialise la configuration, les services et les routes.
4. La route sélectionne la méthode du contrôleur à exécuter.
5. Le contrôleur utilise, si nécessaire, un modèle pour accéder aux données et une vue Twig pour produire une page.
6. L’application renvoie la réponse au navigateur.
