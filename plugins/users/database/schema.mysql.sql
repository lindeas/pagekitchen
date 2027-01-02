-- Canonical users table shape: mutable database-backed accounts. The keys are
-- inline because MySQL has no IF NOT EXISTS for CREATE INDEX, so a single
-- CREATE TABLE statement is the only cleanly retryable shape there. TEXT
-- columns carry no literal default because older MySQL and MariaDB versions
-- reject one; the store writes roles explicitly on every insert.
CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(64) NOT NULL,
    email VARCHAR(254) NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(190) NOT NULL DEFAULT '',
    roles TEXT NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    security_epoch INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY users_username_unique (username),
    UNIQUE KEY users_email_unique (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Canonical remember-me token table shape: one row per rotating remember-me chain.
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
