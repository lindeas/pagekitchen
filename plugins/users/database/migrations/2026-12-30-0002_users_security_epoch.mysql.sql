-- Add the monotonic security epoch to the users table. Security-relevant
-- mutations — password, activation, roles — increment it, and the
-- authentication fingerprint mixes it in, so a mutation that exactly
-- reverts an earlier one can never resurrect the old fingerprint. Without
-- it, deactivate-then-reactivate restores the pre-deactivation fingerprint
-- and every session or remember chain that never validated during the
-- inactive window silently comes back to life.
ALTER TABLE users ADD COLUMN security_epoch INT UNSIGNED NOT NULL DEFAULT 0;
