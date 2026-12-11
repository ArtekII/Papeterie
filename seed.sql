-- Copie du seed SQLite. Reference : migrations/20261208092845_seed_papeterie.sql.
-- Import manuel sur une base de demonstration vide uniquement ; ne pas combiner avec runway migrate.
-- SQLite seed: demo data for papeterie
INSERT INTO users (name, email, password_hash, role, created_at, updated_at) VALUES
    ('Admin', 'admin@papeterie.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin', datetime('now'), datetime('now')),
    ('Vendeur', 'user@papeterie.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'user', datetime('now'), datetime('now'));

INSERT INTO categories (name, description, created_at, updated_at) VALUES
    ('Cahiers', 'Cahiers et blocs-notes', datetime('now'), datetime('now')),
    ('Ecriture', 'Stylos et crayons', datetime('now'), datetime('now'));

INSERT INTO clients (name, email, phone, created_at, updated_at) VALUES
    ('Rakoto Andry', 'rakoto@example.com', '0340000001', datetime('now'), datetime('now'));

INSERT INTO products (category_id, name, price, stock, created_at, updated_at) VALUES
    (1, 'Cahier 100 pages', 500, 100, datetime('now'), datetime('now')),
    (2, 'Stylo bleu', 300, 200, datetime('now'), datetime('now'));

INSERT INTO orders (client_id, user_id, status, total, ordered_at, created_at, updated_at) VALUES
    (1, 2, 'validated', 800, datetime('now'), datetime('now'), datetime('now'));

INSERT INTO order_lines (order_id, product_id, quantity, unit_price, line_total, created_at, updated_at) VALUES
    (1, 1, 1, 500, 500, datetime('now'), datetime('now')),
    (1, 2, 1, 300, 300, datetime('now'), datetime('now'));

-- Demo accounts predate mandatory email verification.
UPDATE users SET email_verified_at = created_at;
