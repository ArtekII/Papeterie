Schéma des migrations SQLite actuelles, jusqu’à `20261211000002_audit_and_order_history.sql`. Les validations de formulaire sont assurées par l’application ; elles ne sont pas des contraintes `CHECK` dans ces migrations.

| Entité | Attribut | Type SQLite | Contraintes |
|---|---|---|---|
| `users` | `id` | INTEGER | PK, AUTOINCREMENT |
| `users` | `name` | TEXT | NOT NULL |
| `users` | `email` | TEXT | NOT NULL, UNIQUE |
| `users` | `password_hash` | TEXT | NOT NULL |
| `users` | `role` | TEXT | NOT NULL, DEFAULT `'user'` |
| `users` | `created_at` | TEXT | NULL (géré par l'application) |
| `users` | `updated_at` | TEXT | NULL (géré par l'application) |
| `users` | `deleted_at` | TEXT | NULL (suppression logique) |
| `users` | `password_reset_token` | TEXT | NULL (aucune demande en cours) |
| `users` | `password_reset_expires_at` | TEXT | NULL (expiration de la demande) |
| `users` | `email_verified_at` | TEXT | NULL tant que l’adresse n’est pas vérifiée |
| `users` | `pending_email` | TEXT | NULL ou nouvelle adresse en attente ; `email` reste inchangé |
| `users` | `email_verification_token` | TEXT | NULL ou empreinte SHA-256 du jeton, index UNIQUE |
| `users` | `email_verification_expires_at` | TEXT | NULL ou expiration du lien après une heure |
| `password_reset_requests` | `id` | INTEGER | PK, AUTOINCREMENT |
| `password_reset_requests` | `email_hash` | TEXT | NOT NULL, empreinte de l’adresse normalisée et du type de demande |
| `password_reset_requests` | `requested_at` | INTEGER | NOT NULL, horodatage Unix |
| `clients` | `id` | INTEGER | PK, AUTOINCREMENT |
| `clients` | `name` | TEXT | NOT NULL |
| `clients` | `email` | TEXT | UNIQUE (NULL autorisé) |
| `clients` | `phone` | TEXT | NULL |
| `clients` | `address` | TEXT | NULL |
| `clients` | `created_at` | TEXT | NULL (géré par l'application) |
| `clients` | `updated_at` | TEXT | NULL (géré par l'application) |
| `clients` | `deleted_at` | TEXT | NULL (suppression logique) |
| `categories` | `id` | INTEGER | PK, AUTOINCREMENT |
| `categories` | `name` | TEXT | NOT NULL, UNIQUE |
| `categories` | `description` | TEXT | NULL |
| `categories` | `created_at` | TEXT | NULL (géré par l'application) |
| `categories` | `updated_at` | TEXT | NULL (géré par l'application) |
| `categories` | `deleted_at` | TEXT | NULL (suppression logique) |
| `products` | `id` | INTEGER | PK, AUTOINCREMENT |
| `products` | `category_id` | INTEGER | NOT NULL, FK → `categories(id)`, NO ACTION |
| `products` | `name` | TEXT | NOT NULL |
| `products` | `description` | TEXT | NULL |
| `products` | `price` | NUMERIC | NOT NULL |
| `products` | `stock` | INTEGER | NOT NULL, DEFAULT 0 |
| `products` | `created_at` | TEXT | NULL (géré par l'application) |
| `products` | `updated_at` | TEXT | NULL (géré par l'application) |
| `products` | `deleted_at` | TEXT | NULL (suppression logique) |
| `orders` | `id` | INTEGER | PK, AUTOINCREMENT |
| `orders` | `client_id` | INTEGER | NOT NULL, FK → `clients(id)`, NO ACTION |
| `orders` | `user_id` | INTEGER | NOT NULL, FK → `users(id)`, NO ACTION |
| `orders` | `status` | TEXT | NOT NULL, DEFAULT `'draft'` |
| `orders` | `total` | NUMERIC | NOT NULL, DEFAULT 0 |
| `orders` | `ordered_at` | TEXT | NOT NULL, DEFAULT `(datetime('now'))` |
| `orders` | `created_at` | TEXT | NULL (géré par l'application) |
| `orders` | `updated_at` | TEXT | NULL (géré par l'application) |
| `orders` | `deleted_at` | TEXT | NULL (suppression logique) |
| `order_lines` | `id` | INTEGER | PK, AUTOINCREMENT |
| `order_lines` | `order_id` | INTEGER | NOT NULL, FK → `orders(id)`, NO ACTION |
| `order_lines` | `product_id` | INTEGER | NOT NULL, FK → `products(id)`, NO ACTION |
| `order_lines` | `quantity` | INTEGER | NOT NULL |
| `order_lines` | `unit_price` | NUMERIC | NOT NULL (prix copié par l’application) |
| `order_lines` | `line_total` | NUMERIC | NOT NULL (calculé par l’application) |
| `order_lines` | `created_at` | TEXT | NULL (géré par l'application) |
| `order_lines` | `updated_at` | TEXT | NULL (géré par l'application) |

## Journal et historique

| Table | Champs essentiels | Contraintes / index |
|---|---|---|
| `audit_logs` (`AuditLog`) | `id`, `action`, `user_id`, `entity_type`, `entity_id`, `old_value`, `new_value`, `created_at` | PK ; action contrôlée ; index date, action/date et utilisateur/date. |
| `order_status_history` | `id`, `order_id`, `old_status`, `new_status`, `user_id`, `created_at` | PK ; FK commande sans cascade ; statuts contrôlés ; index commande/date/id. |

Les identifiants utilisateurs des traces n’ont pas de clé étrangère : leur suppression ne doit pas effacer les actions passées. Les noms sont lus à l’affichage ; aucun mot de passe, jeton, e-mail ou corps de requête n’est copié. L’ancien statut est NULL pour la création d’une nouvelle commande. Aucun historique antérieur à la migration n’est inventé.

## Suppressions et données liées

La migration de vérification marque les comptes préexistants comme vérifiés pour conserver leurs accès. Les nouvelles inscriptions doivent confirmer leur adresse. Les demandes de lien sont limitées à trois par adresse sur quinze minutes glissantes, avec des quotas distincts pour la réinitialisation et la vérification. L’index `(email_hash, requested_at)` sert au comptage ; les entrées expirées sont supprimées lors des demandes suivantes.

L’archivage renseigne `deleted_at`. Les listes, recherches et sélections habituelles ignorent ces éléments ; les commandes existantes conservent les noms des clients, produits et auteurs archivés.

La page `/archives` permet aux gestionnaires et administrateurs d’archiver les clients, produits, catégories et commandes. Les utilisateurs sont gérés par l’administrateur. La suppression définitive est réservée à l’administrateur et exige un élément déjà archivé, une confirmation explicite et un POST protégé par CSRF.

| Donnée | Archivage | Suppression définitive |
|---|---|---|
| Client | Commandes conservées. | Bloquée si une commande, même archivée, le référence. |
| Produit | Lignes et prix historiques conservés. | Bloquée si une ligne de commande le référence. |
| Catégorie | Bloquée tant qu’elle contient un produit actif. | Bloquée si un produit, même archivé, la référence. |
| Utilisateur | Compte désactivé ; auteur conservé dans les commandes. Son propre compte et le dernier administrateur actif sont protégés. | Bloquée si une commande le référence. |
| Commande | Commandes validées à livrer ou annuler avant archivage ; lignes et stock conservés. | Limitée aux brouillons et commandes annulées. Ses lignes et son historique sont supprimés explicitement dans la même transaction ; la trace de purge reste dans le journal. |

Ces blocages préservent l’historique et évitent les références orphelines. Les commandes livrées restent conservées. Il n’y a aucune cascade SQL : `ArchiveManager` supprime les lignes et l’historique des statuts d’une commande autorisée avant son parent, avec annulation complète en cas d’échec. Les connexions SQLite de l’application activent systématiquement les clés étrangères.
