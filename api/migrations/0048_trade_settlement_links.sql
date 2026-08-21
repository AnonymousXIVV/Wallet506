-- Migration 0048: Link opening/closing trades and filled orders to positions.

ALTER TABLE trades ADD COLUMN trade_kind TEXT NOT NULL DEFAULT 'open';
ALTER TABLE trades ADD COLUMN position_id TEXT;

ALTER TABLE orders ADD COLUMN position_id TEXT;
ALTER TABLE orders ADD COLUMN fill_trade_id TEXT;

CREATE INDEX IF NOT EXISTS idx_trades_position ON trades(position_id, created_at DESC);

INSERT INTO schema_migrations (version, applied_at)
VALUES (48, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));