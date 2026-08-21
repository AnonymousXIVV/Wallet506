<?php
declare(strict_types=1);

/**
 * GET /api/admin/price-alerts
 *
 * Paginated view of client price-alert rules across all users
 * (or within an Office Manager's silo).
 *
 * Query params (all optional):
 *   user_id   str   filter to a single client
 *   asset     str   exact ticker match (BTC, SOL, …)
 *   status    str   "pending" (default) | "triggered" | "all"
 *   from      str   ISO timestamp; created_at >= from
 *   to        str   ISO timestamp; created_at <  to
 *   limit     int   default 50, max 200
 *   offset    int   default 0
 *
 * Authorization:
 *   Super Admin  — all users
 *   Office Manager — only users whose agent is in their office
 *   Team Leader / Agent — 403
 *
 * 200: {
 *   alerts: [
 *     { id, user_id, user_name, user_email,
 *       asset, condition, target_usd, note, triggered_at, created_at }
 *   ],
 *   total, limit, offset, has_more
 * }
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$actor    = AuthGuard::requireAdmin();
$role     = $actor['role'];
$officeId = $actor['office_id'] ?? null;

if (!in_array($role, ['Super Admin', 'Office Manager'], true)) {
    ciq_error('forbidden', 'only Super Admin and Office Manager may view price alerts', 403);
}
if ($role === 'Office Manager' && $officeId === null) {
    ciq_error('forbidden', 'Office Manager account has no office assigned', 403);
}

$pdo = Db::pdo();

// --- Pagination -------------------------------------------------------------
$limit  = isset($_GET['limit'])  ? (int)$_GET['limit']  : 50;
$offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
if ($limit < 1)   ciq_error('bad_request', 'limit must be >= 1', 400);
if ($limit > 200) $limit = 200;
if ($offset < 0)  ciq_error('bad_request', 'offset must be >= 0', 400);

// --- Filters ----------------------------------------------------------------
$filterUserId = trim((string)($_GET['user_id'] ?? ''));
$filterAsset  = strtoupper(trim((string)($_GET['asset']  ?? '')));
$filterStatus = strtolower(trim((string)($_GET['status'] ?? 'pending')));
$filterFrom   = trim((string)($_GET['from'] ?? ''));
$filterTo     = trim((string)($_GET['to']   ?? ''));

if (!in_array($filterStatus, ['pending', 'triggered', 'all'], true)) {
    ciq_error('bad_request', 'status must be "pending", "triggered", or "all"', 400);
}

// --- Build WHERE ------------------------------------------------------------
$where  = [];
$params = [];

// Silo restriction for Office Manager: join admins table to restrict by office.
if ($role === 'Office Manager') {
    $where[]                = 'u.agent_id IN (SELECT id FROM admins WHERE office_id = :office_id)';;
    $params[':office_id']   = $officeId;
}

if ($filterUserId !== '') {
    $where[]           = 'pa.user_id = :user_id';
    $params[':user_id'] = $filterUserId;
}

if ($filterAsset !== '') {
    $where[]          = 'pa.asset = :asset';
    $params[':asset'] = $filterAsset;
}

if ($filterStatus === 'pending') {
    $where[] = 'pa.triggered_at IS NULL';
} elseif ($filterStatus === 'triggered') {
    $where[] = 'pa.triggered_at IS NOT NULL';
}
// 'all' → no filter

if ($filterFrom !== '') {
    $where[]        = 'pa.created_at >= :from';
    $params[':from'] = $filterFrom;
}
if ($filterTo !== '') {
    $where[]      = 'pa.created_at < :to';
    $params[':to'] = $filterTo;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// Base JOIN — always join users so we can show name/email and apply silo.
$baseFrom = 'FROM price_alerts pa
             INNER JOIN users u ON u.id = pa.user_id';

// --- Total count -----------------------------------------------------------
$countStmt = $pdo->prepare("SELECT COUNT(*) $baseFrom $whereSql");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();

// --- Paginated fetch -------------------------------------------------------
$listStmt = $pdo->prepare(
    "SELECT pa.id, pa.user_id, u.name AS user_name, u.email AS user_email,
            pa.asset, pa.condition, pa.target_usd, pa.note,
            pa.triggered_at, pa.created_at
       $baseFrom
       $whereSql
       ORDER BY pa.created_at DESC, pa.id DESC
       LIMIT :limit OFFSET :offset"
);

foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':limit',  $limit,  PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$rows = $listStmt->fetchAll();

$alerts = array_map(static function (array $r): array {
    return [
        'id'           => $r['id'],
        'user_id'      => $r['user_id'],
        'user_name'    => $r['user_name'],
        'user_email'   => $r['user_email'],
        'asset'        => $r['asset'],
        'condition'    => $r['condition'],
        'target_usd'   => (float)$r['target_usd'],
        'note'         => $r['note'],
        'triggered_at' => $r['triggered_at'],
        'created_at'   => $r['created_at'],
    ];
}, $rows);

ciq_json([
    'alerts'   => $alerts,
    'total'    => $total,
    'limit'    => $limit,
    'offset'   => $offset,
    'has_more' => ($offset + count($alerts)) < $total,
]);
