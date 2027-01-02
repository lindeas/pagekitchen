-- Canonical account plugin schema shape: single-use tokens for the public
-- self-service flows. Both tables keep token hashes only, never plaintext
-- tokens, so a database leak does not hand out usable links. Epoch
-- timestamps are integers because token rows are high-frequency internals
-- and both supported drivers compare integers the same way.
CREATE TABLE IF NOT EXISTS account_email_verifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL,
    token_hash CHAR(64) NOT NULL,
    email VARCHAR(254) NOT NULL,
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    used INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS account_email_verifications_token ON account_email_verifications (token_hash);
CREATE INDEX IF NOT EXISTS account_email_verifications_account ON account_email_verifications (account_id);
CREATE INDEX IF NOT EXISTS account_email_verifications_expires ON account_email_verifications (expires_at);
CREATE TABLE IF NOT EXISTS account_password_resets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL,
    token_hash CHAR(64) NOT NULL,
    email VARCHAR(254) NOT NULL,
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    used INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS account_password_resets_token ON account_password_resets (token_hash);
CREATE INDEX IF NOT EXISTS account_password_resets_account ON account_password_resets (account_id);
CREATE INDEX IF NOT EXISTS account_password_resets_expires ON account_password_resets (expires_at);
CREATE TABLE IF NOT EXISTS account_email_changes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL,
    token_hash CHAR(64) NOT NULL,
    new_email VARCHAR(254) NOT NULL,
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    used INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS account_email_changes_token ON account_email_changes (token_hash);
CREATE INDEX IF NOT EXISTS account_email_changes_account ON account_email_changes (account_id);
CREATE INDEX IF NOT EXISTS account_email_changes_expires ON account_email_changes (expires_at);
CREATE TABLE IF NOT EXISTS account_lifecycle_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL,
    action VARCHAR(16) NOT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS account_lifecycle_events_account ON account_lifecycle_events (account_id);
