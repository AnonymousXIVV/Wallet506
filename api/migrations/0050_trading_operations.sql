-- Migration 0050: exchange-style order lifecycle, risk limits, and operations.

ALTER TABLE orders ADD COLUMN expires_at TEXT;
ALTER TABLE orders ADD COLUMN cancel_reason TEXT;
ALTER TABLE orders ADD COLUMN replaced_by_order_id TEXT;
ALTER TABLE orders ADD COLUMN client_order_id TEXT;

ALTER TABLE positions ADD COLUMN leverage REAL NOT NULL DEFAULT 1;
ALTER TABLE positions ADD COLUMN margin_reserved_minor INTEGER NOT NULL DEFAULT 0;
ALTER TABLE positions ADD COLUMN liquidation_price_usd REAL;

CREATE TABLE IF NOT EXISTS order_fills (
    id TEXT PRIMARY KEY,
    order_id TEXT NOT NULL,
    user_id TEXT NOT NULL,
    quantity_minor INTEGER NOT NULL,
    fill_price_usd REAL NOT NULL,
    fee_minor INTEGER NOT NULL DEFAULT 0,
    trade_id TEXT,
    created_at TEXT NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_order_fills_order ON order_fills(order_id, created_at);

CREATE TABLE IF NOT EXISTS trading_idempotency (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL,
    request_key TEXT NOT NULL,
    request_hash TEXT NOT NULL,
    response_json TEXT NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE(user_id, request_key),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS trading_limits (
    id TEXT PRIMARY KEY,
    user_id TEXT,
    asset TEXT,
    max_order_value_minor INTEGER,
    max_open_positions INTEGER,
    max_exposure_usd REAL,
    max_leverage REAL NOT NULL DEFAULT 1,
    trading_enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_trading_limits_scope
    ON trading_limits(COALESCE(user_id, ''), COALESCE(asset, ''));

CREATE TABLE IF NOT EXISTS reconciliation_runs (
    id TEXT PRIMARY KEY,
    status TEXT NOT NULL,
    checked_users INTEGER NOT NULL DEFAULT 0,
    mismatches INTEGER NOT NULL DEFAULT 0,
    details_json TEXT,
    started_at TEXT NOT NULL,
    finished_at TEXT
);

CREATE INDEX IF NOT EXISTS idx_orders_worker
    ON orders(status, order_type, time_in_force, expires_at, updated_at);
CREATE INDEX IF NOT EXISTS idx_positions_worker
    ON positions(status, stop_loss_price_usd, take_profit_price_usd, updated_at);

INSERT INTO schema_migrations (version, applied_at)
VALUES (50, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));