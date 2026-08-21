<?php
declare(strict_types=1);

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$stmt = Db::pdo()->prepare(
    "SELECT created_at, trade_kind, from_asset, from_amount_minor, to_asset,
            to_amount_minor, rate, fee_minor, realized_pnl_minor, execution_result
       FROM trades WHERE user_id = :uid ORDER BY created_at ASC"
);
$stmt->execute([':uid'=>$user['id']]);
if (ob_get_level() > 0) ob_end_clean();
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="trading-statement.csv"');
$out = fopen('php://output', 'wb');
fputcsv($out, ['created_at','trade_kind','from_asset','from_amount_minor','to_asset','to_amount_minor','rate','fee_minor','realized_pnl_minor','execution_result']);
while ($row = $stmt->fetch()) fputcsv($out, $row);
fclose($out);
exit;