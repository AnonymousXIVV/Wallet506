<?php
declare(strict_types=1);

/**
 * GET /api/admin/trading-control?user_id=...
 * Returns a scoped client's trading activity for the CRM control panel.
 */

use CIQ\Db;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;

$actor = AuthGuard::requireAdmin();
if (!in_array($actor['role'], ['Super Admin', 'Office Manager'], true)) {
    ciq_error('forbidden', 'only Super Admin and Office Manager may view trading state', 403);
}

$userId = trim((string)($_GET['user_id'] ?? ''));
$target = UserAcl::fetchVisibleUser($actor, $userId);
if ($userId === '' || !$target) {
    ciq_error('not_found', 'client not found or outside your silo', 404);
}

$pdo = Db::pdo();
$ordersStmt = $pdo->prepare(
    'SELECT id, symbol, asset, side, order_type, quantity_minor, limit_price_usd,
            filled_quantity_minor, avg_fill_price_usd, status, created_at, updated_at
       FROM orders WHERE user_id = :uid ORDER BY created_at DESC LIMIT 200'
);
$ordersStmt->execute([':uid' => $userId]);

$positionsStmt = $pdo->prepare(
    'SELECT id, symbol, asset, side, quantity_minor, entry_price_usd,
            current_price_usd, realized_pnl_minor, status, created_at, updated_at
       FROM positions WHERE user_id = :uid ORDER BY updated_at DESC LIMIT 200'
);
$positionsStmt->execute([':uid' => $userId]);

ciq_json([
    'client' => [
        'id' => $target['id'] ?? $userId,
        'name' => $target['name'] ?? '',
        'email' => $target['email'] ?? '',
        'status' => $target['status'] ?? '',
    ],
    'orders' => $ordersStmt->fetchAll(),
    'positions' => $positionsStmt->fetchAll(),
]);