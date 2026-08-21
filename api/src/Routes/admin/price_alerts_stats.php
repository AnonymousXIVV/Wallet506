<?php
declare(strict_types=1);

/**
 * GET /api/admin/price-alerts/stats
 *
 * Aggregated counts of price alerts broken down by asset.
 * Useful for a dashboard widget showing which assets clients are watching most.
 *
 * Authorization:
 *   Super Admin  — all users
 *   Office Manager — only users in their silo
 *
 * 200: {
 *   totals: { pending: int, triggered: int, all: int },
 *   by_asset: [
 *     { asset: str, pending: int, triggered: int, total: int },
 *     ...  (ordered by total DESC)
 *   ],
 *   recently_triggered: [
 *     { id, user_id, user_name, asset, condition, target_usd, triggered_at },
 *     ...  (up to 10 most recently fired)
 *   ]
 * }
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$actor    = AuthGuard::requireAdmin();
$role     = $actor['role'];
$officeId = $actor['office_id'] ?? null;

if (!in_array($role, ['Super Admin', 'Office Manager'], true)) {
    ciq_error('forbidden', 'only Super Admin and Office Manager may view price alert statistics', 403);
}
if ($role === 'Office Manager' && $officeId === null) {
    ciq_error('forbidden', 'Office Manager account has no office assigned', 403);
}

$pdo = Db::pdo();

// Build the silo JOIN / WHERE for Office Manager.
if ($role === 'Office Manager') {
    $siloJoin  = 'INNER JOIN users u ON u.id = pa.user_id';
    $siloWhere = 'WHERE u.agent_id IN (SELECT id FROM admins WHERE office_id = :office_id)';
    $siloParam = [':office_id' => $officeId];
} else {
    $siloJoin  = '';
    $siloWhere = '';
    $siloParam = [];
}

// --- Overall totals --------------------------------------------------------
$totalStmt = $pdo->prepare(
    "SELECT
        SUM(CASE WHEN pa.triggered_at IS NULL     THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN pa.triggered_at IS NOT NULL THEN 1 ELSE 0 END) AS triggered,
        COUNT(*) AS all_alerts
     FROM price_alerts pa
     $siloJoin
     $siloWhere"
);
$totalStmt->execute($siloParam);
$totalsRow = $totalStmt->fetch();

$totals = [
    'pending'   => (int)($totalsRow['pending']    ?? 0),
    'triggered' => (int)($totalsRow['triggered']  ?? 0),
    'all'       => (int)($totalsRow['all_alerts'] ?? 0),
];

// --- Breakdown by asset ----------------------------------------------------
$assetStmt = $pdo->prepare(
    "SELECT
        pa.asset,
        SUM(CASE WHEN pa.triggered_at IS NULL     THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN pa.triggered_at IS NOT NULL THEN 1 ELSE 0 END) AS triggered,
        COUNT(*) AS total
     FROM price_alerts pa
     $siloJoin
     $siloWhere
     GROUP BY pa.asset
     ORDER BY total DESC, pa.asset ASC"
);
$assetStmt->execute($siloParam);
$byAsset = array_map(static function (array $r): array {
    return [
        'asset'     => $r['asset'],
        'pending'   => (int)$r['pending'],
        'triggered' => (int)$r['triggered'],
        'total'     => (int)$r['total'],
    ];
}, $assetStmt->fetchAll());

// --- 10 most recently triggered --------------------------------------------
if ($role === 'Office Manager') {
    $recentJoin  = 'INNER JOIN users u ON u.id = pa.user_id';
    $recentWhere = 'WHERE pa.triggered_at IS NOT NULL
                      AND u.agent_id IN (SELECT id FROM admins WHERE office_id = :office_id)';
} else {
    $recentJoin  = 'LEFT JOIN users u ON u.id = pa.user_id';
    $recentWhere = 'WHERE pa.triggered_at IS NOT NULL';
}

$recentStmt = $pdo->prepare(
    "SELECT pa.id, pa.user_id, u.name AS user_name,
            pa.asset, pa.condition, pa.target_usd, pa.triggered_at
       FROM price_alerts pa
       $recentJoin
       $recentWhere
       ORDER BY pa.triggered_at DESC, pa.id DESC
       LIMIT 10"
);
$recentStmt->execute($siloParam);
$recentlyTriggered = array_map(static function (array $r): array {
    return [
        'id'           => $r['id'],
        'user_id'      => $r['user_id'],
        'user_name'    => $r['user_name'],
        'asset'        => $r['asset'],
        'condition'    => $r['condition'],
        'target_usd'   => (float)$r['target_usd'],
        'triggered_at' => $r['triggered_at'],
    ];
}, $recentStmt->fetchAll());

ciq_json([
    'totals'             => $totals,
    'by_asset'           => $byAsset,
    'recently_triggered' => $recentlyTriggered,
]);
