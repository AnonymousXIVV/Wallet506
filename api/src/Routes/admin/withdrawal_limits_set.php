<?php
declare(strict_types=1);

/**
 * PUT /api/admin/users/{id}/withdrawal-limits
 *
 * Upserts a withdrawal limit for one asset on a specific client.
 * Pass null for either cap to remove that cap while keeping the other.
 * If both caps are null the row is deleted entirely (no limits for that asset).
 *
 * Authorization: Super Admin, Office Manager (silo check).
 * Team Leader and Agent: 403.
 *
 * Body (JSON):
 *   asset          string   required  USD | BTC | ETH | USDT | CARD
 *   daily_minor    int|null required  positive integer or null (removes daily cap)
 *   monthly_minor  int|null required  positive integer or null (removes monthly cap)
 *
 * 200: { limit: { asset, daily_minor, monthly_minor, updated_at } }
 * 400: invalid body
 * 403: insufficient role or outside silo
 * 404: user not found
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;

$actor = AuthGuard::requireAdmin();
if (!in_array($actor['role'], ['Super Admin', 'Office Manager'], true)) {
    ciq_error('forbidden', 'only Super Admin and Office Manager may set withdrawal limits', 403);
}

$userId = trim((string)($_GET['user_id'] ?? ''));
if ($userId === '') {
    ciq_error('bad_request', 'user id is required', 400);
}

$pdo  = Db::pdo();
$user = UserAcl::fetchVisibleUser($actor, $userId);
if (!$user) {
    ciq_error('not_found', 'user not found or outside your silo', 404);
}

$body  = ciq_json_body();
$asset = strtoupper(trim((string)($body['asset'] ?? '')));
$validAssets = ['USD', 'BTC', 'ETH', 'USDT', 'CARD', 'SOL', 'BNB', 'DOGE', 'TRX', 'USDC', 'BCH', 'LINK'];
if (!in_array($asset, $validAssets, true)) {
    ciq_error('bad_request', 'asset must be one of: ' . implode(', ', $validAssets), 400);
}

if (!array_key_exists('daily_minor', $body) || !array_key_exists('monthly_minor', $body)) {
    ciq_error('bad_request', 'daily_minor and monthly_minor are both required (use null to remove a cap)', 400);
}

$daily   = $body['daily_minor'];
$monthly = $body['monthly_minor'];

if ($daily !== null) {
    if (!is_int($daily) || $daily <= 0) {
        ciq_error('bad_request', 'daily_minor must be a positive integer or null', 400);
    }
}
if ($monthly !== null) {
    if (!is_int($monthly) || $monthly <= 0) {
        ciq_error('bad_request', 'monthly_minor must be a positive integer or null', 400);
    }
}
if ($daily !== null && $monthly !== null && $daily > $monthly) {
    ciq_error('bad_request', 'daily_minor cannot exceed monthly_minor', 400);
}

$now = gmdate('Y-m-d\TH:i:s\Z');

$pdo->beginTransaction();
try {
    if ($daily === null && $monthly === null) {
        // Both caps removed — delete the row entirely.
        $pdo->prepare(
            'DELETE FROM withdrawal_limits WHERE user_id = :uid AND asset = :asset'
        )->execute([':uid' => $userId, ':asset' => $asset]);

        AuditLog::record([
            'action'         => 'admin.withdrawal_limit_remove',
            'actor_admin_id' => $actor['id'],
            'actor_role'     => $actor['role'],
            'target_user_id' => $userId,
            'after'          => ['asset' => $asset, 'removed' => true],
        ]);

        $pdo->commit();
        ciq_json([
            'limit' => [
                'asset'         => $asset,
                'daily_minor'   => null,
                'monthly_minor' => null,
                'updated_at'    => $now,
            ],
        ]);
    }

    // Upsert the row.
    $pdo->prepare(
        "INSERT INTO withdrawal_limits (user_id, asset, daily_minor, monthly_minor, updated_at, updated_by)
         VALUES (:uid, :asset, :daily, :monthly, :now, :by)
         ON CONFLICT(user_id, asset) DO UPDATE SET
             daily_minor   = excluded.daily_minor,
             monthly_minor = excluded.monthly_minor,
             updated_at    = excluded.updated_at,
             updated_by    = excluded.updated_by"
    )->execute([
        ':uid'     => $userId,
        ':asset'   => $asset,
        ':daily'   => $daily,
        ':monthly' => $monthly,
        ':now'     => $now,
        ':by'      => $actor['id'],
    ]);

    AuditLog::record([
        'action'         => 'admin.withdrawal_limit_set',
        'actor_admin_id' => $actor['id'],
        'actor_role'     => $actor['role'],
        'target_user_id' => $userId,
        'after'          => [
            'asset'         => $asset,
            'daily_minor'   => $daily,
            'monthly_minor' => $monthly,
        ],
    ]);

    $pdo->commit();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}

ciq_json([
    'limit' => [
        'asset'         => $asset,
        'daily_minor'   => $daily,
        'monthly_minor' => $monthly,
        'updated_at'    => $now,
        'updated_by'    => $actor['id'],
    ],
]);
