-- Migration 0051: reject duplicate client order submissions atomically.

CREATE UNIQUE INDEX IF NOT EXISTS idx_orders_client_order_id
    ON orders(user_id, client_order_id)
    WHERE client_order_id IS NOT NULL AND client_order_id <> '';

INSERT INTO schema_migrations (version, applied_at)
VALUES (51, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));