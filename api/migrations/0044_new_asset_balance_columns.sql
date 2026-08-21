-- Migration 0044: Add balance columns for SOL, BNB, DOGE, TRX, USDC, BCH, LINK
--
-- Extends the balances table so these assets have tracked balance columns
-- matching the same minor-unit scheme used by BTC/ETH/USDT/USD/CARD.
--
-- Minor-unit scales:
--   SOL  → lamports     (1 SOL  = 1e9  lamports)
--   BNB  → sat-equiv    (1 BNB  = 1e8  units)
--   DOGE → koinu        (1 DOGE = 1e8  koinu)
--   TRX  → sun          (1 TRX  = 1e6  sun)
--   USDC → micro        (1 USDC = 1e6  units)
--   BCH  → sat-equiv    (1 BCH  = 1e8  units)
--   LINK → gwei-equiv   (1 LINK = 1e9  units)

ALTER TABLE balances ADD COLUMN sol_lamport INTEGER NOT NULL DEFAULT 0;
ALTER TABLE balances ADD COLUMN bnb_sat     INTEGER NOT NULL DEFAULT 0;
ALTER TABLE balances ADD COLUMN doge_sat    INTEGER NOT NULL DEFAULT 0;
ALTER TABLE balances ADD COLUMN trx_sun     INTEGER NOT NULL DEFAULT 0;
ALTER TABLE balances ADD COLUMN usdc_minor  INTEGER NOT NULL DEFAULT 0;
ALTER TABLE balances ADD COLUMN bch_sat     INTEGER NOT NULL DEFAULT 0;
ALTER TABLE balances ADD COLUMN link_gwei   INTEGER NOT NULL DEFAULT 0;

INSERT INTO schema_migrations (version, applied_at)
VALUES (44, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));
