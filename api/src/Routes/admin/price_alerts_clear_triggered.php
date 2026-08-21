<?php
declare(strict_types=1);

/**
 * DELETE /api/admin/users/{id}/price-alerts/triggered
 *
 * Bulk-removes all already-fired (triggered_at IS NOT NULL) price alert
 * history for one client in a single request.
 *
 * Authorization:
 *   Super Admin  — any user
 *   Office Manager — only users in their silo
 *   Others       — 403
 *
 * 200: { deleted_count: int, user_id: str }
 * 403: insufficient role or outside silo
 * 404: user not found
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;

$actor   = AuthGuard::requireAdmin();
$actorId = $actor['id'];
$role    = $actor['role'];

if (!in_array($role, ['Super Admin', 'Office Manager'], true)) {
    ciq_error('forbidden', 'only Super Admin and Office Manager may bulk-clear price alert history', 403);
}

$userId = trim((string)($_GET['user_id'] ?? ''));
if ($userId === '') {
    ciq_error('bad_request', 'user id is required', 400);
}

// Silo check — fetchVisibleUser returns null when OM can't see the user.
$user = UserAcl::fetchVisibleUser($actor, $userId);
if (!$user) {
    ciq_error('not_found', 'user not found', 404);
}

$pdo = Db::pdo();

// Count first so we can return a meaningful number and audit it.
$countStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM price_alerts
      WHERE user_id = :uid AND triggered_at IS NOT NULL'
);
$countStmt->execute([':uid' => $userId]);
$deletedCount = (int)$countStmt->fetchColumn();

if ($deletedCount > 0) {
    $pdo->prepare(
        'DELETE FROM price_alerts
          WHERE user_id = :uid AND triggered_at IS NOT NULL'
    )->execute([':uid' => $userId]);

    AuditLog::record([
        'action'         => 'admin.price_alerts_clear_triggered',
        'actor_admin_id' => $actorId,
        'actor_role'     => $role,
        'target_user_id' => $userId,
        'before'         => ['triggered_alerts_removed' => $deletedCount],
    ]);
}

ciq_json(['deleted_count' => $deletedCount, 'user_id' => $userId]);
