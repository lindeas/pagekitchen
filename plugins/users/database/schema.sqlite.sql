-- Canonical users table shape: mutable database-backed accounts. Usernames are
-- stored lowercase because account lookup is case-insensitive by contract;
-- roles is a JSON array in TEXT because both supported drivers read it the
-- same way and the list is always small.
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username VARCHAR(64) NOT NULL,
    email VARCHAR(254) NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(190) NOT NULL DEFAULT '',
    roles TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    security_epoch INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS users_username_unique ON users (username);
CREATE UNIQUE INDEX IF NOT EXISTS users_email_unique ON users (email);
-- Canonical remember-me token table shape: one row per rotating remember-me chain.
CREATE TABLE IF NOT EXISTS user_remember_tokens (
    selector VARCHAR(24) NOT NULL,
    account_id INTEGER NOT NULL,
    validator_hash CHAR(64) NOT NULL,
    previous_validator_hash CHAR(64) NOT NULL DEFAULT '',
    rotated_at INTEGER NOT NULL,
    fingerprint CHAR(32) NOT NULL,
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    last_used_at INTEGER NOT NULL,
    PRIMARY KEY (selector)
);
CREATE INDEX IF NOT EXISTS user_remember_tokens_account ON user_remember_tokens (account_id);
CREATE INDEX IF NOT EXISTS user_remember_tokens_expires ON user_remember_tokens (expires_at);
