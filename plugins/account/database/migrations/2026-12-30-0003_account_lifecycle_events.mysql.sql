-- Create the lifecycle event table: one row per deactivation or reactivation.
-- The rows are both the audit trail and the cooldown input — the progressive
-- deactivation delay derives the account's recent cycle count from them, so
-- they are never pruned while the account exists. The address is operational
-- audit data for abuse investigation; both it and the rows themselves are
-- erased when the account is deleted, because a deleted account has no
-- lifecycle left to audit. The key is inline because MySQL has no IF NOT
-- EXISTS for CREATE INDEX.
CREATE TABLE IF NOT EXISTS account_lifecycle_events (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL,
    action VARCHAR(16) NOT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    created_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY account_lifecycle_events_account (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
