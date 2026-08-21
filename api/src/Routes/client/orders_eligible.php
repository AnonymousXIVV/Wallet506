<?php
declare(strict_types=1);

/**
 * GET /api/client/orders/eligible
 * Returns open limit orders whose current market price crosses the limit.
 */

use CIQ\Db;
use CIQ\Lib\Pricing;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$stmt = Db::pdo()->prepare(
    "SELECT id, asset, side, quantity_minor, limit_price_usd
       FROM orders
      WHERE user_id = :uid AND status = 'Open' AND order_type = 'Limit'
      ORDER BY created_at ASC"
);
$stmt->execute([':uid' => $user['id']]);
$eligible = [];
foreach ($stmt->fetchAll() as $order) {
    try {
        $price = Pricing::usdPrice((string)$order['asset']);
    } catch (\Throwable) {
        continue;
    }
    $limit = (float)$order['limit_price_usd'];
    $isBuy = (string)$order['side'] === 'Buy';
    if (($isBuy && $price <= $limit) || (!$isBuy && $price >= $limit)) {
        $order['market_price_usd'] = $price;
        $eligible[] = $order;
    }
}
ciq_json(['orders' => $eligible]);