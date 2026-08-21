<?php
declare(strict_types=1);

/**
 * DELETE /api/admin/users/{id}/withdrawal-limits/{asset}
 *
 * Removes all withdrawal limits for a specific asset on a client.
 * After this the client can withdraw unlimited amounts of that asset.
 *
 * Authorization: Super Admin only.
 *
 * 200: { ok: true, asset: "USD" }
 * 403: insufficient role
 * 404: user or limit not found
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;

$actor = AuthGuard::requireAdmin();
if ($actor['role'] !== 'Super Admin') {
    ciq_error('forbidden', 'only Super Admin may delete withdrawal limits', 403);
}

$userId = trim((string)($_GET['user_id'] ?? ''));
$asset  = strtoupper(trim((string)($_GET['asset'] ?? '')));

if ($userId === '') ciq_error('bad_request', 'user id is required', 400);
if ($asset === '')  ciq_error('bad_request', 'asset is required', 400);

$validAssets = ['USD', 'BTC', 'ETH', 'USDT', 'CARD', 'SOL', 'BNB', 'DOGE', 'TRX', 'USDC', 'BCH', 'LINK'];
if (!in_array($asset, $validAssets, true)) {
    ciq_error('bad_request', 'asset must be one of: ' . implode(', ', $validAssets), 400);
}

$pdo  = Db::pdo();
$user = UserAcl::fetchVisibleUser($actor, $userId);
if (!$user) {
    ciq_error('not_found', 'user not found', 404);
}

$del = $pdo->prepare(
    'DELETE FROM withdrawal_limits WHERE user_id = :uid AND asset = :asset'
);
$del->execute([':uid' => $userId, ':asset' => $asset]);

if ($del->rowCount() === 0) {
    ciq_error('not_found', 'no withdrawal limit found for this user and asset', 404);
}

AuditLog::record([
    'action'         => 'admin.withdrawal_limit_remove',
    'actor_admin_id' => $actor['id'],
    'actor_role'     => $actor['role'],
    'target_user_id' => $userId,
    'after'          => ['asset' => $asset, 'removed' => true],
]);

ciq_json(['ok' => true, 'asset' => $asset]);
