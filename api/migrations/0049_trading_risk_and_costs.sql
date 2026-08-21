-- Migration 0049: Risk controls, partial settlement metadata, and trading costs.

ALTER TABLE positions ADD COLUMN initial_quantity_minor INTEGER;
ALTER TABLE positions ADD COLUMN stop_loss_price_usd REAL;
ALTER TABLE positions ADD COLUMN take_profit_price_usd REAL;
ALTER TABLE positions ADD COLUMN closed_at TEXT;

ALTER TABLE trades ADD COLUMN fee_minor INTEGER NOT NULL DEFAULT 0;
ALTER TABLE trades ADD COLUMN slippage_bps INTEGER NOT NULL DEFAULT 0;
ALTER TABLE trades ADD COLUMN realized_pnl_minor INTEGER;

ALTER TABLE orders ADD COLUMN fee_minor INTEGER NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN time_in_force TEXT NOT NULL DEFAULT 'GTC';

UPDATE positions
   SET initial_quantity_minor = quantity_minor
 WHERE initial_quantity_minor IS NULL;

INSERT INTO schema_migrations (version, applied_at)
VALUES (49, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));