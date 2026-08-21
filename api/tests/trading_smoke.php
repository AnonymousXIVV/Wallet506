<?php
declare(strict_types=1);

/**
 * Lightweight executable regression suite.
 *
 * Run against an isolated database copy:
 *   cp api/storage/app.db /tmp/chainiq-test.db
 *   CIQ_DB_PATH=/tmp/chainiq-test.db php api/tests/trading_smoke.php
 */

require dirname(__DIR__) . '/src/Bootstrap.php';
\CIQ\Migrate::run();
$pdo = \CIQ\Db::pdo();
$required = [
    'orders' => ['status', 'filled_quantity_minor', 'avg_fill_price_usd', 'time_in_force', 'expires_at', 'client_order_id', 'leverage'],
    'positions' => ['stop_loss_price_usd', 'take_profit_price_usd', 'leverage', 'liquidation_price_usd'],
    'order_fills' => ['order_id', 'quantity_minor', 'fill_price_usd'],
    'trading_limits' => ['user_id', 'asset', 'max_leverage', 'trading_enabled'],
];
$failures = [];
foreach ($required as $table => $columns) {
    $found = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
    if (!$found) $failures[] = "$table table is missing";
    foreach ($columns as $column) {
        if (!in_array($column, $found, true)) $failures[] = "$table.$column is missing";
    }
}
$negative = (int)$pdo->query(
    "SELECT COUNT(*) FROM balances
      WHERE fiat_minor < 0 OR btc_sat < 0 OR eth_wei_e9 < 0 OR usdt_minor < 0
         OR sol_lamport < 0 OR bnb_sat < 0 OR doge_sat < 0 OR trx_sun < 0
         OR usdc_minor < 0 OR bch_sat < 0 OR link_gwei < 0"
)->fetchColumn();
if ($negative > 0) $failures[] = "$negative balance rows are negative";
if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo json_encode(['ok'=>true,'schema_version'=>\CIQ\Db::schemaVersion(),'checks'=>count($required)], JSON_UNESCAPED_SLASHES) . PHP_EOL;