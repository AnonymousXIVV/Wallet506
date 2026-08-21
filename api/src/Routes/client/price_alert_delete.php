<?php
declare(strict_types=1);

/**
 * DELETE /api/client/price-alerts/{id}
 *
 * Removes a price alert owned by the authenticated client.
 * Works for both pending and already-triggered alerts.
 *
 * 200: { deleted: true, alert_id: "..." }
 * 404: alert not found or does not belong to this user
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user    = AuthGuard::requireClient();
$uid     = $user['id'];
$alertId = trim((string)($_GET['alert_id'] ?? ''));

if ($alertId === '') {
    ciq_error('bad_request', 'alert id is required', 400);
}

$pdo = Db::pdo();

$del = $pdo->prepare(
    'DELETE FROM price_alerts WHERE id = :id AND user_id = :uid'
);
$del->execute([':id' => $alertId, ':uid' => $uid]);

if ($del->rowCount() === 0) {
    ciq_error('not_found', 'price alert not found', 404);
}

ciq_json(['deleted' => true, 'alert_id' => $alertId]);
