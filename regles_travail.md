# Règles de travail


## Branches Git

- Garder `main` utilisable : ne pas y développer directement.
- Créer une branche par fonctionnalité ou correction, à partir de `main` à jour.
- Utiliser des noms explicites, par exemple `feat/gestion-articles`, `fix/calcul-total` ou `docs/installation`.
- Intégrer les modifications dans `main` par une pull request.

## Commits

- Faire des commits ciblés : un changement cohérent par commit.
- Écrire un message clair et concis décrivant la modification.
- Vérifier les fichiers et les modifications avec `git status` et `git diff` avant de les ajouter au commit.


## Pull requests et revue

- Garder les pull requests centrées sur une tâche pour faciliter leur lecture.
- Décrire le problème traité, le résultat obtenu et les vérifications effectuées.
- Résoudre les remarques et les conflits, puis vérifier le résultat avant de fusionner.

## Organisation du code

- Respecter la structure existante 
- Mettre le traitement des requêtes dans les contrôleurs, l’accès aux données dans les modèles et l’affichage dans les vues Twig.
- Utiliser des noms explicites et suivre les conventions des fichiers voisins.
- Injecter les services nécessaires ; ne pas utiliser la façade `Flight::` dans les contrôleurs, modèles ou middlewares.
- Éviter les duplications et les changements sans rapport avec la tâche.
- Ne pas modifier directement les fichiers de `vendor/`.

## Base de données et configuration

- Ne pas modifier une migration déjà appliquée par l’équipe : ajouter une nouvelle migration.
- Appliquer les migrations avec `php runway migrate`.
- Conserver les paramètres locaux dans les fichiers prévus et les secrets dans `.env` ou les variables d’environnement, conformément à [SECURITY.md](SECURITY.md).
- Documenter tout nouveau paramètre et mettre à jour les fichiers d’exemple concernés sans y placer de vrais identifiants.

## Documentation 

- Mettre à jour la documentation lorsque l’installation, la configuration ou l’utilisation change.
- Suivre [SECURITY.md](SECURITY.md) pour les secrets, la validation des entrées, les sessions et les protections web.
- Ne jamais publier de mots de passe, de clés privées ou de données personnelles dans les commits, captures ou messages d’erreur partagés.
- Chaque personne doit pouvoir expliquer le code qu’elle propose, y compris lorsqu’il a été produit avec une aide automatisée.
