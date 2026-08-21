<?php
declare(strict_types=1);

/**
 * Always-on simulated exchange worker.
 *
 * Run from cron or a long-lived process:
 *   php api/src/Jobs/trading_worker.php --once
 *   php api/src/Jobs/trading_worker.php --loop
 *
 * The worker is deliberately idempotent: it only claims Open rows inside
 * BEGIN IMMEDIATE and records every fill separately.
 */

require dirname(__DIR__) . '/Bootstrap.php';

use CIQ\Db;
use CIQ\Lib\ClientNotify;
use CIQ\Lib\Pricing;
use CIQ\Ulid;

final class TradingWorker
{
    public static function runOnce(): array
    {
        $pdo = Db::pdo();
        $result = ['expired' => 0, 'filled' => 0, 'triggered' => 0, 'errors' => 0];
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $expire = $pdo->prepare(
            "UPDATE orders SET status = 'Expired', cancel_reason = 'expired', updated_at = :now
              WHERE status = 'Open' AND expires_at IS NOT NULL AND expires_at <= :now"
        );
        $expire->execute([':now' => $now]);
        $result['expired'] = $expire->rowCount();

        $orders = $pdo->query(
            "SELECT * FROM orders WHERE status = 'Open' AND order_type = 'Limit'
             ORDER BY created_at ASC LIMIT 100"
        )->fetchAll();
        foreach ($orders as $order) {
            try {
                $price = Pricing::usdPrice((string)$order['asset']);
                $eligible = ((string)$order['side'] === 'Buy')
                    ? $price <= (float)$order['limit_price_usd']
                    : $price >= (float)$order['limit_price_usd'];
                if (!$eligible) continue;
                if (self::fillOrder($pdo, $order, $price)) $result['filled']++;
            } catch (\Throwable) {
                $result['errors']++;
            }
        }

        $positions = $pdo->query(
            "SELECT * FROM positions
              WHERE status = 'Open'
                AND (stop_loss_price_usd IS NOT NULL OR take_profit_price_usd IS NOT NULL)
              ORDER BY updated_at ASC LIMIT 100"
        )->fetchAll();
        foreach ($positions as $position) {
            try {
                $price = Pricing::usdPrice((string)$position['asset']);
                $short = strtolower((string)$position['side']) === 'short';
                $stop = $position['stop_loss_price_usd'] !== null
                    && ($short ? $price >= (float)$position['stop_loss_price_usd'] : $price <= (float)$position['stop_loss_price_usd']);
                $take = $position['take_profit_price_usd'] !== null
                    && ($short ? $price <= (float)$position['take_profit_price_usd'] : $price >= (float)$position['take_profit_price_usd']);
                if (($stop || $take) && self::closePosition($pdo, $position, $price, $stop ? 'stop_loss' : 'take_profit')) {
                    $result['triggered']++;
                }
            } catch (\Throwable) {
                $result['errors']++;
            }
        }
        return $result;
    }

