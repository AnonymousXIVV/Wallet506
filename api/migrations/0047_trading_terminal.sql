-- Migration 0047: Persistent terminal positions and orders.

CREATE TABLE IF NOT EXISTS positions (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL,
    symbol TEXT NOT NULL,
    asset TEXT NOT NULL,
    side TEXT NOT NULL DEFAULT 'Long',
    quantity_minor INTEGER NOT NULL,
    entry_price_usd REAL NOT NULL,
    current_price_usd REAL NOT NULL,
    realized_pnl_minor INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'Open',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_positions_user_status
    ON positions(user_id, status, updated_at DESC);

CREATE TABLE IF NOT EXISTS orders (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL,
    symbol TEXT NOT NULL,
    asset TEXT NOT NULL,
    side TEXT NOT NULL,
    order_type TEXT NOT NULL DEFAULT 'Limit',
    quantity_minor INTEGER NOT NULL,
    limit_price_usd REAL,
    filled_quantity_minor INTEGER NOT NULL DEFAULT 0,
    avg_fill_price_usd REAL,
    status TEXT NOT NULL DEFAULT 'Open',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_orders_user_status
    ON orders(user_id, status, created_at DESC);

INSERT INTO schema_migrations (version, applied_at)
VALUES (47, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));