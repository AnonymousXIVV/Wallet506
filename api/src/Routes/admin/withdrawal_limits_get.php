<?php
declare(strict_types=1);

/**
 * GET /api/admin/users/{id}/withdrawal-limits
 *
 * Returns every withdrawal limit row set for this client.
 * Assets with no row have no limits.
 *
 * Authorization: Super Admin, Office Manager (silo), Team Leader (silo), Agent (own clients).
 *
 * 200: {
 *   limits: [
 *     { asset, daily_minor, monthly_minor, updated_at, updated_by, updated_by_name }
 *   ],
 *   usage: {
 *     USD:  { today_minor, month_minor },
 *     BTC:  { ... },
 *     ...
 *   }
 * }
 */

use CIQ\Db;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;

$actor  = AuthGuard::requireAdmin();
$userId = trim((string)($_GET['user_id'] ?? ''));
if ($userId === '') {
    ciq_error('bad_request', 'user id is required', 400);
}

$pdo = Db::pdo();

$user = UserAcl::fetchVisibleUser($actor, $userId);
if (!$user) {
    ciq_error('not_found', 'user not found or outside your silo', 404);
}

// Fetch all limit rows for this user with the admin name joined.
$limStmt = $pdo->prepare(
    "SELECT wl.asset, wl.daily_minor, wl.monthly_minor, wl.updated_at,
            wl.updated_by, a.name AS updated_by_name
       FROM withdrawal_limits wl
       LEFT JOIN admins a ON a.id = wl.updated_by
      WHERE wl.user_id = :uid
      ORDER BY wl.asset"
);
$limStmt->execute([':uid' => $userId]);
$limitRows = $limStmt->fetchAll();

$limits = array_map(function (array $r): array {
    return [
        'asset'            => $r['asset'],
        'daily_minor'      => $r['daily_minor'] !== null ? (int)$r['daily_minor'] : null,
        'monthly_minor'    => $r['monthly_minor'] !== null ? (int)$r['monthly_minor'] : null,
        'updated_at'       => $r['updated_at'],
        'updated_by'       => $r['updated_by'],
        'updated_by_name'  => $r['updated_by_name'],
    ];
}, $limitRows);

// Compute current usage (Pending + Processing + Approved) for today and this month.
$dayStart   = gmdate('Y-m-d\T00:00:00\Z');
$monthStart = gmdate('Y-m-01\T00:00:00\Z');

$usageStmt = $pdo->prepare(
    "SELECT asset,
            COALESCE(SUM(CASE WHEN created_at >= :day  THEN amount_minor ELSE 0 END), 0) AS today_minor,
            COALESCE(SUM(CASE WHEN created_at >= :month THEN amount_minor ELSE 0 END), 0) AS month_minor
       FROM withdrawals
      WHERE user_id = :uid
        AND status IN ('Pending','Processing','Approved')
      GROUP BY asset"
);
$usageStmt->execute([':uid' => $userId, ':day' => $dayStart, ':month' => $monthStart]);

$usage = [];
foreach ($usageStmt->fetchAll() as $u) {
    $usage[$u['asset']] = [
        'today_minor' => (int)$u['today_minor'],
        'month_minor' => (int)$u['month_minor'],
    ];
}

ciq_json([
    'limits' => $limits,
    'usage'  => $usage,
]);
