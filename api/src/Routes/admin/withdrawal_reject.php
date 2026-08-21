<?php
declare(strict_types=1);

/**
 * POST /api/admin/withdrawals/{id}/reject
 *
 * Rejects a Pending or Processing withdrawal.
 * The withdrawals row is marked Rejected with decided_by / decided_at and the
 * admin's reason recorded as decision_note. The hold transaction is flipped
 * from Pending to Reversed for the audit trail.
 *
 * Balances are NOT touched — balance management is always done manually by
 * admins through the Balances panel. If the admin had already deducted the
 * client's balance in anticipation of this withdrawal they must credit it back
 * separately through that panel.
 *
 * Authorization: Super Admin and Office Manager only.
 *
 * Body (JSON):
 *   note  string  required (1..500) — reason shown to the client
 *
 * 200: { withdrawal: {...}, balances: {...} }
 * 400: missing reason
 * 403: insufficient role
 * 404: withdrawal not found or outside silo
 * 409: withdrawal is not Pending or Processing
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\AssetDivisors;
use CIQ\Lib\ClientNotify;
use CIQ\Lib\UserAcl;
use CIQ\Middleware\AuthGuard;

const CIQ_REJECT_NOTE_MAX = 500;

$actor = AuthGuard::requireAdmin();
if (!in_array($actor['role'], ['Super Admin', 'Office Manager'], true)) {
    ciq_error('forbidden', 'only Super Admin and Office Manager may decide withdrawals', 403);
}

$wid = trim((string)($_GET['withdrawal_id'] ?? ''));
if ($wid === '') {
    ciq_error('bad_request', 'withdrawal id is required', 400);
}

$body = ciq_json_body();
$note = trim((string)($body['note'] ?? ''));
if ($note === '' || mb_strlen($note) > CIQ_REJECT_NOTE_MAX) {
    ciq_error('bad_request', 'note is required (1..' . CIQ_REJECT_NOTE_MAX . ' chars)', 400);
}

$pdo = Db::pdo();
$pdo->beginTransaction();
try {
    $wStmt = $pdo->prepare(
        'SELECT id, user_id, asset, amount_minor, status, hold_tx_id
           FROM withdrawals WHERE id = :id LIMIT 1'
    );
    $wStmt->execute([':id' => $wid]);
    $w = $wStmt->fetch();
    if (!$w) {
        $pdo->rollBack();
        ciq_error('not_found', 'withdrawal not found', 404);
    }

    $user = UserAcl::fetchVisibleUser($actor, $w['user_id']);
    if (!$user) {
        $pdo->rollBack();
        ciq_error('not_found', 'withdrawal not found', 404);
    }

    if (!in_array($w['status'], ['Pending', 'Processing'], true)) {
        $pdo->rollBack();
        ciq_error('conflict', 'withdrawal status is ' . $w['status'] . '; only Pending or Processing may be rejected', 409);
    }

    $now    = gmdate('Y-m-d\TH:i:s\Z');
    $amount = (int)$w['amount_minor'];

    // Flip hold tx to Reversed (audit trail only — no balance change).
    if (!empty($w['hold_tx_id'])) {
        $pdo->prepare(
            "UPDATE transactions SET status = 'Reversed' WHERE id = :id AND user_id = :uid"
        )->execute([':id' => $w['hold_tx_id'], ':uid' => $w['user_id']]);
    }

    // Update the withdrawals row.
    $pdo->prepare(
        "UPDATE withdrawals
            SET status        = 'Rejected',
                decision_note = :note,
                decided_by    = :admin,
                decided_at    = :now,
                updated_at    = :now
          WHERE id = :id"
    )->execute([
        ':note'  => $note,
        ':admin' => $actor['id'],
        ':now'   => $now,
        ':id'    => $wid,
    ]);

    AuditLog::record([
        'action'         => 'admin.withdrawal_reject',
        'actor_admin_id' => $actor['id'],
        'actor_role'     => $actor['role'],
        'target_user_id' => $w['user_id'],
        'before'         => ['status' => $w['status']],
        'after'          => [
            'status'        => 'Rejected',
            'withdrawal_id' => $wid,
            'asset'         => $w['asset'],
            'amount_minor'  => $amount,
            'note'          => $note,
        ],
    ]);

    $pdo->commit();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}

// Send client notification (outside transaction).
$displayAmt = AssetDivisors::displayAmount((int)$w['amount_minor'], (string)$w['asset']);

ClientNotify::emit(
    $w['user_id'],
    'transaction',
    "❌ Withdrawal Rejected — Your withdrawal request of {$displayAmt} {$w['asset']} has been rejected. Reason: {$note} Please contact support if you have any questions."
);

// Build the response (current balances + the updated withdrawal row).
$row = $pdo->prepare(
    "SELECT w.*, u.name AS user_name, u.email AS user_email, d.name AS decided_by_name
       FROM withdrawals w
       JOIN users  u ON u.id = w.user_id
       LEFT JOIN admins d ON d.id = w.decided_by
      WHERE w.id = :id"
);
$row->execute([':id' => $wid]);
$updated = $row->fetch();
$updated['amount_minor'] = (int)$updated['amount_minor'];

$balStmt = $pdo->prepare(
    'SELECT fiat_minor, fiat_currency, btc_sat, eth_wei_e9, usdt_minor, card_minor, updated_at
       FROM balances WHERE user_id = :uid'
);
$balStmt->execute([':uid' => $w['user_id']]);
$bal = $balStmt->fetch();

ciq_json([
    'withdrawal' => $updated,
    'balances'   => [
        'fiat_minor'    => (int)$bal['fiat_minor'],
        'fiat_currency' => $bal['fiat_currency'],
        'btc_sat'       => (int)$bal['btc_sat'],
        'eth_wei_e9'    => (int)$bal['eth_wei_e9'],
        'usdt_minor'    => (int)$bal['usdt_minor'],
        'card_minor'    => (int)$bal['card_minor'],
        'updated_at'    => $bal['updated_at'],
    ],
]);
