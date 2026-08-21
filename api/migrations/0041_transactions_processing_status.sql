-- Migration 0041: Add 'Processing' to transactions.status CHECK constraint
--
-- Migration 0037 added a 'Processing' status to the withdrawals table so that
-- admins can mark a withdrawal as in-flight. The linked transactions table still
-- enforced CHECK (status IN ('Pending','Completed','Failed','Reversed')), meaning
-- any attempt to set a transaction to 'Processing' would violate the constraint.
--
-- SQLite does not support ALTER CONSTRAINT, so we recreate the table.
-- PRAGMA foreign_keys is turned off for the duration and restored after.
-- All existing rows, indexes, and FK references are preserved.

PRAGMA foreign_keys = OFF;

CREATE TABLE transactions_new (
  id            TEXT PRIMARY KEY,
  user_id       TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  type          TEXT NOT NULL,
  asset         TEXT NOT NULL,
  amount_minor  INTEGER NOT NULL,
  fee_minor     INTEGER NOT NULL DEFAULT 0,
  description   TEXT,
  status        TEXT NOT NULL DEFAULT 'Completed'
                CHECK (status IN ('Pending','Completed','Failed','Reversed','Processing')),
  created_by    TEXT REFERENCES admins(id),
  created_at    TEXT NOT NULL,
  hidden        INTEGER NOT NULL DEFAULT 0,
  display_order INTEGER
);

INSERT INTO transactions_new
  SELECT id, user_id, type, asset, amount_minor, fee_minor,
         description, status, created_by, created_at, hidden, display_order
    FROM transactions;

DROP TABLE transactions;
ALTER TABLE transactions_new RENAME TO transactions;

CREATE INDEX IF NOT EXISTS idx_tx_user_time ON transactions(user_id, created_at DESC);

PRAGMA foreign_keys = ON;

INSERT INTO schema_migrations (version, applied_at)
VALUES (41, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));
