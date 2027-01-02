-- Create the lifecycle event table: one row per deactivation or reactivation.
-- The rows are both the audit trail and the cooldown input — the progressive
-- deactivation delay derives the account's recent cycle count from them, so
-- they are never pruned while the account exists. The address is operational
-- audit data for abuse investigation; both it and the rows themselves are
-- erased when the account is deleted, because a deleted account has no
-- lifecycle left to audit.
CREATE TABLE IF NOT EXISTS account_lifecycle_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL,
    action VARCHAR(16) NOT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS account_lifecycle_events_account ON account_lifecycle_events (account_id);
