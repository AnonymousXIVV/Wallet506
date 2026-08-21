<?php
declare(strict_types=1);

/**
 * GET /api/client/trading-terminal
 * Returns the data backing the terminal's Positions, Orders, History,
 * Transactions, and Assets tabs.
 */

use CIQ\Db;
use CIQ\Lib\Pricing;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$pdo = Db::pdo();
$uid = $user['id'];

$positionsStmt = $pdo->prepare(
    'SELECT id, symbol, asset, side, quantity_minor, initial_quantity_minor,
            entry_price_usd, current_price_usd, realized_pnl_minor,
             stop_loss_price_usd, take_profit_price_usd, leverage, margin_reserved_minor,
             liquidation_price_usd, status, created_at, updated_at
       FROM positions WHERE user_id = :uid ORDER BY updated_at DESC'
);
$positionsStmt->execute([':uid' => $uid]);
$positions = [];
foreach ($positionsStmt->fetchAll() as $position) {
    try {
        $live = Pricing::usdPrice((string)$position['asset']);
        $position['current_price_usd'] = $live;
    } catch (\Throwable) {
        $live = (float)$position['current_price_usd'];
    }
    $qty = (int)$position['quantity_minor'];
    $scale = 10 ** Pricing::decimals((string)$position['asset']);
    $direction = strtolower((string)$position['side']) === 'short' ? -1 : 1;
    $position['quantity_minor'] = $qty;
    $position['unrealized_pnl_usd'] = (($live - (float)$position['entry_price_usd'])
        * ($qty / $scale) * $direction);
    $positions[] = $position;
}

$ordersStmt = $pdo->prepare(
    'SELECT id, symbol, asset, side, order_type, quantity_minor, limit_price_usd,
            filled_quantity_minor, avg_fill_price_usd, status, position_id,
              fill_trade_id, fee_minor, time_in_force, expires_at, cancel_reason,
              leverage, margin_required_minor,
             replaced_by_order_id, client_order_id, created_at, updated_at
       FROM orders WHERE user_id = :uid ORDER BY created_at DESC'
);
$ordersStmt->execute([':uid' => $uid]);

$tradesStmt = $pdo->prepare(
        'SELECT id, from_asset, from_amount_minor, to_asset, to_amount_minor, rate,
             from_price_usd, to_price_usd, execution_result, pnl_bps,
             fee_minor, slippage_bps, realized_pnl_minor,
            debit_tx_id, credit_tx_id, trade_kind, position_id, created_at
       FROM trades WHERE user_id = :uid ORDER BY created_at DESC LIMIT 200'
);
$tradesStmt->execute([':uid' => $uid]);

$txStmt = $pdo->prepare(
    'SELECT id, type, asset, amount_minor, description, status, created_at
       FROM transactions WHERE user_id = :uid ORDER BY created_at DESC LIMIT 200'
);
$txStmt->execute([':uid' => $uid]);

$balStmt = $pdo->prepare(
    'SELECT fiat_minor, fiat_currency, btc_sat, eth_wei_e9, usdt_minor, card_minor,
            sol_lamport, bnb_sat, doge_sat, trx_sun, usdc_minor, bch_sat, link_gwei
       FROM balances WHERE user_id = :uid'
);
$balStmt->execute([':uid' => $uid]);
$summaryStmt = $pdo->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN status = 'Open' THEN 1 ELSE 0 END), 0) AS open_positions,
        COALESCE(SUM(CASE WHEN status = 'Open'
            THEN quantity_minor * current_price_usd / (CASE asset
                WHEN 'BTC' THEN 100000000.0 WHEN 'ETH' THEN 1000000000.0
                WHEN 'USDT' THEN 100.0 ELSE 1.0 END) ELSE 0 END), 0) AS open_exposure_usd,
        COALESCE(SUM(realized_pnl_minor), 0) AS realized_pnl_minor
       FROM positions WHERE user_id = :uid"
);
$summaryStmt->execute([':uid' => $uid]);
$summary = $summaryStmt->fetch() ?: [];
$tradeSummaryStmt = $pdo->prepare(
    'SELECT COUNT(*) AS trade_count, COALESCE(SUM(fee_minor), 0) AS fees_minor
       FROM trades WHERE user_id = :uid'
);
$tradeSummaryStmt->execute([':uid' => $uid]);
$tradeSummary = $tradeSummaryStmt->fetch() ?: [];

ciq_json([
    'positions' => $positions,
    'orders' => $ordersStmt->fetchAll(),
    'trades' => $tradesStmt->fetchAll(),
    'transactions' => $txStmt->fetchAll(),
    'assets' => $balStmt->fetch() ?: [],
    'statement' => [
        'open_positions' => (int)($summary['open_positions'] ?? 0),
        'open_exposure_usd' => (float)($summary['open_exposure_usd'] ?? 0),
        'realized_pnl_minor' => (int)($summary['realized_pnl_minor'] ?? 0),
        'fees_minor' => (int)($tradeSummary['fees_minor'] ?? 0),
        'trade_count' => (int)($tradeSummary['trade_count'] ?? 0),
        'unrealized_pnl_usd' => array_sum(array_column($positions, 'unrealized_pnl_usd')),
    ],
]);