    private static function fillOrder(PDO $pdo, array $order, float $price): bool
    {
        $remaining = (int)$order['quantity_minor'] - (int)$order['filled_quantity_minor'];
        if ($remaining <= 0) return false;
        $ratio = max(0.01, min(1.0, (float)(getenv('CIQ_FILL_RATIO') ?: '1')));
        $quantity = max(1, (int)floor($remaining * $ratio));
        $asset = (string)$order['asset'];
        $side = (string)$order['side'];
        $scale = 10 ** Pricing::decimals($asset);
        $quote = (int)floor(($quantity / $scale) * $price * 100);
        $fee = (int)floor($quote * 0.001);
        $from = $side === 'Buy' ? 'USD' : $asset;
        $to = $side === 'Buy' ? $asset : 'USD';
        $fromAmount = $side === 'Buy' ? $quote + $fee : $quantity;
        $toAmount = $side === 'Buy' ? $quantity : max(0, $quote - $fee);
        $fromCol = Pricing::balanceColumn($from);
        $toCol = Pricing::balanceColumn($to);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $bal = $pdo->prepare("SELECT $fromCol AS available FROM balances WHERE user_id = :uid");
            $bal->execute([':uid' => $order['user_id']]);
            $row = $bal->fetch();
            if (!$row || (int)$row['available'] < $fromAmount) {
                $pdo->prepare("UPDATE orders SET status = 'Rejected', cancel_reason = 'insufficient_funds', updated_at = :now WHERE id = :id AND status = 'Open'")
                    ->execute([':now' => $now, ':id' => $order['id']]);
                $pdo->commit();
                ClientNotify::emit((string)$order['user_id'], 'warning', "Order {$order['id']} rejected: insufficient funds.");
                return false;
            }
            $upd = $pdo->prepare("UPDATE balances SET $fromCol = $fromCol - :from_amt, $toCol = $toCol + :to_amt, updated_at = :now WHERE user_id = :uid AND $fromCol >= :check");
            $upd->execute([':from_amt' => $fromAmount, ':to_amt' => $toAmount, ':now' => $now, ':uid' => $order['user_id'], ':check' => $fromAmount]);
            if ($upd->rowCount() !== 1) throw new RuntimeException('balance changed');
            $tradeId = Ulid::generate();
            $debit = Ulid::generate();
            $credit = Ulid::generate();
            $desc = "Limit order {$side} {$asset} @ " . number_format($price, 8, '.', '');
            $tx = $pdo->prepare("INSERT INTO transactions (id,user_id,type,asset,amount_minor,description,status,created_at) VALUES (:id,:uid,'Trade',:asset,:amount,:description,'Completed',:now)");
            $tx->execute([':id'=>$debit,':uid'=>$order['user_id'],':asset'=>$from,':amount'=>-$fromAmount,':description'=>$desc,':now'=>$now]);
            $tx->execute([':id'=>$credit,':uid'=>$order['user_id'],':asset'=>$to,':amount'=>$toAmount,':description'=>$desc,':now'=>$now]);
            $pdo->prepare("INSERT INTO trades (id,user_id,from_asset,from_amount_minor,to_asset,to_amount_minor,rate,from_price_usd,to_price_usd,debit_tx_id,credit_tx_id,execution_result,pnl_bps,trade_kind,position_id,fee_minor,created_at) VALUES (:id,:uid,:fa,:fam,:ta,:tam,:rate,:fp,:tp,:debit,:credit,'limit',0,'open',:position,:fee,:now)")
                ->execute([':id'=>$tradeId,':uid'=>$order['user_id'],':fa'=>$from,':fam'=>$fromAmount,':ta'=>$to,':tam'=>$toAmount,':rate'=>$side==='Buy'?1/$price:$price,':fp'=>$side==='Buy'?1:$price,':tp'=>$side==='Buy'?$price:1,':debit'=>$debit,':credit'=>$credit,':position'=>null,':fee'=>$fee,':now'=>$now]);
            $positionSide = $side === 'Buy' ? 'Long' : 'Short';
            $positionId = Ulid::generate();
            $leverage = max(1.0, (float)($order['leverage'] ?? 1));
            $margin = (int)ceil(($quote / $leverage) + $fee);
            $existingPosition = $pdo->prepare("SELECT id, quantity_minor, entry_price_usd, margin_reserved_minor FROM positions WHERE user_id=:uid AND asset=:asset AND side=:side AND status='Open' ORDER BY created_at ASC LIMIT 1");
            $existingPosition->execute([':uid'=>$order['user_id'],':asset'=>$asset,':side'=>$positionSide]);
            $openPosition = $existingPosition->fetch();
            if ($openPosition) {
                $positionId = (string)$openPosition['id'];
                $combinedQty = (int)$openPosition['quantity_minor'] + $quantity;
                $weightedEntry = (((int)$openPosition['quantity_minor'] * (float)$openPosition['entry_price_usd']) + ($quantity * $price)) / $combinedQty;
                $pdo->prepare("UPDATE positions SET quantity_minor=:qty,initial_quantity_minor=initial_quantity_minor+:added,entry_price_usd=:entry,current_price_usd=:current,margin_reserved_minor=margin_reserved_minor+:margin,updated_at=:now WHERE id=:id")
                    ->execute([':qty'=>$combinedQty,':added'=>$quantity,':entry'=>$weightedEntry,':current'=>$price,':margin'=>$margin,':now'=>$now,':id'=>$positionId]);
            } else {
                $pdo->prepare("INSERT INTO positions (id,user_id,symbol,asset,side,quantity_minor,initial_quantity_minor,entry_price_usd,current_price_usd,leverage,margin_reserved_minor,status,created_at,updated_at) VALUES (:id,:uid,:symbol,:asset,:side,:qty,:qty,:entry,:entry,:leverage,:margin,'Open',:now,:now)")
                    ->execute([':id'=>$positionId,':uid'=>$order['user_id'],':symbol'=>$asset.'USD',':asset'=>$asset,':side'=>$positionSide,':qty'=>$quantity,':entry'=>$price,':leverage'=>$leverage,':margin'=>$margin,':now'=>$now]);
            }
            $pdo->prepare("UPDATE trades SET position_id = :position WHERE id = :id")->execute([':position'=>$positionId,':id'=>$tradeId]);
            $newFilled = (int)$order['filled_quantity_minor'] + $quantity;
            $status = $newFilled >= (int)$order['quantity_minor'] ? 'Filled' : 'Partially Filled';
            $pdo->prepare("UPDATE orders SET filled_quantity_minor=:filled, avg_fill_price_usd=CASE WHEN avg_fill_price_usd IS NULL THEN :price ELSE ((avg_fill_price_usd * (filled_quantity_minor)) + (:price * :quantity)) / :newfilled END, fee_minor=fee_minor+:fee, status=:status, position_id=:position, fill_trade_id=:trade, updated_at=:now WHERE id=:id AND status='Open'")
                ->execute([':filled'=>$newFilled,':price'=>$price,':quantity'=>$quantity,':newfilled'=>$newFilled,':fee'=>$fee,':status'=>$status,':position'=>$positionId,':trade'=>$tradeId,':now'=>$now,':id'=>$order['id']]);
            $pdo->prepare("INSERT INTO order_fills (id,order_id,user_id,quantity_minor,fill_price_usd,fee_minor,trade_id,created_at) VALUES (:id,:order,:uid,:qty,:price,:fee,:trade,:now)")
                ->execute([':id'=>Ulid::generate(),':order'=>$order['id'],':uid'=>$order['user_id'],':qty'=>$quantity,':price'=>$price,':fee'=>$fee,':trade'=>$tradeId,':now'=>$now]);
            $pdo->commit();
            ClientNotify::emit((string)$order['user_id'], $status === 'Filled' ? 'info' : 'warning', "Order {$order['id']} {$status}.");
            return true;
        } catch (\Throwable $e) {
            try { $pdo->rollBack(); } catch (\Throwable) {}
            throw $e;
        }
    }

    private static function closePosition(PDO $pdo, array $position, float $price, string $reason): bool
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $asset = (string)$position['asset'];
        $qty = (int)$position['quantity_minor'];
        if ($qty <= 0) return false;
        $scale = 10 ** Pricing::decimals($asset);
        $proceeds = (int)floor(($qty / $scale) * $price * 100);
        $entry = (int)floor(($qty / $scale) * (float)$position['entry_price_usd'] * 100);
        $short = strtolower((string)$position['side']) === 'short';
        $fee = (int)floor($proceeds * 0.001);
        $pnl = (($short ? $proceeds + $fee : $proceeds - $fee) - $entry) * ($short ? -1 : 1);
        $from = $short ? 'USD' : $asset;
        $to = $short ? $asset : 'USD';
        $fromAmount = $short ? $proceeds + $fee : $qty;
        $toAmount = $short ? $qty : max(0, $proceeds - $fee);
        $fromCol = Pricing::balanceColumn($from);
        $toCol = Pricing::balanceColumn($to);
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $up = $pdo->prepare("UPDATE balances SET $fromCol=$fromCol-:from_amt,$toCol=$toCol+:to_amt,updated_at=:now WHERE user_id=:uid AND $fromCol>=:check");
            $up->execute([':from_amt'=>$fromAmount,':to_amt'=>$toAmount,':now'=>$now,':uid'=>$position['user_id'],':check'=>$fromAmount]);
            if ($up->rowCount() !== 1) throw new RuntimeException('trigger settlement lacks funds');
            $trade = Ulid::generate(); $debit=Ulid::generate(); $credit=Ulid::generate();
            $desc = ucfirst(str_replace('_',' ',$reason)) . " for {$asset} position";
            $tx=$pdo->prepare("INSERT INTO transactions (id,user_id,type,asset,amount_minor,description,status,created_at) VALUES (:id,:uid,'Trade',:asset,:amount,:description,'Completed',:now)");
            $tx->execute([':id'=>$debit,':uid'=>$position['user_id'],':asset'=>$from,':amount'=>-$fromAmount,':description'=>$desc,':now'=>$now]);
            $tx->execute([':id'=>$credit,':uid'=>$position['user_id'],':asset'=>$to,':amount'=>$toAmount,':description'=>$desc,':now'=>$now]);
            $pdo->prepare("INSERT INTO trades (id,user_id,from_asset,from_amount_minor,to_asset,to_amount_minor,rate,from_price_usd,to_price_usd,debit_tx_id,credit_tx_id,execution_result,pnl_bps,trade_kind,position_id,fee_minor,realized_pnl_minor,created_at) VALUES (:id,:uid,:fa,:fam,:ta,:tam,:rate,:fp,:tp,:debit,:credit,:result,:pnlbps,'close',:pos,:fee,:pnl,:now)")
                ->execute([':id'=>$trade,':uid'=>$position['user_id'],':fa'=>$from,':fam'=>$fromAmount,':ta'=>$to,':tam'=>$toAmount,':rate'=>$short?1/$price:$price,':fp'=>$short?1:$price,':tp'=>$short?$price:1,':debit'=>$debit,':credit'=>$credit,':result'=>$reason,':pnlbps'=>$entry>0?(int)round($pnl/$entry*10000):0,':pos'=>$position['id'],':fee'=>$fee,':pnl'=>$pnl,':now'=>$now]);
            $pdo->prepare("UPDATE positions SET quantity_minor=0,status='Closed',current_price_usd=:price,realized_pnl_minor=realized_pnl_minor+:pnl,closed_at=:now,updated_at=:now WHERE id=:id AND status='Open'")
                ->execute([':price'=>$price,':pnl'=>$pnl,':now'=>$now,':id'=>$position['id']]);
            if ((int)$pdo->query('SELECT changes()')->fetchColumn() !== 1) throw new RuntimeException('position already settled');
            $pdo->commit();
            ClientNotify::emit((string)$position['user_id'], 'warning', ucfirst(str_replace('_',' ',$reason)) . " triggered for {$asset}; position closed.");
            return true;
        } catch (\Throwable $e) { try { $pdo->rollBack(); } catch (\Throwable) {} throw $e; }
    }
}

$loop = in_array('--loop', $argv, true);
do {
    $result = TradingWorker::runOnce();
    if (!$loop) { echo json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL; break; }
    sleep(max(1, (int)(getenv('CIQ_WORKER_INTERVAL') ?: 15)));
} while (true);