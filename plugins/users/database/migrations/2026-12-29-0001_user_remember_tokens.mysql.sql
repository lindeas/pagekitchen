-- Create the remember-me token table: one row per rotating selector/validator
-- chain. Storage keeps validator hashes only, never plaintext tokens. Epoch
-- timestamps are integers because chain rows are high-frequency internals and
-- both supported drivers compare integers the same way; the account-facing
-- users table keeps its DATETIME strings. Keys are inline because MySQL has
-- no IF NOT EXISTS for CREATE INDEX.
CREATE TABLE IF NOT EXISTS user_remember_tokens (
    selector VARCHAR(24) NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    validator_hash CHAR(64) NOT NULL,
    previous_validator_hash CHAR(64) NOT NULL DEFAULT '',
    rotated_at INT UNSIGNED NOT NULL,
    fingerprint CHAR(32) NOT NULL,
    created_at INT UNSIGNED NOT NULL,
    expires_at INT UNSIGNED NOT NULL,
    last_used_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (selector),
    KEY user_remember_tokens_account (account_id),
    KEY user_remember_tokens_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
