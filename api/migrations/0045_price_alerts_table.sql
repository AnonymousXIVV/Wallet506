-- Migration 0045: Dedicated price_alerts table
--
-- Stores client-defined target-price alert rules:
--   "Notify me when SOL goes above $250" or "when BTC drops below $80,000"
--
-- Supported assets: BTC, ETH, USDT, SOL, BNB, DOGE, TRX, USDC, BCH, LINK
-- Conditions: 'above' | 'below'
--
-- An alert fires once (triggered_at records when) and then remains in the
-- table so the client can see their history. Pending alerts have triggered_at = NULL.

CREATE TABLE price_alerts (
    id           TEXT    NOT NULL PRIMARY KEY,
    user_id      TEXT    NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    asset        TEXT    NOT NULL,
    condition    TEXT    NOT NULL CHECK(condition IN ('above','below')),
    target_usd   REAL    NOT NULL CHECK(target_usd > 0),
    note         TEXT    DEFAULT NULL,
    triggered_at TEXT    DEFAULT NULL,
    created_at   TEXT    NOT NULL
);

CREATE INDEX price_alerts_user_pending_idx
    ON price_alerts (user_id, triggered_at);

INSERT INTO schema_migrations (version, applied_at)
VALUES (45, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));
