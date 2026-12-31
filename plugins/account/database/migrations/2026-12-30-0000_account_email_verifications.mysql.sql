-- Create the email verification token table: one row per single-use
-- registration verification token. Storage keeps token hashes only, never
-- plaintext tokens, so a database leak does not hand out usable verification
-- links. The keys are inline because MySQL has no IF NOT EXISTS for CREATE
-- INDEX, so a single CREATE TABLE statement is the only cleanly retryable
-- shape there.
CREATE TABLE IF NOT EXISTS account_email_verifications (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    email VARCHAR(254) NOT NULL,
    created_at INT UNSIGNED NOT NULL,
    expires_at INT UNSIGNED NOT NULL,
    used TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY account_email_verifications_token (token_hash),
    KEY account_email_verifications_account (account_id),
    KEY account_email_verifications_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
