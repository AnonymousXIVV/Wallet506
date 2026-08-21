<?php
declare(strict_types=1);

use CIQ\Db;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

AuthGuard::requireAdmin();
$pdo = Db::pdo();
$userId = trim((string)($_GET['user_id'] ?? ''));
$asset = strtoupper(trim((string)($_GET['asset'] ?? '')));
if ($userId === '') ciq_error('bad_request', 'user_id is required', 400);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare("SELECT * FROM trading_limits WHERE user_id=:uid AND (asset=:asset OR (:asset='' AND asset IS NULL)) ORDER BY asset");
    $stmt->execute([':uid'=>$userId, ':asset'=>$asset]);
    ciq_json(['limits'=>$stmt->fetchAll()]);
}

$body = ciq_json_body();
$now = gmdate('Y-m-d\TH:i:s\Z');
$existing = $pdo->prepare("SELECT id FROM trading_limits WHERE user_id=:uid AND (asset=:asset OR (:asset='' AND asset IS NULL)) LIMIT 1");
$existing->execute([':uid'=>$userId, ':asset'=>$asset]);
$existingId = $existing->fetchColumn();
$id = (string)($existingId ?: Ulid::generate());
$values = [
        ':id'=>$id, ':uid'=>$userId, ':asset'=>$asset !== '' ? $asset : null,
        ':max_order'=>isset($body['max_order_value_minor']) ? (int)$body['max_order_value_minor'] : null,
        ':max_positions'=>isset($body['max_open_positions']) ? (int)$body['max_open_positions'] : null,
        ':max_exposure'=>isset($body['max_exposure_usd']) ? (float)$body['max_exposure_usd'] : null,
        ':max_leverage'=>isset($body['max_leverage']) ? max(1, (float)$body['max_leverage']) : 1,
        ':enabled'=>array_key_exists('trading_enabled',$body) ? (int)(bool)$body['trading_enabled'] : 1,
        ':now'=>$now,
    ];
$sql = $existingId === false
    ? "INSERT INTO trading_limits (id,user_id,asset,max_order_value_minor,max_open_positions,max_exposure_usd,max_leverage,trading_enabled,created_at,updated_at) VALUES (:id,:uid,:asset,:max_order,:max_positions,:max_exposure,:max_leverage,:enabled,:now,:now)"
    : "UPDATE trading_limits SET max_order_value_minor=:max_order,max_open_positions=:max_positions,max_exposure_usd=:max_exposure,max_leverage=:max_leverage,trading_enabled=:enabled,updated_at=:now WHERE id=:id";
$pdo->prepare($sql)->execute($values);
ciq_json(['saved'=>true,'id'=>$id]);