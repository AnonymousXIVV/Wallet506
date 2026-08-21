<?php
declare(strict_types=1);

/**
 * POST /api/client/orders
 *
 * Limit orders are persisted as Open. Market orders execute immediately:
 * balances, ledger legs, a trade record, and a position are all created in
 * one SQLite write transaction.
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\Pricing;
use CIQ\Lib\TradingRisk;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

$user = AuthGuard::requireClient();
if ($user['kyc_status'] !== 'Approved') {
    ciq_error('kyc_required', 'trading requires Approved KYC', 409);
}

$body = ciq_json_body();
$existingOrderId = trim((string)($body['order_id'] ?? ''));
$isExistingFill = $existingOrderId !== '';
$asset = strtoupper(trim((string)($body['asset'] ?? '')));
$side = ucfirst(strtolower(trim((string)($body['side'] ?? 'Buy'))));
$type = ucfirst(strtolower(trim((string)($body['order_type'] ?? 'Limit'))));
$quantity = (int)($body['quantity_minor'] ?? 0);
$limitPrice = isset($body['limit_price_usd']) ? (float)$body['limit_price_usd'] : null;
$requestedLeverage = isset($body['leverage']) && is_numeric($body['leverage']) ? (float)$body['leverage'] : 1.0;
$feeBps = isset($body['fee_bps']) && is_numeric($body['fee_bps'])
    ? max(0, min(1000, (int)$body['fee_bps'])) : 10;
$slippageBps = isset($body['slippage_bps']) && is_numeric($body['slippage_bps'])
    ? max(0, min(500, (int)$body['slippage_bps'])) : 0;
$clientOrderId = trim((string)($body['client_order_id'] ?? ''));
if ($clientOrderId !== '') {
    if (strlen($clientOrderId) > 128) ciq_error('bad_request', 'client_order_id is too long', 400);
    $duplicate = Db::pdo()->prepare(
        'SELECT id FROM orders WHERE user_id = :uid AND client_order_id = :client LIMIT 1'
    );
    $duplicate->execute([':uid' => $user['id'], ':client' => $clientOrderId]);
    if ($duplicate->fetch()) ciq_error('duplicate_order', 'client_order_id has already been submitted', 409);
}

if ($isExistingFill) {
    $existing = Db::pdo()->prepare(
        "SELECT asset, side, quantity_minor, limit_price_usd
           FROM orders
          WHERE id = :id AND user_id = :uid AND status = 'Open' AND order_type = 'Limit'"
    );
    $existing->execute([':id' => $existingOrderId, ':uid' => $user['id']]);
    $openOrder = $existing->fetch();
    if (!$openOrder) ciq_error('not_found', 'open limit order not found', 404);
    $asset = strtoupper((string)$openOrder['asset']);
    $side = (string)$openOrder['side'];
    $quantity = (int)$openOrder['quantity_minor'];
    $limitPrice = (float)$openOrder['limit_price_usd'];
    $type = 'Market';
}

if ($asset === 'USD' || !in_array($asset, Pricing::TRADABLE, true)
    || !in_array($side, ['Buy', 'Sell'], true)
    || !in_array($type, ['Limit', 'Market'], true)
    || $quantity <= 0) {
    ciq_error('bad_request', 'asset, side, order_type, and positive quantity are required', 400);
}
if ($type === 'Limit' && ($limitPrice === null || $limitPrice <= 0)) {
    ciq_error('bad_request', 'limit orders require a positive limit_price_usd', 400);
}
$riskPrice = $limitPrice;
if ($riskPrice === null || $riskPrice <= 0) {
    try { $riskPrice = Pricing::usdPrice($asset); } catch (\Throwable) { $riskPrice = 0; }
}
if ($riskPrice <= 0) ciq_error('pricing_unavailable', 'a price is required to validate risk limits', 503);
$risk = TradingRisk::validateOrder($user['id'], $asset, $side, $quantity, $riskPrice, $requestedLeverage);

$now = gmdate('Y-m-d\TH:i:s\Z');
$orderId = $isExistingFill ? $existingOrderId : Ulid::generate();
$pdo = Db::pdo();

if ($type === 'Limit') {
    $pdo->prepare(
        'INSERT INTO orders
            (id, user_id, symbol, asset, side, order_type, quantity_minor,
             limit_price_usd, status, client_order_id, leverage, margin_required_minor, created_at, updated_at)
         VALUES (:id, :uid, :symbol, :asset, :side, :type, :qty, :price,
                  \'Open\', :client_order_id, :leverage, :margin_required, :now, :now)'
    )->execute([
        ':id' => $orderId, ':uid' => $user['id'], ':symbol' => $asset . 'USD',
        ':asset' => $asset, ':side' => $side, ':type' => $type,
         ':qty' => $quantity, ':price' => $limitPrice,
         ':client_order_id' => $clientOrderId !== '' ? $clientOrderId : null, ':now' => $now,
         ':leverage' => $risk['leverage'], ':margin_required' => $risk['margin_minor'],
    ]);
    ciq_json(['order' => [
        'id' => $orderId, 'asset' => $asset, 'symbol' => $asset . 'USD',
        'side' => $side, 'order_type' => $type, 'quantity_minor' => $quantity,
        'limit_price_usd' => $limitPrice, 'status' => 'Open', 'created_at' => $now,
    ]], 201);
}

try {
    $price = Pricing::usdPrice($asset);
    $scale = 10 ** Pricing::decimals($asset);
    $fillPrice = $price * ($side === 'Buy'
        ? (1 + ($slippageBps / 10000))
        : (1 - ($slippageBps / 10000)));
    $quoteMinor = (int)floor(($quantity / $scale) * $fillPrice * 100);
} catch (\Throwable) {
    ciq_error('pricing_unavailable', 'live price data is currently unavailable — try again shortly.', 503);
}
if ($isExistingFill) {
    $eligible = $side === 'Buy' ? $price <= (float)$limitPrice : $price >= (float)$limitPrice;
    if (!$eligible) {
        ciq_error('order_not_triggered', 'limit price has not been reached', 409);
    }
}
if ($quoteMinor <= 0) ciq_error('unprocessable', 'order value rounds to zero at the current price', 422);

$assetColumn = Pricing::balanceColumn($asset);
$tradeId = Ulid::generate();
$positionId = Ulid::generate();
$debitTxId = Ulid::generate();
$creditTxId = Ulid::generate();
$fromAsset = $side === 'Buy' ? 'USD' : $asset;
$fromAmount = $side === 'Buy' ? $quoteMinor : $quantity;
$toAsset = $side === 'Buy' ? $asset : 'USD';
$feeMinor = (int)floor($quoteMinor * ($feeBps / 10000));
$fromAmount = $side === 'Buy' ? $quoteMinor + $feeMinor : $quantity;
$toAmount = $side === 'Buy' ? $quantity : max(0, $quoteMinor - $feeMinor);
$fromColumn = Pricing::balanceColumn($fromAsset);
$toColumn = Pricing::balanceColumn($toAsset);
$description = sprintf(
    'Market order %s %s %s @ %s USD',
    $side,
    $asset,
    $quantity,
    number_format($fillPrice, 8, '.', '')
);

$pdo->exec('BEGIN IMMEDIATE');
try {
    if (!$isExistingFill) {
        $pdo->prepare(
        'INSERT INTO orders
            (id, user_id, symbol, asset, side, order_type, quantity_minor,
             limit_price_usd, status, client_order_id, leverage, margin_required_minor, created_at, updated_at)
         VALUES (:id, :uid, :symbol, :asset, :side, \'Market\', :qty,
                  NULL, \'Open\', :client_order_id, :leverage, :margin_required, :now, :now)'
        )->execute([
        ':id' => $orderId, ':uid' => $user['id'], ':symbol' => $asset . 'USD',
         ':asset' => $asset, ':side' => $side, ':qty' => $quantity,
         ':client_order_id' => $clientOrderId !== '' ? $clientOrderId : null, ':now' => $now,
         ':leverage' => $risk['leverage'], ':margin_required' => $risk['margin_minor'],
        ]);
    }

    $balanceStmt = $pdo->prepare(
        "SELECT $fromColumn AS from_minor, $toColumn AS to_minor
           FROM balances WHERE user_id = :uid"
    );
    $balanceStmt->execute([':uid' => $user['id']]);
    $balance = $balanceStmt->fetch();
    if (!$balance) {
        $pdo->exec('ROLLBACK');
        ciq_error('not_found', 'no balance row for this user', 404);
    }
    if ((int)$balance['from_minor'] < $fromAmount) {
        $pdo->exec('ROLLBACK');
        ciq_error('insufficient_funds', "insufficient $fromAsset balance for this market order", 422);
    }

    $updateBalance = $pdo->prepare(
        "UPDATE balances
            SET $fromColumn = $fromColumn - :from_amount,
                $toColumn = $toColumn + :to_amount,
                updated_at = :now
          WHERE user_id = :uid AND $fromColumn >= :from_check"
    );
    $updateBalance->execute([
        ':from_amount' => $fromAmount,
        ':to_amount' => $toAmount,
        ':now' => $now,
        ':uid' => $user['id'],
        ':from_check' => $fromAmount,
    ]);
    if ($updateBalance->rowCount() !== 1) {
        $pdo->exec('ROLLBACK');
        ciq_error('insufficient_funds', 'balance changed before market order settlement', 422);
    }

    $ledger = $pdo->prepare(
        "INSERT INTO transactions
            (id, user_id, type, asset, amount_minor, description, status, created_by, created_at)
         VALUES (:id, :uid, 'Trade', :asset, :amount, :description, 'Completed', NULL, :now)"
    );
    $ledger->execute([
        ':id' => $debitTxId, ':uid' => $user['id'], ':asset' => $fromAsset,
        ':amount' => -$fromAmount, ':description' => $description, ':now' => $now,
    ]);
    $ledger->execute([
        ':id' => $creditTxId, ':uid' => $user['id'], ':asset' => $toAsset,
        ':amount' => $toAmount, ':description' => $description, ':now' => $now,
    ]);

    $trade = $pdo->prepare(
        "INSERT INTO trades
            (id, user_id, from_asset, from_amount_minor, to_asset, to_amount_minor,
             rate, from_price_usd, to_price_usd, debit_tx_id, credit_tx_id,
             execution_result, pnl_bps, trade_kind, position_id, fee_minor, slippage_bps, created_at)
         VALUES (:id, :uid, :from_asset, :from_amount, :to_asset, :to_amount,
                 :rate, :from_price, :to_price, :debit_tx, :credit_tx,
                 'market', 0, 'open', :position_id, :fee_minor, :slippage_bps, :now)"
    );
    $trade->execute([
        ':id' => $tradeId, ':uid' => $user['id'], ':from_asset' => $fromAsset,
        ':from_amount' => $fromAmount, ':to_asset' => $toAsset, ':to_amount' => $toAmount,
        ':rate' => $side === 'Buy' ? (1 / $fillPrice) : $fillPrice,
        ':from_price' => $side === 'Buy' ? 1.0 : $fillPrice,
        ':to_price' => $side === 'Buy' ? $fillPrice : 1.0,
        ':debit_tx' => $debitTxId, ':credit_tx' => $creditTxId,
        ':position_id' => $positionId, ':now' => $now,
        ':fee_minor' => $feeMinor, ':slippage_bps' => $slippageBps,
    ]);

    $pdo->prepare(
        'INSERT INTO positions
            (id, user_id, symbol, asset, side, quantity_minor, initial_quantity_minor, entry_price_usd,
             current_price_usd, leverage, margin_reserved_minor, status, created_at, updated_at)
          VALUES (:id, :uid, :symbol, :asset, :side, :qty, :qty, :entry, :current,
                  :leverage, :margin, \'Open\', :now, :now)'
    )->execute([
        ':id' => $positionId, ':uid' => $user['id'], ':symbol' => $asset . 'USD',
        ':asset' => $asset, ':side' => $side === 'Buy' ? 'Long' : 'Short',
        ':qty' => $quantity, ':entry' => $fillPrice, ':current' => $fillPrice,
        ':leverage' => $risk['leverage'], ':margin' => $risk['margin_minor'], ':now' => $now,
    ]);

    $pdo->prepare(
        'UPDATE orders
            SET status = \'Filled\', filled_quantity_minor = :filled,
                avg_fill_price_usd = :fill_price, position_id = :position_id,
                fill_trade_id = :trade_id, updated_at = :now
          WHERE id = :id'
    )->execute([
        ':filled' => $quantity, ':fill_price' => $fillPrice, ':position_id' => $positionId,
        ':trade_id' => $tradeId, ':now' => $now, ':id' => $orderId,
    ]);

    AuditLog::record([
        'target_user_id' => $user['id'],
        'action' => 'client.market_order_fill',
        'after' => [
            'order_id' => $orderId, 'trade_id' => $tradeId,
            'position_id' => $positionId, 'side' => $side,
            'asset' => $asset, 'quantity_minor' => $quantity,
            'price_usd' => $fillPrice, 'fee_minor' => $feeMinor,
        ],
    ]);
    $pdo->exec('COMMIT');
} catch (\Throwable $e) {
    try { $pdo->exec('ROLLBACK'); } catch (\Throwable) {}
    throw $e;
}

ciq_json(['order' => [
    'id' => $orderId, 'asset' => $asset, 'symbol' => $asset . 'USD',
    'side' => $side, 'order_type' => 'Market', 'quantity_minor' => $quantity,
    'limit_price_usd' => null, 'status' => 'Filled',
    'filled_quantity_minor' => $quantity, 'avg_fill_price_usd' => $fillPrice,
    'fee_minor' => $feeMinor, 'slippage_bps' => $slippageBps,
    'position_id' => $positionId, 'fill_trade_id' => $tradeId,
    'trade_id' => $tradeId, 'debit_tx_id' => $debitTxId,
    'credit_tx_id' => $creditTxId, 'created_at' => $now,
]], 201);