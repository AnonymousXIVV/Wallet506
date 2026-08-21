<?php
declare(strict_types=1);

/**
 * GET /api/client/me
 *
 * Returns the user associated with the bearer token, plus their balances
 * row (every user has exactly one — created atomically at register time).
 * Used by the wallet shell on page reload to confirm the session and
 * hydrate the dashboard.
 *
 * 200: { user: {...}, balances: {...} }
 * 401: missing / invalid / expired token, or wrong audience
 * 403: account suspended / blocked
 */

use CIQ\Db;
use CIQ\Lib\PriceAlertEvaluator;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();

$stmt = Db::pdo()->prepare(
    'SELECT user_id, fiat_minor, fiat_currency, btc_sat, eth_wei_e9,
            usdt_minor, card_minor,
            sol_lamport, bnb_sat, doge_sat, trx_sun, usdc_minor, bch_sat, link_gwei,
            updated_at
       FROM balances
      WHERE user_id = :uid
      LIMIT 1'
);
$stmt->execute([':uid' => $user['id']]);
$balances = $stmt->fetch() ?: null;

// Evaluate pending price alerts — silent on failure so pricing outages
// never break the me endpoint.
PriceAlertEvaluator::runForUser($user['id']);

// --- Price-alert summary (badge counts) ------------------------------------
$uid = (string)$user['id'];
$pdo = Db::pdo();

$alertTotalsStmt = $pdo->prepare(
    'SELECT
        SUM(CASE WHEN triggered_at IS NULL     THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN triggered_at IS NOT NULL THEN 1 ELSE 0 END) AS triggered
       FROM price_alerts
      WHERE user_id = :uid'
);
$alertTotalsStmt->execute([':uid' => $uid]);
$at = $alertTotalsStmt->fetch();

$alertAssetStmt = $pdo->prepare(
    'SELECT
        asset,
        SUM(CASE WHEN triggered_at IS NULL     THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN triggered_at IS NOT NULL THEN 1 ELSE 0 END) AS triggered
       FROM price_alerts
      WHERE user_id = :uid
      GROUP BY asset
      ORDER BY asset ASC'
);
$alertAssetStmt->execute([':uid' => $uid]);

$alertSummary = [
    'totals'   => [
        'pending'   => (int)($at['pending']   ?? 0),
        'triggered' => (int)($at['triggered'] ?? 0),
    ],
    'by_asset' => array_map(static function (array $r): array {
        return [
            'asset'     => $r['asset'],
            'pending'   => (int)$r['pending'],
            'triggered' => (int)$r['triggered'],
        ];
    }, $alertAssetStmt->fetchAll()),
];

ciq_json([
    'user'           => $user,
    'balances'       => $balances,
    'alert_summary'  => $alertSummary,
]);
