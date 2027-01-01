-- Create the password reset token table: one row per single-use reset
-- token. Storage keeps token hashes only, never plaintext tokens, so a
-- database leak does not hand out usable reset links. Epoch timestamps are
-- integers because token rows are high-frequency internals and both
-- supported drivers compare integers the same way.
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
