<?php
declare(strict_types=1);

/**
 * POST /api/admin/staff/bulk-delete
 *
 * Body: { "ids": ["<id1>", "<id2>", ...] }
 *
 * Hard-deletes multiple staff accounts in a single transaction.
 * Each ID is validated individually — Super Admins and the caller's
 * own account are silently skipped (not counted as deleted).
 * All leads previously assigned to deleted staff are unassigned.
 *
 * Authorization: Super Admin only.
 *
 * 200: {
 *   deleted:          <int>,   // number actually removed
 *   leads_unassigned: <int>,
 *   skipped:          <int>,   // IDs that were not found / protected
 * }
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$actor = AuthGuard::requireAdmin();
if ($actor['role'] !== 'Super Admin') {
    ciq_error('forbidden', 'only Super Admin may bulk-delete staff accounts', 403);
}

$body = ciq_json_body();
$ids  = $body['ids'] ?? [];

if (!is_array($ids) || $ids === []) {
    ciq_error('bad_request', 'ids must be a non-empty array', 400);
}
if (count($ids) > 200) {
    ciq_error('bad_request', 'cannot delete more than 200 staff at once', 400);
}

// Sanitise: strings only, non-empty.
$ids = array_values(array_filter(array_map(
    static fn($v) => is_string($v) ? trim($v) : '',
    $ids
), static fn($v) => $v !== ''));

if ($ids === []) {
    ciq_error('bad_request', 'ids must contain valid string values', 400);
}

$pdo = Db::pdo();

// Fetch all requested records in one query.
$placeholders = implode(',', array_fill(0, count($ids), '?'));
$stmt = $pdo->prepare(
    "SELECT id, name, role, status FROM admins WHERE id IN ($placeholders)"
);
$stmt->execute($ids);
$found = $stmt->fetchAll();
$foundMap = [];
foreach ($found as $row) {
    $foundMap[$row['id']] = $row;
}

// Determine which IDs are actually deletable.
$toDelete = [];
$skipped  = 0;
foreach ($ids as $id) {
    $row = $foundMap[$id] ?? null;
    if (!$row) { $skipped++; continue; }                       // not found
    if ($row['role'] === 'Super Admin') { $skipped++; continue; } // protected role
    if ($id === $actor['id'])           { $skipped++; continue; } // can't self-delete
    $toDelete[] = $row;
}

if ($toDelete === []) {
    ciq_json(['deleted' => 0, 'leads_unassigned' => 0, 'skipped' => $skipped]);
}

$deleteIds   = array_column($toDelete, 'id');
$ph          = implode(',', array_fill(0, count($deleteIds), '?'));

$pdo->beginTransaction();
try {
    // Unassign leads from all deleted staff.
    $leadsUnassigned = 0;
    foreach ($deleteIds as $id) {
        $s = $pdo->prepare('UPDATE users SET agent_id = NULL WHERE agent_id = :id');
        $s->execute([':id' => $id]);
        $leadsUnassigned += $s->rowCount();
    }

    // NULL out all NO ACTION FK references across related tables.
    $noActionTables = [
        'UPDATE cards         SET issued_by      = NULL WHERE issued_by      IN (%s)',
        'UPDATE transactions  SET created_by     = NULL WHERE created_by     IN (%s)',
        'UPDATE kyc_documents SET reviewed_by    = NULL WHERE reviewed_by    IN (%s)',
        'UPDATE messages      SET agent_id       = NULL WHERE agent_id       IN (%s)',
        'UPDATE audit_log     SET actor_admin_id = NULL WHERE actor_admin_id IN (%s)',
    ];
    foreach ($noActionTables as $tpl) {
        $pdo->prepare(sprintf($tpl, $ph))->execute($deleteIds);
    }

    // Hard-delete all at once.
    $pdo->prepare("DELETE FROM admins WHERE id IN ($ph)")->execute($deleteIds);

    // Audit each deletion.
    foreach ($toDelete as $row) {
        AuditLog::record([
            'action'         => 'admin.staff_delete',
            'actor_admin_id' => $actor['id'],
            'actor_role'     => $actor['role'],
            'before'         => [
                'id'     => $row['id'],
                'name'   => $row['name'],
                'role'   => $row['role'],
                'status' => $row['status'],
                'bulk'   => true,
            ],
        ]);
    }

    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    throw $e;
}

ciq_json([
    'deleted'          => count($toDelete),
    'leads_unassigned' => $leadsUnassigned,
    'skipped'          => $skipped,
]);
