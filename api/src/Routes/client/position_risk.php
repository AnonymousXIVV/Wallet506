<?php
declare(strict_types=1);

/**
 * POST /api/client/positions/{position_id}/risk
 * Set or clear stop-loss and take-profit levels for an open position.
 */

use CIQ\Db;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$id = trim((string)($_GET['position_id'] ?? ''));
if ($id === '') ciq_error('bad_request', 'position id is required', 400);

$body = ciq_json_body();
$parse = static function (string $key) use ($body): ?float {
    if (!array_key_exists($key, $body) || $body[$key] === null || $body[$key] === '') {
        return null;
    }
    if (!is_numeric($body[$key]) || (float)$body[$key] <= 0) {
        ciq_error('bad_request', "$key must be a positive price or null", 400);
    }
    return (float)$body[$key];
};

$stop = $parse('stop_loss_price_usd');
$take = $parse('take_profit_price_usd');
$pdo = Db::pdo();
$stmt = $pdo->prepare(
    "UPDATE positions
        SET stop_loss_price_usd = :stop,
            take_profit_price_usd = :take,
            updated_at = :now
      WHERE id = :id AND user_id = :uid AND status = 'Open'"
);
$stmt->execute([
    ':stop' => $stop, ':take' => $take, ':now' => gmdate('Y-m-d\TH:i:s\Z'),
    ':id' => $id, ':uid' => $user['id'],
]);
if ($stmt->rowCount() === 0) ciq_error('not_found', 'open position not found', 404);

ciq_json([
    'position_id' => $id,
    'stop_loss_price_usd' => $stop,
    'take_profit_price_usd' => $take,
]);