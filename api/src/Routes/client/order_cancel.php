<?php
declare(strict_types=1);

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$id = trim((string)($_GET['order_id'] ?? ''));
if ($id === '') ciq_error('bad_request', 'order id is required', 400);

$stmt = Db::pdo()->prepare(
    "UPDATE orders SET status = 'Canceled', updated_at = :now
       WHERE id = :id AND user_id = :uid AND status = 'Open'"
);
$stmt->execute([':id' => $id, ':uid' => $user['id'], ':now' => gmdate('Y-m-d\TH:i:s\Z')]);
if ($stmt->rowCount() === 0) ciq_error('not_found', 'open order not found', 404);
ciq_json(['canceled' => true, 'order_id' => $id]);