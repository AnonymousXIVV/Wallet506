<?php
declare(strict_types=1);

/**
 * POST /api/admin/trading-control
 * CRM control surface for a client's terminal state.
 *
 * Actions: create_order, cancel_order, close_position, reset_terminal.
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

$actor = AuthGuard::requireAdmin();
if (!in_array($actor['role'], ['Super Admin', 'Office Manager'], true)) {
    ciq_error('forbidden', 'only Super Admin and Office Manager may control trading state', 403);
}

$body = ciq_json_body();
$userId = trim((string)($body['user_id'] ?? ''));
$target = UserAcl::fetchVisibleUser($actor, $userId);
if ($userId === '' || !$target) ciq_error('not_found', 'client not found or outside your silo', 404);

$action = strtolower(trim((string)($body['action'] ?? '')));
$pdo = Db::pdo();
$now = gmdate('Y-m-d\TH:i:s\Z');

if ($action === 'create_order') {
    $asset = strtoupper(trim((string)($body['asset'] ?? '')));
    $side = ucfirst(strtolower(trim((string)($body['side'] ?? 'Buy'))));
    $qty = (int)($body['quantity_minor'] ?? 0);
    $type = ucfirst(strtolower(trim((string)($body['order_type'] ?? 'Limit'))));
    $price = isset($body['limit_price_usd']) ? (float)$body['limit_price_usd'] : null;
    if ($asset === '' || $qty <= 0 || !in_array($side, ['Buy', 'Sell'], true)
        || !in_array($type, ['Limit', 'Market'], true)
        || ($type === 'Limit' && (!is_float($price) || $price <= 0))) {
        ciq_error('bad_request', 'invalid order fields', 400);
    }
    $id = Ulid::generate();
    $status = $type === 'Market' ? 'Filled' : 'Open';
    $pdo->prepare(
        'INSERT INTO orders
            (id, user_id, symbol, asset, side, order_type, quantity_minor,
             limit_price_usd, status, created_at, updated_at)
         VALUES (:id, :uid, :symbol, :asset, :side, :type, :qty, :price,
                 :status, :now, :now)'
    )->execute([
        ':id' => $id, ':uid' => $userId, ':symbol' => $asset . 'USD',
        ':asset' => $asset, ':side' => $side, ':type' => $type, ':qty' => $qty,
        ':price' => $price, ':status' => $status, ':now' => $now,
    ]);
    AuditLog::record([
        'action' => 'admin.trading_order_create', 'actor_admin_id' => $actor['id'],
        'actor_role' => $actor['role'], 'target_user_id' => $userId,
        'after' => ['order_id' => $id, 'status' => $status, 'asset' => $asset],
    ]);
    ciq_json(['order' => ['id' => $id, 'status' => $status]]);
}

if ($action === 'cancel_order') {
    $orderId = trim((string)($body['order_id'] ?? ''));
    if ($orderId === '') ciq_error('bad_request', 'order id is required', 400);
    $stmt = $pdo->prepare(
        "UPDATE orders SET status = 'Canceled', updated_at = :now
           WHERE id = :id AND user_id = :uid AND status = 'Open'"
    );
    $stmt->execute([':id' => $orderId, ':uid' => $userId, ':now' => $now]);
    if ($stmt->rowCount() === 0) ciq_error('not_found', 'open order not found', 404);
    AuditLog::record([
        'action' => 'admin.trading_order_cancel', 'actor_admin_id' => $actor['id'],
        'actor_role' => $actor['role'], 'target_user_id' => $userId,
        'after' => ['order_id' => $orderId, 'status' => 'Canceled'],
    ]);
    ciq_json(['canceled' => true, 'order_id' => $orderId]);
}

if ($action === 'close_position') {
    $positionId = trim((string)($body['position_id'] ?? ''));
    if ($positionId === '') ciq_error('bad_request', 'position id is required', 400);
    $stmt = $pdo->prepare(
        "UPDATE positions SET status = 'Closed', updated_at = :now
           WHERE id = :id AND user_id = :uid AND status = 'Open'"
    );
    $stmt->execute([':id' => $positionId, ':uid' => $userId, ':now' => $now]);
    if ($stmt->rowCount() === 0) ciq_error('not_found', 'open position not found', 404);
    AuditLog::record([
        'action' => 'admin.trading_position_close', 'actor_admin_id' => $actor['id'],
        'actor_role' => $actor['role'], 'target_user_id' => $userId,
        'after' => ['position_id' => $positionId, 'status' => 'Closed'],
    ]);
    ciq_json(['closed' => true, 'position_id' => $positionId]);
}

if ($action === 'reset_terminal') {
    $pdo->beginTransaction();
    try {
        $positionsDeleted = $pdo->prepare('DELETE FROM positions WHERE user_id = :uid');
        $positionsDeleted->execute([':uid' => $userId]);
        $ordersDeleted = $pdo->prepare('DELETE FROM orders WHERE user_id = :uid');
        $ordersDeleted->execute([':uid' => $userId]);
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    AuditLog::record([
        'action' => 'admin.trading_terminal_reset', 'actor_admin_id' => $actor['id'],
        'actor_role' => $actor['role'], 'target_user_id' => $userId,
    ]);
    ciq_json([
        'reset' => true,
        'orders_deleted' => $ordersDeleted->rowCount(),
        'positions_deleted' => $positionsDeleted->rowCount(),
    ]);
}

ciq_error('bad_request', 'unknown trading control action', 400);