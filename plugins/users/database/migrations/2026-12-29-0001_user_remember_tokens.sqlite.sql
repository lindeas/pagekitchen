-- Create the remember-me token table: one row per rotating selector/validator
-- chain. Storage keeps validator hashes only, never plaintext tokens. Epoch
-- timestamps are integers because chain rows are high-frequency internals and
-- both supported drivers compare integers the same way; the account-facing
-- users table keeps its DATETIME strings. SELECTOR is the primary key because
-- it is the random lookup key the cookie carries.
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
