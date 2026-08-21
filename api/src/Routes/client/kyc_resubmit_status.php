<?php
declare(strict_types=1);

/**
 * GET /api/client/kyc/resubmit
 *
 * Returns a structured checklist that drives the KYC resubmit UI.
 * Only meaningful when kyc_status is 'Failed'; other statuses get a
 * descriptive error so the frontend can redirect the user appropriately.
 *
 * For each of the four document slots (ID_FRONT, ID_BACK, SELFIE, POA)
 * we compute a status:
 *   "failed"  — a document was uploaded but marked Failed with a reason
 *   "pending" — uploaded and currently under review (no decision yet)
 *   "ok"      — uploaded and Approved (don't need to re-upload)
 *   "missing" — never uploaded
 *
 * `action` tells the UI what to do per slot:
 *   "replace" — re-upload required (status = failed)
 *   "upload"  — first upload required (status = missing)
 *   "none"    — no action needed (status = ok or pending)
 *
 * 200: {
 *   can_resubmit:    bool,
 *   kyc_status:      string,
 *   overall_reason:  string|null,
 *   checklist: [
 *     { kind, label, status, reason, action }, ...
 *   ]
 * }
 * 401: not authenticated
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$pdo  = Db::pdo();

// Pull the most recent document row for each kind.
$stmt = $pdo->prepare(
    "SELECT kind, decision, rejection_reason, reviewed_at
       FROM kyc_documents
      WHERE user_id = :uid
      ORDER BY uploaded_at DESC, id DESC"
);
$stmt->execute([':uid' => $user['id']]);
$rows = $stmt->fetchAll();

// Keep only the most-recent row per kind.
$byKind = [];
foreach ($rows as $row) {
    if (!isset($byKind[$row['kind']])) {
        $byKind[$row['kind']] = $row;
    }
}

$kindMeta = [
    'ID_FRONT' => 'ID (Front)',
    'ID_BACK'  => 'ID (Back)',
    'SELFIE'   => 'Selfie',
    'POA'      => 'Proof of Address',
];

$checklist = [];
foreach ($kindMeta as $kind => $label) {
    $doc = $byKind[$kind] ?? null;

    if ($doc === null) {
        $status = 'missing';
        $reason = null;
        $action = 'upload';
    } elseif ($doc['decision'] === 'Approved') {
        $status = 'ok';
        $reason = null;
        $action = 'none';
    } elseif ($doc['decision'] === 'Failed') {
        $status = 'failed';
        $reason = $doc['rejection_reason'];
        $action = 'replace';
    } else {
        // Uploaded but not yet reviewed.
        $status = 'pending';
        $reason = null;
        $action = 'none';
    }

    $checklist[] = compact('kind', 'label', 'status', 'reason', 'action');
}

$canResubmit = ($user['kyc_status'] === 'Failed');

ciq_json([
    'can_resubmit'   => $canResubmit,
    'kyc_status'     => $user['kyc_status'],
    'overall_reason' => $user['kyc_rejection_reason'] ?? null,
    'checklist'      => $checklist,
]);
