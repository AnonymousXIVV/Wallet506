<?php
declare(strict_types=1);

/**
 * GET /api/client/price-alerts/summary
 *
 * Lightweight aggregate for badge / quick-stats panel use.
 * Returns total pending + triggered counts and a per-asset breakdown —
 * no individual alert rows, no pagination.
 *
 * 200: {
 *   totals:   { pending: int, triggered: int },
 *   by_asset: [ { asset: str, pending: int, triggered: int }, ... ]
 * }
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$uid  = (string)$user['id'];

$pdo = Db::pdo();

// --- Overall totals --------------------------------------------------------
$totalsStmt = $pdo->prepare(
    'SELECT
        SUM(CASE WHEN triggered_at IS NULL     THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN triggered_at IS NOT NULL THEN 1 ELSE 0 END) AS triggered
       FROM price_alerts
      WHERE user_id = :uid'
);
$totalsStmt->execute([':uid' => $uid]);
$t = $totalsStmt->fetch();

$totals = [
    'pending'   => (int)($t['pending']   ?? 0),
    'triggered' => (int)($t['triggered'] ?? 0),
];

// --- Per-asset breakdown (only assets that have at least one alert) --------
$assetStmt = $pdo->prepare(
    'SELECT
        asset,
        SUM(CASE WHEN triggered_at IS NULL     THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN triggered_at IS NOT NULL THEN 1 ELSE 0 END) AS triggered
       FROM price_alerts
      WHERE user_id = :uid
      GROUP BY asset
      ORDER BY asset ASC'
);
$assetStmt->execute([':uid' => $uid]);

$byAsset = array_map(static function (array $r): array {
    return [
        'asset'     => $r['asset'],
        'pending'   => (int)$r['pending'],
        'triggered' => (int)$r['triggered'],
    ];
}, $assetStmt->fetchAll());

ciq_json(['totals' => $totals, 'by_asset' => $byAsset]);
