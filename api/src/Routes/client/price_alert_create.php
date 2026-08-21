<?php
declare(strict_types=1);

/**
 * POST /api/client/price-alerts
 *
 * Creates a target-price alert for the authenticated client.
 * The alert fires once when the live USD price of `asset` crosses
 * the threshold in the given `condition` direction.
 *
 * Request body (JSON):
 *   asset       string  required  BTC | ETH | USDT | SOL | BNB | DOGE | TRX | USDC | BCH | LINK
 *   condition   string  required  "above" | "below"
 *   target_usd  number  required  Target price in USD (must be > 0)
 *   note        string  optional  Personal note / label (max 200 chars)
 *
 * Limits: max 20 pending alerts per user, max 5 per asset.
 *
 * 201: { alert: { id, asset, condition, target_usd, note, triggered_at, created_at } }
 * 400: validation error
 * 429: alert cap exceeded
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

$user = AuthGuard::requireClient();
$uid  = $user['id'];
$body = ciq_json_body();

// --- Asset -----------------------------------------------------------------
const PA_ASSETS = ['BTC','ETH','USDT','SOL','BNB','DOGE','TRX','USDC','BCH','LINK'];
$asset = strtoupper(trim((string)($body['asset'] ?? '')));
if ($asset === '') ciq_error('bad_request', 'asset is required', 400);
if (!in_array($asset, PA_ASSETS, true)) {
    ciq_error('bad_request', 'asset must be one of: ' . implode(', ', PA_ASSETS), 400);
}

// --- Condition -------------------------------------------------------------
$condition = strtolower(trim((string)($body['condition'] ?? '')));
if (!in_array($condition, ['above', 'below'], true)) {
    ciq_error('bad_request', 'condition must be "above" or "below"', 400);
}

// --- Target price ----------------------------------------------------------
if (!isset($body['target_usd']) || !is_numeric($body['target_usd'])) {
    ciq_error('bad_request', 'target_usd is required and must be a number', 400);
}
$targetUsd = (float)$body['target_usd'];
if ($targetUsd <= 0) {
    ciq_error('bad_request', 'target_usd must be greater than 0', 400);
}

// --- Note ------------------------------------------------------------------
$note = isset($body['note']) ? trim((string)$body['note']) : null;
if ($note === '') $note = null;
if ($note !== null && strlen($note) > 200) {
    ciq_error('bad_request', 'note must be 200 characters or fewer', 400);
}

// --- Enforce caps ----------------------------------------------------------
$pdo = Db::pdo();

$countStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM price_alerts WHERE user_id = :uid AND triggered_at IS NULL'
);
$countStmt->execute([':uid' => $uid]);
$totalPending = (int)$countStmt->fetchColumn();

if ($totalPending >= 20) {
    ciq_error('too_many_requests', 'maximum of 20 pending alerts allowed; delete some before adding more', 429);
}

$assetCountStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM price_alerts WHERE user_id = :uid AND asset = :asset AND triggered_at IS NULL'
);
$assetCountStmt->execute([':uid' => $uid, ':asset' => $asset]);
$assetPending = (int)$assetCountStmt->fetchColumn();

if ($assetPending >= 5) {
    ciq_error('too_many_requests', "maximum of 5 pending alerts per asset; delete a $asset alert before adding another", 429);
}

// --- Check for exact duplicate ---------------------------------------------
$dupStmt = $pdo->prepare(
    'SELECT id FROM price_alerts
      WHERE user_id = :uid AND asset = :asset
        AND condition = :cond AND target_usd = :target
        AND triggered_at IS NULL
      LIMIT 1'
);
$dupStmt->execute([':uid' => $uid, ':asset' => $asset, ':cond' => $condition, ':target' => $targetUsd]);
if ($dupStmt->fetch()) {
    ciq_error('bad_request', 'an identical pending alert already exists for this asset and target', 400);
}

// --- Insert ----------------------------------------------------------------
$id  = Ulid::generate();
$now = gmdate('Y-m-d\TH:i:s\Z');

$pdo->prepare(
    'INSERT INTO price_alerts (id, user_id, asset, condition, target_usd, note, triggered_at, created_at)
     VALUES (:id, :uid, :asset, :cond, :target, :note, NULL, :now)'
)->execute([
    ':id'     => $id,
    ':uid'    => $uid,
    ':asset'  => $asset,
    ':cond'   => $condition,
    ':target' => $targetUsd,
    ':note'   => $note,
    ':now'    => $now,
]);

ciq_json([
    'alert' => [
        'id'           => $id,
        'asset'        => $asset,
        'condition'    => $condition,
        'target_usd'   => $targetUsd,
        'note'         => $note,
        'triggered_at' => null,
        'created_at'   => $now,
    ],
], 201);
