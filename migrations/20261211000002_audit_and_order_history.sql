CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    action TEXT NOT NULL CHECK (action IN ('login_failed', 'soft_delete', 'permanent_delete', 'role_changed')),
    user_id INTEGER,
    entity_type TEXT NOT NULL,
    entity_id INTEGER,
    old_value TEXT,
    new_value TEXT,
    created_at TEXT NOT NULL
);
CREATE INDEX idx_audit_date ON audit_logs(created_at, id);
CREATE INDEX idx_audit_action_date ON audit_logs(action, created_at);
CREATE INDEX idx_audit_user_date ON audit_logs(user_id, created_at);

CREATE TABLE order_status_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id INTEGER NOT NULL,
    old_status TEXT CHECK (old_status IS NULL OR old_status IN ('draft', 'validated', 'delivered', 'cancelled')),
    new_status TEXT NOT NULL CHECK (new_status IN ('draft', 'validated', 'delivered', 'cancelled')),
    user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id)
);
CREATE INDEX idx_order_history_date ON order_status_history(order_id, created_at, id);
