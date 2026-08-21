<?php
declare(strict_types=1);

/**
 * GET /api/client/price-alerts
 *
 * Returns the authenticated client's price alert rules, newest first.
 * By default returns only pending (untriggered) alerts.
 * Pass ?include_triggered=1 to include fired alerts too.
 *
 * 200: { alerts: [ { id, asset, condition, target_usd, note, triggered_at, created_at }, ... ] }
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$uid  = $user['id'];

$includeTriggered = !empty($_GET['include_triggered']);

$pdo = Db::pdo();

$sql = 'SELECT id, asset, condition, target_usd, note, triggered_at, created_at
          FROM price_alerts
         WHERE user_id = :uid'
     . ($includeTriggered ? '' : ' AND triggered_at IS NULL')
     . ' ORDER BY created_at DESC
         LIMIT 200';

$stmt = $pdo->prepare($sql);
$stmt->execute([':uid' => $uid]);
$rows = $stmt->fetchAll();

$alerts = array_map(static function (array $r): array {
    return [
        'id'           => $r['id'],
        'asset'        => $r['asset'],
        'condition'    => $r['condition'],
        'target_usd'   => (float)$r['target_usd'],
        'note'         => $r['note'],
        'triggered_at' => $r['triggered_at'],
        'created_at'   => $r['created_at'],
    ];
}, $rows);

ciq_json(['alerts' => $alerts]);
