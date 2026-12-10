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


## Modifier les lignes d’une commande

Ouvrir la fiche `/commandes/<id>`, puis **Modifier les lignes**. Il est possible
d’ajouter ou retirer des produits et de changer les quantités. Cliquer sur
**Enregistrer les modifications** pour sauvegarder les lignes et le total recalculé.

- Seuls les brouillons sont modifiables ; une commande conserve au moins une ligne.
- Un utilisateur modifie ses propres commandes. Un gestionnaire ou administrateur
  peut modifier les brouillons de tous les utilisateurs.
- Le prix unitaire des produits déjà présents est conservé. Un produit ajouté
  utilise son prix actuel en base. Les prix et totaux du formulaire ne sont pas fiables
  et ne sont jamais utilisés pour l’enregistrement.
- Les lignes et le total sont sauvegardés dans une transaction : tout échec annule
  l’ensemble des modifications. Le stock reste inchangé.
- L’aperçu du total évolue dans le navigateur ; le recalcul définitif et la
  persistance interviennent à l’enregistrement. Le client et l’auteur ne sont pas modifiés.
## Consulter les commandes

Le lien **Commandes** du menu ouvre `/commandes`. La liste affiche toutes les
commandes non supprimées, par pages de 10 : client, auteur, date, statut, nombre
de lignes et total. Cliquer sur le numéro ou **Voir le détail** ouvre la fiche.

La fiche présente les coordonnées du client, les produits, les quantités, les
prix unitaires enregistrés, les montants des lignes et le total. Les données des
clients et produits archivés restent visibles dans l’historique.
La consultation de toutes les commandes est autorisée aux utilisateurs,
gestionnaires et administrateurs connectés ; les droits de modification restent
contrôlés séparément.
