-- Create the email verification token table: one row per single-use
-- registration verification token. Storage keeps token hashes only, never
-- plaintext tokens, so a database leak does not hand out usable verification
-- links. Epoch timestamps are integers because token rows are high-frequency
-- internals and both supported drivers compare integers the same way.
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
