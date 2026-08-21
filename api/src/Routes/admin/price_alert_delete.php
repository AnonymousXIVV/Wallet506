<?php
declare(strict_types=1);

/**
 * DELETE /api/admin/price-alerts/{id}
 *
 * Removes a price alert on behalf of an admin.
 * Super Admin may delete any alert.
 * Office Manager may only delete alerts for users in their silo.
 *
 * 200: { deleted: true, alert_id: "..." }
 * 403: insufficient role or outside silo
 * 404: alert not found
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;

$actor   = AuthGuard::requireAdmin();
$actorId = $actor['id'];
$role    = $actor['role'];

if (!in_array($role, ['Super Admin', 'Office Manager'], true)) {
    ciq_error('forbidden', 'only Super Admin and Office Manager may delete price alerts', 403);
}

$alertId = trim((string)($_GET['alert_id'] ?? ''));
if ($alertId === '') {
    ciq_error('bad_request', 'alert id is required', 400);
}

$pdo = Db::pdo();

// Fetch alert and verify it exists.
$fetchStmt = $pdo->prepare(
    'SELECT id, user_id, asset, condition, target_usd, triggered_at
       FROM price_alerts
      WHERE id = :id
      LIMIT 1'
);
$fetchStmt->execute([':id' => $alertId]);
$alert = $fetchStmt->fetch();

if (!$alert) {
    ciq_error('not_found', 'price alert not found', 404);
}

// Silo check for Office Manager.
$owner = UserAcl::fetchVisibleUser($actor, (string)$alert['user_id']);
if (!$owner) {
    ciq_error('forbidden', 'alert belongs to a user outside your silo', 403);
}

$pdo->prepare('DELETE FROM price_alerts WHERE id = :id')
    ->execute([':id' => $alertId]);

AuditLog::record([
    'action'         => 'admin.price_alert_delete',
    'actor_admin_id' => $actorId,
    'actor_role'     => $role,
    'target_user_id' => (string)$alert['user_id'],
    'before'         => [
        'alert_id'    => $alertId,
        'asset'       => $alert['asset'],
        'condition'   => $alert['condition'],
        'target_usd'  => (float)$alert['target_usd'],
        'triggered_at'=> $alert['triggered_at'],
    ],
]);

ciq_json(['deleted' => true, 'alert_id' => $alertId]);
