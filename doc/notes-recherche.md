# Notes de recherche — Papeterie

Sources consultées le 14 décembre 2026. Cette note relie les notions étudiées aux choix visibles dans le projet. Les recommandations des sources ne signifient pas que toutes leurs mesures sont implémentées.

## 1. Authentification et droits d’accès

**Question :** comment protéger les données même si un utilisateur saisit directement une URL ?

L’authentification identifie le compte ; l’autorisation détermine les actions permises. Il faut vérifier les permissions côté serveur à chaque requête, refuser les droits inconnus et contrôler aussi la propriété des objets. Masquer un bouton ne suffit pas. Source : [OWASP — Authorization Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html).

**Application :** les routes utilisent `PermissionMiddleware` et la matrice `Permissions`. Les services de commande vérifient l’auteur : l’utilisateur modifie ses propres commandes, le gestionnaire et l’administrateur peuvent modifier celles des autres. L’annulation demande un droit distinct. Les mots de passe sont hachés avec `password_hash`, puis vérifiés avec `password_verify` ; le hachage n’est pas un chiffrement réversible. Source : [PHP — password_hash](https://www.php.net/manual/en/function.password-hash.php).

Repères : [routes](../app/config/routes.php), [permissions](../app/Utils/Permissions.php), [commandes](../app/Utils/OrderCreator.php).

## 2. Formulaires, validation et base de données

**Question :** peut-on faire confiance aux données envoyées par le navigateur ?

Non : les attributs HTML et JavaScript peuvent être contournés. Le serveur doit contrôler les identifiants, quantités et valeurs autorisées. Les valeurs SQL passent par des paramètres préparés ; les noms de colonnes de tri sont choisis dans une liste fixe. Sources : [OWASP — Input Validation](https://cheatsheetseries.owasp.org/cheatsheets/Input_Validation_Cheat_Sheet.html), [PHP — requêtes préparées PDO](https://www.php.net/manual/en/pdo.prepared-statements.php).

**Application :** le serveur recalcule le total des commandes et copie le prix enregistré du produit dans `unit_price`. Une évolution ultérieure du prix du catalogue ne modifie donc pas automatiquement les anciennes lignes. Les mutations exigent un jeton CSRF lié à la session. Source : [OWASP — prévention CSRF](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html).

Après un POST classique réussi, la redirection 303 affiche une page en GET. Elle limite le renvoi du formulaire par actualisation, sans remplacer la protection contre les nouvelles tentatives réseau. Source : [MDN — 303 See Other](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Status/303).

## 3. Corbeille, restauration et journal

**Question :** comment restaurer sans rendre les données incohérentes ?

**Choix du projet :** la suppression logique remplit `deleted_at`. La restauration remet ce champ à `NULL`, actualise `updated_at` et écrit l’action `restore` dans la même transaction. Si une écriture échoue, l’ensemble est annulé. Une transaction permet de valider ou d’annuler un groupe d’opérations ; SQLite n’accepte qu’un écrivain simultané. Source : [SQLite — transactions](https://www.sqlite.org/lang_transaction.html).

Une restauration de produit exige une catégorie active ; une restauration de commande exige un client et un compte auteur actifs. Les données parentes doivent être restaurées d’abord, sans restauration automatique en cascade. La suppression définitive est réservée à l’administrateur et vérifie les références restantes.

Le journal conserve des identifiants, une action et une date, sans mot de passe ni jeton. Sa consultation est réservée à l’administrateur. Source : [OWASP — Logging Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html).

**Incident rencontré :** ajouter `restore` dans `AuditLogger` ne suffisait pas : la contrainte SQL du journal le refusait. L’erreur 500 et les journaux ont permis de repérer l’oubli. Une migration a autorisé cette valeur. Les contraintes `CHECK` font partie du schéma et doivent évoluer avec le code. Source : [SQLite — contraintes de table](https://www.sqlite.org/lang_createtable.html).

Repères : [ArchiveManager](../app/Utils/ArchiveManager.php), [AuditLogger](../app/Utils/AuditLogger.php), [migration](../migrations/20261214000000_allow_restore_in_audit_log.sql).

## 4. Réinitialisation et vérification d’adresse

**Question :** comment éviter la réutilisation d’un lien sensible ?

Un jeton doit être imprévisible, limité dans le temps et invalidé après utilisation. Une réponse générique à une demande de réinitialisation évite de révéler directement l’existence d’un compte. Source : [OWASP — Forgot Password Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html).

**Application :** les jetons de réinitialisation et de confirmation sont aléatoires, conservés sous forme d’empreintes et expirants. Une mise à jour conditionnelle vérifie leur validité lors de leur consommation. Les demandes de liens sont limitées. L’envoi d’e-mails reste simulé par `LocalEmail` : le transport réel est à intégrer.

## 5. Coupure réseau et prévention des doublons

**Question :** que faire si le serveur enregistre la commande mais que sa réponse est perdue ?

L’état `navigator.onLine` est un indicateur, pas une preuve que le serveur est joignable. Il faut aussi gérer les échecs de `fetch`, les délais et les réponses HTTP en erreur ; `fetch` ne rejette pas automatiquement une réponse 403 ou 500. Sources : [MDN — navigator.onLine](https://developer.mozilla.org/en-US/docs/Web/API/Navigator/onLine), [MDN — utiliser Fetch](https://developer.mozilla.org/en-US/docs/Web/API/Fetch_API/Using_Fetch).

**Application :** le formulaire de création conserve sa saisie, affiche l’échec et propose « Réessayer ». La tentative est figée tant que son résultat est incertain. Le retour du réseau ne déclenche aucun envoi automatique.

Chaque demande possède une clé. La clé primaire composée `(user_id, request_key)` empêche deux réservations identiques ; une empreinte permet de refuser la même clé avec des données différentes. La réservation et la commande sont validées ensemble : un nouvel essai identique retrouve la commande existante. Désactiver le bouton limite les clics, mais la garantie vient du traitement serveur et de la base. Sources techniques : [SQLite — contraintes PRIMARY KEY et UNIQUE](https://www.sqlite.org/lang_createtable.html), [SQLite — transactions](https://www.sqlite.org/lang_transaction.html).

La saisie et la tentative sont conservées dans `sessionStorage`, sans mot de passe ni jeton CSRF. Ce stockage est lié à la session de l’onglet, survit à l’actualisation, mais peut être perdu à sa fermeture ou être indisponible. Source : [MDN — sessionStorage](https://developer.mozilla.org/en-US/docs/Web/API/Window/sessionStorage).

Repères : [script réseau](../public/js/order-network.js), [création serveur](../app/Utils/OrderCreator.php), [table des demandes](../migrations/20261214000001_order_creation_requests.sql). Cette reprise couvre uniquement la création de commande.

## 6. Navigation et accessibilité

| Notion étudiée | Choix du projet | Source |
|---|---|---|
| Debouncing | Attendre 300 ms sans saisie avant la recherche GET pour limiter les requêtes. | [MDN — Debounce](https://developer.mozilla.org/en-US/docs/Glossary/Debounce) |
| Fil d’Ariane | Situer la page dans une navigation nommée et identifier la page courante. | [W3C — Breadcrumb Pattern](https://www.w3.org/WAI/ARIA/apg/patterns/breadcrumb/) |
| Contraste | Viser au moins 4,5:1 pour le texte courant ; les tests de couleurs ne remplacent pas les essais sur appareils. | [W3C — WCAG 2.2, contraste minimum](https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html) |

Les préférences utilisateur n’ont pas encore d’écran dédié. Leur éventuelle réalisation devra contrôler le compte propriétaire côté serveur et valider les valeurs acceptées ; ce n’est pas une fonctionnalité livrée actuellement.

## 7. Vérification et limites

Les contrôles réalisés précédemment comprennent les tests PHPUnit, PHPStan, les tests JavaScript et la recréation de SQLite dans une base temporaire. Les essais manuels complets du binôme sur téléphone et ordinateur restent à faire. Les limites fonctionnelles sont listées dans le [README](../README.md#fonctions-non-terminées-et-limites).

Un dépôt « propre » signifie que l’index et les fichiers de travail ne comportent pas de changement en attente signalé par `git status`. Cela ne prouve ni l’absence de secrets dans les anciens commits ni la qualité du code. Source : [Git — git-status](https://git-scm.com/docs/git-status).

Les notes présentes doivent être relues par le binôme : elles expliquent les choix du code et les sources, sans attester à sa place des essais manuels non réalisés.
