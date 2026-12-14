-- Rebuild the SQLite CHECK constraint without discarding the audit trail.
CREATE TABLE audit_logs_with_restore (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    action TEXT NOT NULL CHECK (action IN ('login_failed', 'soft_delete', 'permanent_delete', 'role_changed', 'restore')),
    user_id INTEGER,
    entity_type TEXT NOT NULL,
    entity_id INTEGER,
    old_value TEXT,
    new_value TEXT,
    created_at TEXT NOT NULL
);
INSERT INTO audit_logs_with_restore (id, action, user_id, entity_type, entity_id, old_value, new_value, created_at)
SELECT id, action, user_id, entity_type, entity_id, old_value, new_value, created_at FROM audit_logs;
-- Preserve the high-water mark even if the highest audit id was deleted.
UPDATE sqlite_sequence SET seq = MAX(seq, COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'audit_logs'), 0))
WHERE name = 'audit_logs_with_restore';
INSERT INTO sqlite_sequence (name, seq)
SELECT 'audit_logs_with_restore', COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'audit_logs'), 0)
WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = 'audit_logs_with_restore');
DROP TABLE audit_logs;
ALTER TABLE audit_logs_with_restore RENAME TO audit_logs;
CREATE INDEX idx_audit_date ON audit_logs(created_at, id);
CREATE INDEX idx_audit_action_date ON audit_logs(action, created_at);
CREATE INDEX idx_audit_user_date ON audit_logs(user_id, created_at);
