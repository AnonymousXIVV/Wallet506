<?php
declare(strict_types=1);

/**
 * POST /api/client/kyc/resubmit
 *
 * Batch replacement of failed/missing KYC documents after a rejection.
 * Designed to be called from the guided resubmit flow — the UI shows only
 * the slots that need action (failed or missing) and the client uploads
 * replacements in one go.
 *
 * Only available when kyc_status = 'Failed'.
 *
 * Unlike PUT /api/client/kyc/{kind} (single-slot replace), this accepts
 * multiple files at once and validates that:
 *   1. The user's KYC is in Failed status.
 *   2. Every uploaded slot is either failed or missing — uploading a slot
 *      that is already Approved is rejected (that document is fine).
 *   3. At least one file is provided.
 *
 * Request: multipart/form-data
 *   Field names: id_front, id_back, selfie, poa  (any subset)
 *   Max per file: 8 MB
 *   MIME: image/jpeg, image/png, image/webp, application/pdf
 *
 * On success:
 *   - Old rows for replaced kinds are deleted.
 *   - New rows are inserted with NULL rejection_reason.
 *   - users.kyc_status is set to 'Under Review'.
 *   - users.kyc_rejection_reason is cleared (NULL).
 *   - Admins receive a notification.
 *
 * 200: {
 *   uploaded:   [{ id, kind, uploaded_at }, ...],
 *   kyc_status: 'Under Review'
 * }
 * 400: no files / bad field / file too large / wrong MIME / slot already Approved
 * 401: not authenticated
 * 403: account suspended/blocked
 * 409: kyc_status is not 'Failed' (use POST /api/client/kyc for first submission)
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

const CIQ_RESUBMIT_MAX_BYTES    = 8 * 1024 * 1024;
const CIQ_RESUBMIT_ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
const CIQ_RESUBMIT_KIND_MAP     = [
    'id_front' => 'ID_FRONT',
    'id_back'  => 'ID_BACK',
    'selfie'   => 'SELFIE',
    'poa'      => 'POA',
];

$user = AuthGuard::requireClient();

if ($user['kyc_status'] !== 'Failed') {
    $msg = match ($user['kyc_status']) {
        'Approved'     => 'KYC is already approved; contact support to update a document',
        'Under Review' => 'KYC is currently under review; wait for admin decision',
        default        => 'Use POST /api/client/kyc for your first submission',
    };
    ciq_error('wrong_status', $msg, 409);
}

if (empty($_FILES)) {
    ciq_error('bad_request', 'no files were uploaded', 400);
}

$userId = $user['id'];
$pdo    = Db::pdo();

// Load current document state so we can block re-upload of approved docs.
$docStmt = $pdo->prepare(
    "SELECT kind, id, storage_path, decision
       FROM kyc_documents
      WHERE user_id = :uid
      ORDER BY uploaded_at DESC, id DESC"
);
$docStmt->execute([':uid' => $userId]);
$existingRows = $docStmt->fetchAll();

// Keep most-recent per kind.
$currentDocs = [];
foreach ($existingRows as $row) {
    if (!isset($currentDocs[$row['kind']])) {
        $currentDocs[$row['kind']] = $row;
    }
}

// ── Validate every file BEFORE any disk I/O ────────────────────────────────
$accepted = [];
foreach ($_FILES as $field => $info) {
    if (!isset(CIQ_RESUBMIT_KIND_MAP[$field])) {
        ciq_error(
            'bad_request',
            "unknown field: $field (allowed: " . implode(', ', array_keys(CIQ_RESUBMIT_KIND_MAP)) . ")",
            400
        );
    }

    $dbKind = CIQ_RESUBMIT_KIND_MAP[$field];

    // Block replacing a slot that's already Approved.
    if (isset($currentDocs[$dbKind]) && $currentDocs[$dbKind]['decision'] === 'Approved') {
        ciq_error(
            'bad_request',
            "$field is already approved; only failed or missing documents can be replaced",
            400
        );
    }

    if (!is_array($info) || ($info['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $codes = [
            UPLOAD_ERR_INI_SIZE   => 'file exceeds server limit',
            UPLOAD_ERR_FORM_SIZE  => 'file exceeds form size limit',
            UPLOAD_ERR_PARTIAL    => 'file only partially uploaded',
            UPLOAD_ERR_NO_FILE    => 'no file uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'server temp dir missing',
            UPLOAD_ERR_CANT_WRITE => 'server failed to write file',
        ];
        $errMsg = $codes[$info['error'] ?? UPLOAD_ERR_NO_FILE] ?? 'upload error';
        ciq_error('bad_request', "$field: $errMsg", 400);
    }

    $size = (int)($info['size'] ?? 0);
    if ($size <= 0)                      { ciq_error('bad_request', "$field is empty", 400); }
    if ($size > CIQ_RESUBMIT_MAX_BYTES) { ciq_error('bad_request', "$field exceeds 8 MB", 400); }

    $tmp = (string)($info['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) {
        ciq_error('bad_request', "upload not received for $field", 400);
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($tmp) ?: 'application/octet-stream';
    if (!in_array($mime, CIQ_RESUBMIT_ALLOWED_MIME, true)) {
        ciq_error('bad_request', "$field has unsupported type: $mime", 400);
    }

    $ext = match ($mime) {
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    };

    $accepted[] = [
        'field'   => $field,
        'kind'    => $dbKind,
        'tmp'     => $tmp,
        'ext'     => $ext,
        'oldDoc'  => $currentDocs[$dbKind] ?? null,
    ];
}

// ── Move files to permanent storage BEFORE opening the transaction ─────────
$relDir = 'uploads/kyc/' . $userId;
$absDir = CIQ_STORAGE . '/' . $relDir;
if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
    ciq_error('internal_error', 'unable to create upload directory', 500);
}

$now        = gmdate('Y-m-d\TH:i:s\Z');
$movedFiles = [];
foreach ($accepted as &$file) {
    $docId   = Ulid::generate();
    $relPath = $relDir . '/' . $docId . '.' . $file['ext'];
    $absPath = CIQ_STORAGE . '/' . $relPath;

    if (!@move_uploaded_file($file['tmp'], $absPath)) {
        foreach ($movedFiles as $p) @unlink($p);
        ciq_error('internal_error', "failed to store {$file['kind']}", 500);
    }
    @chmod($absPath, 0640);
    $movedFiles[]     = $absPath;
    $file['docId']    = $docId;
    $file['relPath']  = $relPath;
    $file['absPath']  = $absPath;
}
unset($file);

// ── Atomic DB transaction ──────────────────────────────────────────────────
$uploaded = [];
$pdo->beginTransaction();
try {
    foreach ($accepted as $file) {
        // Remove the old document row for this kind if one exists.
        if ($file['oldDoc']) {
            $pdo->prepare('DELETE FROM kyc_documents WHERE id = :id')
                ->execute([':id' => $file['oldDoc']['id']]);
        }

        // Insert the new row with a clean rejection_reason.
        $pdo->prepare(
            'INSERT INTO kyc_documents (id, user_id, kind, storage_path, uploaded_at, rejection_reason)
             VALUES (:id, :uid, :kind, :path, :now, NULL)'
        )->execute([
            ':id'   => $file['docId'],
            ':uid'  => $userId,
            ':kind' => $file['kind'],
            ':path' => $file['relPath'],
            ':now'  => $now,
        ]);

        $uploaded[] = ['id' => $file['docId'], 'kind' => $file['kind'], 'uploaded_at' => $now];
    }

    // Reset status + clear overall rejection reason.
    $pdo->prepare(
        "UPDATE users
            SET kyc_status           = 'Under Review',
                kyc_rejection_reason = NULL,
                updated_at           = :now
          WHERE id = :id
            AND kyc_status = 'Failed'"
    )->execute([':now' => $now, ':id' => $userId]);

    AuditLog::record([
        'action'         => 'client.kyc_resubmit',
        'target_user_id' => $userId,
        'after'          => [
            'count'      => count($uploaded),
            'kinds'      => array_map(fn($u) => $u['kind'], $uploaded),
            'kyc_status' => 'Under Review',
        ],
    ]);

    $pdo->commit();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    foreach ($movedFiles as $p) @unlink($p);
    throw $e;
}

// ── Delete old files from disk AFTER the transaction is committed ──────────
foreach ($accepted as $file) {
    if ($file['oldDoc']) {
        $oldAbs = CIQ_STORAGE . '/' . $file['oldDoc']['storage_path'];
        if (is_file($oldAbs)) @unlink($oldAbs);
    }
}

// ── Notify admins ──────────────────────────────────────────────────────────
\CIQ\Lib\AdminNotify::emitForUser(
    $userId,
    'kyc',
    "KYC resubmitted by {$user['name']}",
    count($uploaded) . ' document(s) replaced after rejection; awaiting review',
    'kyc',
    $userId
);

ciq_json([
    'uploaded'   => $uploaded,
    'kyc_status' => 'Under Review',
]);
