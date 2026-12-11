Schéma des migrations SQLite actuelles, y compris `20261211000000_add_password_reset_columns.sql`. Les validations de formulaire sont assurées par l’application ; elles ne sont pas des contraintes `CHECK` dans ces migrations.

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

## Suppressions et données liées

L’archivage renseigne `deleted_at`. Les listes, recherches et sélections habituelles ignorent ces éléments ; les commandes existantes conservent les noms des clients, produits et auteurs archivés.

La page `/archives` permet aux gestionnaires et administrateurs d’archiver les clients, produits, catégories et commandes. Les utilisateurs sont gérés par l’administrateur. La suppression définitive est réservée à l’administrateur et exige un élément déjà archivé, une confirmation explicite et un POST protégé par CSRF.

| Donnée | Archivage | Suppression définitive |
|---|---|---|
| Client | Commandes conservées. | Bloquée si une commande, même archivée, le référence. |
| Produit | Lignes et prix historiques conservés. | Bloquée si une ligne de commande le référence. |
| Catégorie | Bloquée tant qu’elle contient un produit actif. | Bloquée si un produit, même archivé, la référence. |
| Utilisateur | Compte désactivé ; auteur conservé dans les commandes. Son propre compte et le dernier administrateur actif sont protégés. | Bloquée si une commande le référence. |
| Commande | Commandes validées à livrer ou annuler avant archivage ; lignes et stock conservés. | Limitée aux brouillons et commandes annulées. Ses lignes sont supprimées explicitement dans la même transaction. |

Ces blocages préservent l’historique et évitent les références orphelines. Les commandes livrées restent conservées. Il n’y a aucune cascade SQL : `ArchiveManager` supprime les lignes d’une commande autorisée avant son parent, avec annulation complète en cas d’échec. Les connexions SQLite de l’application activent systématiquement les clés étrangères.
