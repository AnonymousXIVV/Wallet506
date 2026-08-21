<?php
declare(strict_types=1);

/**
 * POST /api/client/withdrawals
 *
 * Submits a withdrawal request. The request is logged as Pending in the
 * withdrawals table and a matching Pending transaction is created for
 * audit-trail purposes. Balances are NOT modified — they are managed
 * exclusively by admins through the Balances panel.
 *
 * KYC-gated: Not Submitted / Failed / Under Review can't withdraw.
 *
 * Body:
 *   asset         string  required  USD | BTC | ETH | USDT
 *   amount_minor  int     required  > 0
 *   destination   string  required  1..200 chars (bank acct, wallet address)
 *   network       string  optional  e.g. 'ERC20', 'TRC20', 'SWIFT'  (max 40)
 *   note          string  optional  free-form, max 500
 *
 * 201: { withdrawal: { id, asset, amount_minor, status, ... } }
 * 400: invalid body
 * 409: KYC not approved
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\AdminNotify;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

const CIQ_W_ASSETS      = ['USD', 'BTC', 'ETH', 'USDT', 'CARD', 'SOL', 'BNB', 'DOGE', 'TRX', 'USDC', 'BCH', 'LINK'];
const CIQ_W_DEST_MAX    = 200;
const CIQ_W_NETWORK_MAX = 40;
const CIQ_W_NOTE_MAX    = 500;

$user = AuthGuard::requireClient();

if ($user['kyc_status'] !== 'Approved') {
    ciq_error(
        'kyc_required',
        sprintf('your KYC status is "%s" — withdrawals require Approved KYC', $user['kyc_status']),
        409
    );
}

$body = ciq_json_body();

$asset = strtoupper(trim((string)($body['asset'] ?? '')));
if (!in_array($asset, CIQ_W_ASSETS, true)) {
    ciq_error('bad_request', 'asset must be one of: ' . implode(', ', CIQ_W_ASSETS), 400);
}
if (!isset($body['amount_minor']) || !is_int($body['amount_minor']) || $body['amount_minor'] <= 0) {
    ciq_error('bad_request', 'amount_minor must be a positive integer', 400);
}
$amountMinor = (int)$body['amount_minor'];

$destination = trim((string)($body['destination'] ?? ''));
if ($destination === '' || mb_strlen($destination) > CIQ_W_DEST_MAX) {
    ciq_error('bad_request', 'destination is required (1..' . CIQ_W_DEST_MAX . ' chars)', 400);
}
$network = trim((string)($body['network'] ?? ''));
if ($network === '') $network = null;
if ($network !== null && mb_strlen($network) > CIQ_W_NETWORK_MAX) {
    ciq_error('bad_request', 'network exceeds ' . CIQ_W_NETWORK_MAX . ' characters', 400);
}
$note = trim((string)($body['note'] ?? ''));
if ($note === '') $note = null;
if ($note !== null && mb_strlen($note) > CIQ_W_NOTE_MAX) {
    ciq_error('bad_request', 'note exceeds ' . CIQ_W_NOTE_MAX . ' characters', 400);
}

$pdo  = Db::pdo();

// --- Block if any withdrawal is already Pending or Processing ---------------
// Balances are admin-managed, so we cannot ring-fence funds. Instead we
// prevent stacking requests: the client must wait for each withdrawal to
// reach a terminal state (Approved / Rejected / Cancelled) before submitting
// a new one.
$activeStmt = $pdo->prepare(
    "SELECT id, asset, amount_minor, status, created_at
       FROM withdrawals
      WHERE user_id = :uid
        AND status IN ('Pending', 'Processing')
      ORDER BY created_at DESC
      LIMIT 1"
);
$activeStmt->execute([':uid' => $user['id']]);
$active = $activeStmt->fetch();

if ($active) {
    ciq_error(
        'withdrawal_pending',
        sprintf(
            'you already have a %s withdrawal request in progress (ID: %s, asset: %s, submitted: %s). ' .
            'Please wait for it to be approved, rejected, or cancelled before submitting a new request.',
            strtolower((string)$active['status']),
            $active['id'],
            $active['asset'],
            $active['created_at']
        ),
        409
    );
}
// ----------------------------------------------------------------------------

// --- Per-client withdrawal limit enforcement --------------------------------
// Admins may set optional daily/monthly caps per user per asset.
// No row in withdrawal_limits → no cap → always allowed.
$limStmt = $pdo->prepare(
    'SELECT daily_minor, monthly_minor
       FROM withdrawal_limits
      WHERE user_id = :uid AND asset = :asset
      LIMIT 1'
);
$limStmt->execute([':uid' => $user['id'], ':asset' => $asset]);
$limits = $limStmt->fetch();

if ($limits) {
    $dayStart   = gmdate('Y-m-d\T00:00:00\Z');
    $monthStart = gmdate('Y-m-01\T00:00:00\Z');

    $usedStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount_minor), 0)
           FROM withdrawals
          WHERE user_id = :uid
            AND asset   = :asset
            AND status  IN ('Pending','Processing','Approved')
            AND created_at >= :since"
    );

    if ($limits['daily_minor'] !== null) {
        $usedStmt->execute([':uid' => $user['id'], ':asset' => $asset, ':since' => $dayStart]);
        $todayUsed = (int)$usedStmt->fetchColumn();
        if ($todayUsed + $amountMinor > (int)$limits['daily_minor']) {
            ciq_error(
                'limit_exceeded',
                sprintf(
                    'daily withdrawal limit for %s is %d (you have already used %d today)',
                    $asset, (int)$limits['daily_minor'], $todayUsed
                ),
                422
            );
        }
    }

    if ($limits['monthly_minor'] !== null) {
        $usedStmt->execute([':uid' => $user['id'], ':asset' => $asset, ':since' => $monthStart]);
        $monthUsed = (int)$usedStmt->fetchColumn();
        if ($monthUsed + $amountMinor > (int)$limits['monthly_minor']) {
            ciq_error(
                'limit_exceeded',
                sprintf(
                    'monthly withdrawal limit for %s is %d (you have already used %d this month)',
                    $asset, (int)$limits['monthly_minor'], $monthUsed
                ),
                422
            );
        }
    }
}
// ----------------------------------------------------------------------------

$now  = gmdate('Y-m-d\TH:i:s\Z');
$wid  = Ulid::generate();
$txId = Ulid::generate();
$desc = "Withdrawal request ($asset) → $destination" . ($network ? " [$network]" : '');

$pdo->beginTransaction();
try {
    // Audit transaction row (no balance deduction — balances are admin-managed).
    $pdo->prepare(
        "INSERT INTO transactions
            (id, user_id, type, asset, amount_minor, description, status, created_by, created_at)
         VALUES
            (:id, :uid, 'Withdraw', :asset, :amt, :desc, 'Pending', NULL, :now)"
    )->execute([
        ':id'    => $txId,
        ':uid'   => $user['id'],
        ':asset' => $asset,
        ':amt'   => -$amountMinor,
        ':desc'  => $desc,
        ':now'   => $now,
    ]);

    $pdo->prepare(
        "INSERT INTO withdrawals
            (id, user_id, asset, amount_minor, destination, network, note,
             status, hold_tx_id, created_at, updated_at)
         VALUES
            (:id, :uid, :asset, :amt, :dest, :net, :note,
             'Pending', :tx, :now, :now)"
    )->execute([
        ':id'    => $wid,
        ':uid'   => $user['id'],
        ':asset' => $asset,
        ':amt'   => $amountMinor,
        ':dest'  => $destination,
        ':net'   => $network,
        ':note'  => $note,
        ':tx'    => $txId,
        ':now'   => $now,
    ]);

    AuditLog::record([
        'action'         => 'client.withdrawal_request',
        'target_user_id' => $user['id'],
        'after'          => [
            'withdrawal_id' => $wid,
            'asset'         => $asset,
            'amount_minor'  => $amountMinor,
            'destination'   => $destination,
        ],
    ]);

    $pdo->commit();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}

// Fan out an admin notification.
AdminNotify::emitForUser(
    $user['id'],
    'withdrawal',
    "Withdrawal request from {$user['name']}",
    "{$asset} {$amountMinor} (minor) → {$destination}",
    'withdrawal',
    $wid
);

ciq_json([
    'withdrawal' => [
        'id'           => $wid,
        'asset'        => $asset,
        'amount_minor' => $amountMinor,
        'destination'  => $destination,
        'network'      => $network,
        'note'         => $note,
        'status'       => 'Pending',
        'hold_tx_id'   => $txId,
        'created_at'   => $now,
        'updated_at'   => $now,
    ],
], 201);
