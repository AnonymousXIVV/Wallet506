<?php
declare(strict_types=1);

use CIQ\Db;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

$user = AuthGuard::requireClient();
$id = trim((string)($_GET['order_id'] ?? ''));
$body = ciq_json_body();
if ($id === '') ciq_error('bad_request', 'order id is required', 400);

$pdo = Db::pdo();
$stmt = $pdo->prepare("SELECT * FROM orders WHERE id = :id AND user_id = :uid AND status IN ('Open','Partially Filled')");
$stmt->execute([':id' => $id, ':uid' => $user['id']]);
$old = $stmt->fetch();
if (!$old) ciq_error('not_found', 'editable open order not found', 404);

$qty = array_key_exists('quantity_minor', $body) ? filter_var($body['quantity_minor'], FILTER_VALIDATE_INT) : (int)$old['quantity_minor'];
$price = array_key_exists('limit_price_usd', $body) ? (float)$body['limit_price_usd'] : (float)$old['limit_price_usd'];
$tif = strtoupper(trim((string)($body['time_in_force'] ?? $old['time_in_force'])));
$allowed = ['GTC', 'IOC', 'FOK', 'GTD'];
if ($qty === false || $qty <= (int)$old['filled_quantity_minor'] || $price <= 0 || !in_array($tif, $allowed, true)) {
    ciq_error('bad_request', 'quantity, price, and time_in_force are invalid', 400);
}
$newId = Ulid::generate();
$now = gmdate('Y-m-d\TH:i:s\Z');
$expires = isset($body['expires_at']) && trim((string)$body['expires_at']) !== '' ? trim((string)$body['expires_at']) : $old['expires_at'];
$pdo->beginTransaction();
try {
    $pdo->prepare("UPDATE orders SET status='Canceled', cancel_reason='replaced', replaced_by_order_id=:new_id, updated_at=:now WHERE id=:id AND status IN ('Open','Partially Filled')")
        ->execute([':new_id'=>$newId,':now'=>$now,':id'=>$id]);
    $pdo->prepare("INSERT INTO orders (id,user_id,symbol,asset,side,order_type,quantity_minor,limit_price_usd,filled_quantity_minor,avg_fill_price_usd,status,created_at,updated_at,time_in_force,expires_at,client_order_id) VALUES (:id,:uid,:symbol,:asset,:side,'Limit',:qty,:price,:filled,:avg,'Open',:now,:now,:tif,:expires,:client)")
        ->execute([':id'=>$newId,':uid'=>$user['id'],':symbol'=>$old['symbol'],':asset'=>$old['asset'],':side'=>$old['side'],':qty'=>$qty,':price'=>$price,':filled'=>$old['filled_quantity_minor'],':avg'=>$old['avg_fill_price_usd'],':now'=>$now,':tif'=>$tif,':expires'=>$expires,':client'=>$body['client_order_id'] ?? null]);
    $pdo->commit();
} catch (\Throwable $e) {
    try { $pdo->rollBack(); } catch (\Throwable) {}
    throw $e;
}
ciq_json(['replaced'=>true,'old_order_id'=>$id,'order'=>['id'=>$newId,'status'=>'Open','quantity_minor'=>$qty,'limit_price_usd'=>$price,'time_in_force'=>$tif,'expires_at'=>$expires]], 201);