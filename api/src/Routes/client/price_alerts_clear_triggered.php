<?php
declare(strict_types=1);

/**
 * DELETE /api/client/price-alerts/triggered
 *
 * Removes all already-fired (triggered_at IS NOT NULL) price alerts for
 * the authenticated client — lets users self-service clear their history.
 *
 * 200: { deleted_count: int }
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$uid  = (string)$user['id'];

$pdo = Db::pdo();

// Count first so the response is informative.
$countStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM price_alerts
      WHERE user_id = :uid AND triggered_at IS NOT NULL'
);
$countStmt->execute([':uid' => $uid]);
$deletedCount = (int)$countStmt->fetchColumn();

if ($deletedCount > 0) {
    $pdo->prepare(
        'DELETE FROM price_alerts
          WHERE user_id = :uid AND triggered_at IS NOT NULL'
    )->execute([':uid' => $uid]);
}

ciq_json(['deleted_count' => $deletedCount]);
