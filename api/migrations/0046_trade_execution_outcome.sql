-- Migration 0046: Store the simulated execution outcome used by training trades.
-- The live quote remains the source rate; pnl_bps records the applied fill
-- adjustment so the resulting balance change is auditable.

ALTER TABLE trades ADD COLUMN execution_result TEXT NOT NULL DEFAULT 'market';
ALTER TABLE trades ADD COLUMN pnl_bps INTEGER NOT NULL DEFAULT 0;

INSERT INTO schema_migrations (version, applied_at)
VALUES (46, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));