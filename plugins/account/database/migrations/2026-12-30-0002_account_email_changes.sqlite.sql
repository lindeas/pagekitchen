-- Create the email-change token table: one row per pending address change.
-- Same storage discipline as the sibling token tables — hashes only, never
-- plaintext — with the new address in plaintext because the completion step
-- must apply it and the pending row is shown to its owner on the overview.
-- Unlike the verification table these rows carry no load-bearing history:
-- nothing infers account state from their presence, so expired rows prune.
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
