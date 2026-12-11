ALTER TABLE users ADD COLUMN email_verified_at TEXT;
ALTER TABLE users ADD COLUMN pending_email TEXT;
ALTER TABLE users ADD COLUMN email_verification_token TEXT;
ALTER TABLE users ADD COLUMN email_verification_expires_at TEXT;

-- Preserve access for accounts created before email verification existed.
UPDATE users SET email_verified_at = COALESCE(created_at, CURRENT_TIMESTAMP);

CREATE UNIQUE INDEX idx_users_email_verification_token ON users(email_verification_token);

CREATE TABLE password_reset_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email_hash TEXT NOT NULL,
    requested_at INTEGER NOT NULL
);
CREATE INDEX idx_reset_requests_email_date ON password_reset_requests(email_hash, requested_at);
