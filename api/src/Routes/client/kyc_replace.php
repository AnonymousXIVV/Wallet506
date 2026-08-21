<?php
declare(strict_types=1);

/**
 * PUT /api/client/kyc/{kind}
 *
 * Replaces a single KYC document without requiring the client to resubmit
 * all their documents. Useful when one document is rejected (e.g. blurry
 * selfie) while others are fine.
 *
 * {kind} must be one of: id_front, id_back, selfie, poa
 *
 * Request: multipart/form-data with a single file field named "file".
 *
 * Behaviour:
 *  - If a document of this kind already exists, the old file is removed from
 *    disk and the DB row is replaced in one atomic transaction.
 *  - If no document of this kind exists yet, a new row is inserted (same as
 *    a normal submit for just this one kind).
 *  - kyc_status is set to 'Under Review' if it was 'Not Submitted', 'Failed',
 *    or already 'Under Review'. 'Approved' status blocks re-upload (admin
 *    must revoke first).
 *  - File I/O happens BEFORE the transaction so the write lock is held only
 *    for the fast DB operations.
 *
 * 200: { document: { id, kind, uploaded_at }, kyc_status: 'Under Review' }
 * 400: missing file / wrong field name / too large / unsupported type / bad kind
 * 401: not authenticated
 * 403: account suspended
 * 409: KYC already Approved
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

const CIQ_KYC_REPLACE_MAX_BYTES   = 8 * 1024 * 1024;
const CIQ_KYC_REPLACE_ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
const CIQ_KYC_REPLACE_KIND_MAP    = [
    'id_front' => 'ID_FRONT',
    'id_back'  => 'ID_BACK',
    'selfie'   => 'SELFIE',
    'poa'      => 'POA',
];

$user    = AuthGuard::requireClient();
$rawKind = trim((string)($_GET['kind'] ?? ''));

if (!isset(CIQ_KYC_REPLACE_KIND_MAP[$rawKind])) {
    ciq_error(
        'bad_request',
        'kind must be one of: ' . implode(', ', array_keys(CIQ_KYC_REPLACE_KIND_MAP)),
        400
    );
}

$dbKind = CIQ_KYC_REPLACE_KIND_MAP[$rawKind];

if ($user['kyc_status'] === 'Approved') {
    ciq_error('already_approved', 'KYC is already approved; contact support to update a document', 409);
}

// ── Validate the uploaded file ─────────────────────────────────────────────
if (empty($_FILES) || !isset($_FILES['file'])) {
    ciq_error('bad_request', 'a file field named "file" is required', 400);
}

$info = $_FILES['file'];
if (!is_array($info) || ($info['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $codes = [
        UPLOAD_ERR_INI_SIZE   => 'file exceeds server upload limit',
        UPLOAD_ERR_FORM_SIZE  => 'file exceeds form size limit',
        UPLOAD_ERR_PARTIAL    => 'file was only partially uploaded',
        UPLOAD_ERR_NO_FILE    => 'no file was uploaded',
        UPLOAD_ERR_NO_TMP_DIR => 'server temporary directory missing',
        UPLOAD_ERR_CANT_WRITE => 'server failed to write file',
    ];
    $msg = $codes[$info['error'] ?? UPLOAD_ERR_NO_FILE] ?? 'upload failed';
    ciq_error('bad_request', $msg, 400);
}

$size = (int)($info['size'] ?? 0);
if ($size <= 0)                        { ciq_error('bad_request', 'file is empty', 400); }
if ($size > CIQ_KYC_REPLACE_MAX_BYTES) { ciq_error('bad_request', 'file exceeds 8 MB', 400); }

$tmp = (string)($info['tmp_name'] ?? '');
if (!is_uploaded_file($tmp)) {
    ciq_error('bad_request', 'file upload not received', 400);
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime  = $finfo->file($tmp) ?: 'application/octet-stream';
if (!in_array($mime, CIQ_KYC_REPLACE_ALLOWED_MIME, true)) {
    ciq_error('bad_request', "unsupported file type: $mime (allowed: jpeg, png, webp, pdf)", 400);
}

$ext = match ($mime) {
    'image/jpeg'      => 'jpg',
    'image/png'       => 'png',
    'image/webp'      => 'webp',
    'application/pdf' => 'pdf',
};

// ── Look up any existing document of this kind ─────────────────────────────
$userId = $user['id'];
$pdo    = Db::pdo();

$existing = $pdo->prepare(
    'SELECT id, storage_path FROM kyc_documents
      WHERE user_id = :uid AND kind = :kind
      ORDER BY uploaded_at DESC, id DESC
      LIMIT 1'
);
$existing->execute([':uid' => $userId, ':kind' => $dbKind]);
$oldDoc = $existing->fetch();

// ── Move new file to permanent storage BEFORE opening the transaction ──────
$relDir = 'uploads/kyc/' . $userId;
$absDir = CIQ_STORAGE . '/' . $relDir;
if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
    ciq_error('internal_error', 'unable to create upload directory', 500);
}

$newDocId  = Ulid::generate();
$relPath   = $relDir . '/' . $newDocId . '.' . $ext;
$absPath   = CIQ_STORAGE . '/' . $relPath;

if (!@move_uploaded_file($tmp, $absPath)) {
    ciq_error('internal_error', 'failed to store uploaded file', 500);
}
@chmod($absPath, 0640);

$now = gmdate('Y-m-d\TH:i:s\Z');

// ── Atomic DB transaction: remove old row, insert new row ──────────────────
$pdo->beginTransaction();
try {
    // Delete the old document row (if any).
    if ($oldDoc) {
        $pdo->prepare('DELETE FROM kyc_documents WHERE id = :id')
            ->execute([':id' => $oldDoc['id']]);
    }

    // Insert the new document row — rejection_reason starts NULL since the
    // client just fixed this document.
    $pdo->prepare(
        'INSERT INTO kyc_documents (id, user_id, kind, storage_path, uploaded_at, rejection_reason)
         VALUES (:id, :uid, :kind, :path, :now, NULL)'
    )->execute([
        ':id'   => $newDocId,
        ':uid'  => $userId,
        ':kind' => $dbKind,
        ':path' => $relPath,
        ':now'  => $now,
    ]);

    // Reset status to Under Review (covers Failed and Not Submitted cases).
    $pdo->prepare(
        "UPDATE users
            SET kyc_status = 'Under Review', updated_at = :now
          WHERE id = :id
            AND kyc_status IN ('Not Submitted', 'Under Review', 'Failed')"
    )->execute([':now' => $now, ':id' => $userId]);

    AuditLog::record([
        'action'         => 'client.kyc_replace',
        'target_user_id' => $userId,
        'before'         => $oldDoc ? ['replaced_doc_id' => $oldDoc['id'], 'kind' => $dbKind] : null,
        'after'          => ['doc_id' => $newDocId, 'kind' => $dbKind, 'kyc_status' => 'Under Review'],
    ]);

    $pdo->commit();
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    // Remove the newly moved file since the DB step failed.
    @unlink($absPath);
    throw $e;
}

// ── Delete the old file from disk now that the DB is consistent ────────────
// Done after commit so we never delete the old file before the new record is
// safely committed — a crash between commit and unlink just leaves an orphan
// file, which is recoverable. The reverse order would lose the old file.
if ($oldDoc) {
    $oldAbsPath = CIQ_STORAGE . '/' . $oldDoc['storage_path'];
    if (is_file($oldAbsPath)) {
        @unlink($oldAbsPath);
    }
}

// Notify admins that a document was replaced.
\CIQ\Lib\AdminNotify::emitForUser(
    $userId,
    'kyc',
    "KYC document replaced by {$user['name']}",
    ucfirst(str_replace('_', ' ', $rawKind)) . ' was re-uploaded; awaiting review',
    'kyc',
    $userId
);

ciq_json([
    'document'   => ['id' => $newDocId, 'kind' => $dbKind, 'uploaded_at' => $now],
    'kyc_status' => 'Under Review',
]);
