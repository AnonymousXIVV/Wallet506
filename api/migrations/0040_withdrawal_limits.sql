-- Per-client withdrawal limits.
-- Admin sets optional daily / monthly caps in minor units per asset per user.
-- If no row exists for a user+asset pair the client has no limit.
-- Either cap column may be NULL independently (e.g. daily cap but no monthly cap).

CREATE TABLE IF NOT EXISTS withdrawal_limits (
    user_id       TEXT    NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    asset         TEXT    NOT NULL CHECK(asset IN ('USD','BTC','ETH','USDT','CARD')),
    daily_minor   INTEGER DEFAULT NULL,    -- NULL = no daily cap
    monthly_minor INTEGER DEFAULT NULL,   -- NULL = no monthly cap
    updated_at    TEXT    NOT NULL,
    updated_by    TEXT    REFERENCES admins(id) ON DELETE SET NULL,
    PRIMARY KEY (user_id, asset)
);

CREATE INDEX IF NOT EXISTS idx_wl_user ON withdrawal_limits(user_id);
