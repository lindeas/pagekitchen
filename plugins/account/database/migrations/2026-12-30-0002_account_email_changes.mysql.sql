-- Create the email-change token table: one row per pending address change.
-- Same storage discipline as the sibling token tables — hashes only, never
-- plaintext — with the new address in plaintext because the completion step
-- must apply it and the pending row is shown to its owner on the overview.
-- Unlike the verification table these rows carry no load-bearing history:
-- nothing infers account state from their presence, so expired rows prune.
-- The keys are inline because MySQL has no IF NOT EXISTS for CREATE INDEX,
-- so a single CREATE TABLE statement is the only cleanly retryable shape.
CREATE TABLE IF NOT EXISTS account_email_changes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    new_email VARCHAR(254) NOT NULL,
    created_at INT UNSIGNED NOT NULL,
    expires_at INT UNSIGNED NOT NULL,
    used TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY account_email_changes_token (token_hash),
    KEY account_email_changes_account (account_id),
    KEY account_email_changes_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
