# Vérification des étapes 8 et 9

## Vérifications automatiques

- `composer check` : PHPUnit et PHPStan niveau 8.
- `node --test tests/JavaScript/*.test.cjs` : formulaires et contrastes.
- `node tests/Browser/smoke.cjs` : Chrome installé, PHP et Node, sans paquet npm.

Le scénario navigateur utilise une base SQLite et des sessions temporaires,
sans charger `.env` ni toucher aux données réelles. Il vérifie la connexion,
les filtres après ouverture d’une fiche, le bouton Retour, le rafraîchissement,
la conservation des champs non secrets, la création d’une commande de deux
lignes, les confirmations, une erreur 500 sans trace technique et les listes
vides. Onze écrans sont contrôlés à 320, 375, 768 et 1280 px ; les écrans publics
sont aussi vérifiés à 320 et 375 px. Captures : `app/cache/browser-check/`.

Les mots de passe et jetons ne sont pas enregistrés dans les brouillons du
navigateur. Les brouillons sont retirés à l’envoi et à la déconnexion.

## Test à faire par une personne extérieure au binôme

Cette validation humaine reste à réaliser. Ne pas cocher ce point sur la seule
base des tests automatiques.

1. Sur une base de démonstration, se connecter avec un compte vendeur.
2. Retrouver un client ; créer une commande avec deux produits et deux quantités.
3. Provoquer une erreur de quantité, comprendre le message puis la corriger.
4. Enregistrer, retrouver la commande avec les filtres, ouvrir le détail et revenir.
5. Sur téléphone, vérifier que les actions et les tableaux restent utilisables.

**À relever :** personne et date, difficulté rencontrée, message mal compris,
correction apportée. Ne pas inscrire ici de données personnelles de clients.

| Personne / date | Remarque observée | Correction / nouveau test |
|---|---|---|
| À compléter après le test extérieur | — | — |
