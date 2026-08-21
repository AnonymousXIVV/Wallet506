# ChainIQ on Replit

## Run the application

The web app and API use the existing PHP front controller:

```bash
PHP_CLI_SERVER_WORKERS=10 php -c api/php.ini -S 0.0.0.0:5000 router.php
```

The Replit workflow named **Start application** runs this command and serves the
static ChainIQ client plus `/api/*` routes on port 5000.

## Trading worker

The simulated exchange worker runs independently of a client session:

```bash
php api/src/Jobs/trading_worker.php --loop
```

The **Trading worker** workflow starts it automatically. It evaluates open
limit orders, scheduled expirations, stop-loss/take-profit triggers, and emits
client notifications. `CIQ_WORKER_INTERVAL` controls the polling interval in
seconds (default 15). `CIQ_FILL_RATIO` can be used in a test environment to
simulate partial fills (default `1`).

## Trading API additions

- `GET /api/client/trading-statement` — equity, realized/unrealized P&L, fees,
  win rate, and exposure by asset; accepts optional `from` and `to` ISO dates.
- `GET /api/client/trading-statement.csv` — downloads the client’s trade
  statement as CSV.
- `PATCH /api/client/orders/{id}` — cancel/replace an open limit order while
  preserving the original history.
- `POST /api/admin/reconciliation/run` — administrator balance/ledger check.
- `GET|PUT /api/admin/trading-limits?user_id=...&asset=...` — inspect or set
  account/asset trading limits, maximum leverage, exposure, and enablement.
- `POST /api/client/orders` accepts `client_order_id`, `time_in_force`, and
  `expires_at`; duplicate client IDs are rejected atomically.

Schema migrations are applied automatically on API boot. To apply them
explicitly, run `php api/migrate.php`.