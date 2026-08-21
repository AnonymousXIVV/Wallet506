<?php
declare(strict_types=1);

/**
 * GET /api/client/kyc
 *
 * Returns this user's KYC overview: current status, rejection reason (if any),
 * and every document they've uploaded with its review state and per-document
 * rejection reason. The bytes themselves are not returned; only metadata.
 *
 * 200: {
 *   kyc_status:           'Not Submitted'|'Under Review'|'Failed'|'Approved',
 *   kyc_rejection_reason: string|null,
 *   documents: [
 *     { id, kind, uploaded_at, reviewed_at, decision, rejection_reason }, ...
 *   ],
 *   kyc_profile: { first_name, last_name, dob, address, city, country, phone }
 * }
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$pdo  = Db::pdo();

$stmt = $pdo->prepare(
    'SELECT id, kind, uploaded_at, reviewed_at, decision, rejection_reason
       FROM kyc_documents
      WHERE user_id = :uid
      ORDER BY uploaded_at DESC, id DESC'
);
$stmt->execute([':uid' => $user['id']]);
$docs = $stmt->fetchAll();

ciq_json([
    'kyc_status'           => $user['kyc_status'],
    'kyc_rejection_reason' => $user['kyc_rejection_reason'] ?? null,
    'documents'            => $docs,
    'kyc_profile'          => [
        // Start the wizard with the account identity; saved KYC values win
        // once the client edits and submits this section.
        'first_name' => $user['kyc_first_name'] ?: (preg_split('/\s+/', trim((string)($user['name'] ?? '')), 2)[0] ?? null),
        'last_name'  => $user['kyc_last_name']  ?: (preg_split('/\s+/', trim((string)($user['name'] ?? '')), 2)[1] ?? null),
        'email'      => $user['email'] ?? null,
        'dob'        => $user['kyc_dob']         ?? null,
        'address'    => $user['kyc_address']     ?? null,
        'city'       => $user['kyc_city']        ?? null,
        'country'    => $user['kyc_country']     ?? null,
        'phone'      => $user['phone']            ?? null,
    ],
]);
