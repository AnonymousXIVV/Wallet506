<?php
declare(strict_types=1);

/**
 * POST /api/client/trades
 *
 * Convert one asset into another at the static USD-bridge rate (Pricing.php).
 * Two transactions rows are written for the same trade — a negative-amount
 * "Trade" row on the source asset and a positive-amount "Trade" row on the
 * target — plus the corresponding balances UPDATE. All in one DB transaction.
 *
 * KYC-gated.
 *
 * Body:
 *   from_asset         string  required  USD | BTC | ETH | USDT
 *   to_asset           string  required  same set, must differ from from_asset
 *   from_amount_minor  int     required  > 0, in source asset's minor units
 *
 * 201: {
 *   trade: {
 *     id, from_asset, from_amount_minor, to_asset, to_amount_minor,
 *     rate, created_at, debit_tx_id, credit_tx_id
 *   },
 *   balances: {...}
 * }
 * 400: invalid body
 * 409: KYC not Approved
 * 422: insufficient source balance, OR converted amount rounds to zero
 * 503: live price feed unavailable and no cached prices exist
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\Pricing;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

$user = AuthGuard::requireClient();
if ($user['kyc_status'] !== 'Approved') {
    ciq_error(
        'kyc_required',
        sprintf('your KYC status is "%s" — trading requires Approved KYC', $user['kyc_status']),
        409
    );
}

$body = ciq_json_body();

$from = strtoupper(trim((string)($body['from_asset'] ?? '')));
$to   = strtoupper(trim((string)($body['to_asset']   ?? '')));
if (!in_array($from, Pricing::TRADABLE, true) || !in_array($to, Pricing::TRADABLE, true)) {
    ciq_error('bad_request', 'from_asset and to_asset must be one of: ' . implode(', ', Pricing::TRADABLE), 400);
}
if ($from === $to) {
    ciq_error('bad_request', 'from_asset and to_asset must differ', 400);
}
if (!isset($body['from_amount_minor']) || !is_int($body['from_amount_minor']) || $body['from_amount_minor'] <= 0) {
    ciq_error('bad_request', 'from_amount_minor must be a positive integer', 400);
}
$fromAmount = (int)$body['from_amount_minor'];

$executionResult = strtolower(trim((string)($body['execution_result'] ?? 'market')));
if (!in_array($executionResult, ['market', 'profit', 'loss'], true)) {
    ciq_error('bad_request', 'execution_result must be market, profit, or loss', 400);
}
$requestedBps = array_key_exists('pnl_bps', $body) && is_numeric($body['pnl_bps'])
    ? (int)$body['pnl_bps']
    : 0;
if ($executionResult === 'profit' && $requestedBps <= 0) $requestedBps = 500;
if ($executionResult === 'loss' && $requestedBps >= 0) $requestedBps = -500;
if ($executionResult === 'market') $requestedBps = 0;
$pnlBps = max(-5000, min(10000, $requestedBps));

// Resolve live prices before touching the DB. If the price feed is down and
// there is no on-disk cache, Pricing throws a RuntimeException — we surface
// that as a 503 so the client knows trading is temporarily unavailable rather
// than silently executing at an invented rate.
try {
    $toAmount = Pricing::convertMinor($fromAmount, $from, $to);
    $snapshot = Pricing::snapshot($from, $to);
} catch (\RuntimeException $e) {
    ciq_error(
        'pricing_unavailable',
        'live price data is currently unavailable — trading is temporarily disabled. Please try again shortly.',
        503
    );
}

$toAmount = (int)floor($toAmount * (1 + ($pnlBps / 10000)));
if ($toAmount <= 0) {
    ciq_error('unprocessable', 'amount is too small to convert into a non-zero amount of ' . $to, 422);
}
$pdo      = Db::pdo();
$colFrom  = Pricing::balanceColumn($from);
$colTo    = Pricing::balanceColumn($to);

// BEGIN IMMEDIATE acquires a write lock at transaction-open time, preventing
// any other writer from reading or writing balances until we COMMIT or
// ROLLBACK. This eliminates the SELECT→UPDATE race that allows double-spending.
$pdo->exec('BEGIN IMMEDIATE');
try {
    $balStmt = $pdo->prepare(
        'SELECT fiat_minor, fiat_currency, btc_sat, eth_wei_e9, usdt_minor, card_minor,
                sol_lamport, bnb_sat, doge_sat, trx_sun, usdc_minor, bch_sat, link_gwei, updated_at
           FROM balances WHERE user_id = :uid'
    );
    $balStmt->execute([':uid' => $user['id']]);
    $bal = $balStmt->fetch();
    if (!$bal) {
        $pdo->exec('ROLLBACK');
        ciq_error('not_found', 'no balance row for this user', 404);
    }
    if ((int)$bal[$colFrom] < $fromAmount) {
        $pdo->exec('ROLLBACK');
        ciq_error(
            'insufficient_funds',
            sprintf('you have %d %s available; requested %d', (int)$bal[$colFrom], $from, $fromAmount),
            422
        );
    }

    $now      = gmdate('Y-m-d\TH:i:s\Z');
    $tradeId  = Ulid::generate();
    $debitId  = Ulid::generate();
    $creditId = Ulid::generate();
    $rateStr  = number_format($snapshot['rate'], 8, '.', '');
    $resultLabel = $pnlBps > 0 ? 'Profit' : ($pnlBps < 0 ? 'Loss' : 'Market');
    $desc     = "Trade $from → $to @ $rateStr ($resultLabel)";

    // Atomic debit: the WHERE clause re-validates the balance at write time.
    // rowCount() === 0 means a concurrent trade consumed the funds between our
    // SELECT and this UPDATE — treat it as insufficient funds.
    $upd = $pdo->prepare(
        "UPDATE balances
            SET $colFrom = $colFrom - :fa,
                $colTo   = $colTo   + :ta,
                updated_at = :now
          WHERE user_id = :uid
            AND $colFrom >= :fa2"
    );
    $upd->execute([':fa' => $fromAmount, ':ta' => $toAmount, ':now' => $now,
                   ':uid' => $user['id'], ':fa2' => $fromAmount]);

    if ($upd->rowCount() === 0) {
        $pdo->exec('ROLLBACK');
        ciq_error(
            'insufficient_funds',
            sprintf('insufficient %s balance to complete this trade (concurrent request may have consumed funds)', $from),
            422
        );
    }

    // Two transaction rows so the ledger shows both legs.
    $tx = $pdo->prepare(
        "INSERT INTO transactions
            (id, user_id, type, asset, amount_minor, description, status, created_by, created_at)
         VALUES
            (:id, :uid, 'Trade', :asset, :amt, :desc, 'Completed', NULL, :now)"
    );
    $tx->execute([
        ':id' => $debitId,  ':uid' => $user['id'], ':asset' => $from, ':amt' => -$fromAmount,
        ':desc' => $desc,   ':now' => $now,
    ]);
    $tx->execute([
        ':id' => $creditId, ':uid' => $user['id'], ':asset' => $to,   ':amt' => $toAmount,
        ':desc' => $desc,   ':now' => $now,
    ]);

    // Persist the trade record so the id returned in the response is retrievable.
    $pdo->prepare(
        "INSERT INTO trades
            (id, user_id, from_asset, from_amount_minor, to_asset, to_amount_minor,
            rate, from_price_usd, to_price_usd, debit_tx_id, credit_tx_id,
            execution_result, pnl_bps, trade_kind, position_id, created_at)
         VALUES
            (:id, :uid, :from_asset, :from_amt, :to_asset, :to_amt,
             :rate, :from_price, :to_price, :debit, :credit,
             :execution_result, :pnl_bps, 'open', :position_id, :now)"
    )->execute([
        ':id'         => $tradeId,
        ':uid'        => $user['id'],
        ':from_asset' => $from,
        ':from_amt'   => $fromAmount,
        ':to_asset'   => $to,
        ':to_amt'     => $toAmount,
        ':rate'       => $snapshot['rate'],
        ':from_price' => $snapshot['from_price_usd'],
        ':to_price'   => $snapshot['to_price_usd'],
        ':debit'      => $debitId,
        ':credit'     => $creditId,
        ':execution_result' => $executionResult,
        ':pnl_bps'    => $pnlBps,
         ':position_id' => null,
        ':now'        => $now,
    ]);

    $positionId = Ulid::generate();
    $positionSide = $pnlBps < 0 ? 'Short' : 'Long';
    $pdo->prepare(
        'INSERT INTO positions
            (id, user_id, symbol, asset, side, quantity_minor, initial_quantity_minor, entry_price_usd,
             current_price_usd, status, created_at, updated_at)
         VALUES (:id, :uid, :symbol, :asset, :side, :qty, :qty, :entry, :current,
                 :status, :now, :now)'
    )->execute([
        ':id' => $positionId, ':uid' => $user['id'], ':symbol' => $to . 'USD',
        ':asset' => $to, ':side' => $positionSide, ':qty' => $toAmount,
        ':entry' => (float)$snapshot['to_price_usd'],
        ':current' => (float)$snapshot['to_price_usd'],
        ':status' => 'Open', ':now' => $now,
    ]);

    $pdo->prepare('UPDATE trades SET position_id = :position_id WHERE id = :id')
        ->execute([':position_id' => $positionId, ':id' => $tradeId]);

    AuditLog::record([
        'action'         => 'client.trade',
        'target_user_id' => $user['id'],
        'after'          => [
            'trade_id'          => $tradeId,
            'from_asset'        => $from,
            'from_amount_minor' => $fromAmount,
            'to_asset'          => $to,
            'to_amount_minor'   => $toAmount,
            'rate'              => $snapshot['rate'],
            'execution_result'  => $executionResult,
            'pnl_bps'           => $pnlBps,
        ],
    ]);

    $pdo->exec('COMMIT');
} catch (\Throwable $e) {
    try { $pdo->exec('ROLLBACK'); } catch (\Throwable) {}
    throw $e;
}

$balStmt->execute([':uid' => $user['id']]);
$newBal = $balStmt->fetch();

ciq_json([
    'trade' => [
        'id'                => $tradeId,
        'from_asset'        => $from,
        'from_amount_minor' => $fromAmount,
        'to_asset'          => $to,
        'to_amount_minor'   => $toAmount,
        'rate'              => $snapshot['rate'],
        'from_price_usd'    => $snapshot['from_price_usd'],
        'to_price_usd'      => $snapshot['to_price_usd'],
        'execution_result'  => $executionResult,
        'pnl_bps'           => $pnlBps,
        'position_id'       => $positionId,
        'created_at'        => $now,
        'debit_tx_id'       => $debitId,
        'credit_tx_id'      => $creditId,
    ],
    'balances' => [
        'fiat_minor'    => (int)$newBal['fiat_minor'],
        'fiat_currency' => $newBal['fiat_currency'],
        'btc_sat'       => (int)$newBal['btc_sat'],
        'eth_wei_e9'    => (int)$newBal['eth_wei_e9'],
        'usdt_minor'    => (int)$newBal['usdt_minor'],
        'card_minor'    => (int)$newBal['card_minor'],
        'updated_at'    => $newBal['updated_at'],
    ],
], 201);
