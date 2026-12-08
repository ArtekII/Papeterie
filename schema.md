| Entité | Attribut | Type SQLite | Contraintes |
|---|---|---|---|
| `users` | `id` | INTEGER | PK, AUTOINCREMENT |
| `users` | `name` | TEXT | NOT NULL |
| `users` | `email` | TEXT | NOT NULL, UNIQUE, CHECK(`email`) |
| `users` | `password_hash` | TEXT | NOT NULL |
| `users` | `role` | TEXT | NOT NULL, DEFAULT `'user'`, CHECK(`role` IN ('user','manager','admin')) |
| `users` | `created_at` | TEXT | NULL (géré par l'application) |
| `users` | `updated_at` | TEXT | NULL (géré par l'application) |
| `users` | `deleted_at` | TEXT | NULL (suppression logique) |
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
| `products` | `category_id` | INTEGER | NOT NULL, FK → `categories(id)` ON UPDATE CASCADE ON DELETE RESTRICT |
| `products` | `name` | TEXT | NOT NULL |
| `products` | `description` | TEXT | NULL |
| `products` | `price` | NUMERIC | NOT NULL, CHECK(`price` >= 0) |
| `products` | `stock` | INTEGER | NOT NULL, DEFAULT 0, CHECK(`stock` >= 0) |
| `products` | `created_at` | TEXT | NULL (géré par l'application) |
| `products` | `updated_at` | TEXT | NULL (géré par l'application) |
| `products` | `deleted_at` | TEXT | NULL (suppression logique) |
| `products` | *(index)* | — | INDEX(`category_id`) |
| `orders` | `id` | INTEGER | PK, AUTOINCREMENT |
| `orders` | `client_id` | INTEGER | NOT NULL, FK → `clients(id)` ON DELETE RESTRICT |
| `orders` | `user_id` | INTEGER | NOT NULL, FK → `users(id)` ON DELETE RESTRICT |
| `orders` | `status` | TEXT | NOT NULL, DEFAULT `'draft'`, CHECK(`status` IN ('draft','validated','delivered','cancelled')) |
| `orders` | `total` | NUMERIC | NOT NULL, DEFAULT 0, CHECK(`total` >= 0) |
| `orders` | `ordered_at` | TEXT | NOT NULL, DEFAULT `(datetime('now'))` |
| `orders` | `created_at` | TEXT | NULL (géré par l'application) |
| `orders` | `updated_at` | TEXT | NULL (géré par l'application) |
| `orders` | `deleted_at` | TEXT | NULL (suppression logique) |
| `orders` | *(index)* | — | INDEX(`client_id`), INDEX(`user_id`), INDEX(`status`, `ordered_at`) |
| `order_lines` | `id` | INTEGER | PK, AUTOINCREMENT |
| `order_lines` | `order_id` | INTEGER | NOT NULL, FK → `orders(id)` ON DELETE CASCADE |
| `order_lines` | `product_id` | INTEGER | NOT NULL, FK → `products(id)` ON DELETE RESTRICT |
| `order_lines` | `quantity` | INTEGER | NOT NULL, CHECK(`quantity` > 0) |
| `order_lines` | `unit_price` | NUMERIC | NOT NULL, CHECK(`unit_price` >= 0) (prix copié à la commande) |
| `order_lines` | `line_total` | NUMERIC | NOT NULL, CHECK(`line_total` >= 0) (= `quantity` * `unit_price`) |
| `order_lines` | `created_at` | TEXT | NULL (géré par l'application) |
| `order_lines` | `updated_at` | TEXT | NULL (géré par l'application) |
