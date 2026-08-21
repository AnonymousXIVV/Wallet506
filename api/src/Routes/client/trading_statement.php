<?php
declare(strict_types=1);

use CIQ\Db;
use CIQ\Lib\Pricing;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$pdo = Db::pdo();
$uid = $user['id'];
$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$where = 'user_id = :uid';
$params = [':uid'=>$uid];
if ($from !== '') { $where .= ' AND created_at >= :from'; $params[':from'] = $from; }
if ($to !== '') { $where .= ' AND created_at <= :to'; $params[':to'] = $to; }

$trade = $pdo->prepare("SELECT COUNT(*) trade_count, COALESCE(SUM(fee_minor),0) fees_minor, COALESCE(SUM(CASE WHEN realized_pnl_minor > 0 THEN realized_pnl_minor ELSE 0 END),0) winning_minor, COALESCE(SUM(CASE WHEN realized_pnl_minor < 0 THEN realized_pnl_minor ELSE 0 END),0) losing_minor, COALESCE(SUM(realized_pnl_minor),0) realized_pnl_minor FROM trades WHERE $where");
$trade->execute($params);
$t = $trade->fetch() ?: [];
$positions = $pdo->prepare("SELECT asset, side, quantity_minor, entry_price_usd, current_price_usd FROM positions WHERE user_id=:uid AND status='Open'");
$positions->execute([':uid'=>$uid]);
$exposure = [];
$unrealized = 0.0;
foreach ($positions->fetchAll() as $p) {
    try { $live = Pricing::usdPrice((string)$p['asset']); } catch (\Throwable) { $live = (float)$p['current_price_usd']; }
    $scale = 10 ** Pricing::decimals((string)$p['asset']);
    $value = ((int)$p['quantity_minor'] / $scale) * $live;
    $direction = strtolower((string)$p['side']) === 'short' ? -1 : 1;
    $unrealized += ($live - (float)$p['entry_price_usd']) * ((int)$p['quantity_minor'] / $scale) * $direction;
    $exposure[(string)$p['asset']] = ($exposure[(string)$p['asset']] ?? 0) + $value * $direction;
}
$bal = $pdo->prepare('SELECT * FROM balances WHERE user_id=:uid');
$bal->execute([':uid'=>$uid]);
$b = $bal->fetch() ?: [];
$equity = ((int)($b['fiat_minor'] ?? 0) / 100) + $unrealized;
$wins = (int)($t['winning_minor'] ?? 0);
$losses = abs((int)($t['losing_minor'] ?? 0));
ciq_json(['statement'=>[
    'account_equity_usd'=>$equity,
    'available_balance_minor'=>(int)($b['fiat_minor'] ?? 0),
    'reserved_balance_minor'=>0,
    'realized_pnl_minor'=>(int)($t['realized_pnl_minor'] ?? 0),
    'unrealized_pnl_usd'=>$unrealized,
    'total_fees_minor'=>(int)($t['fees_minor'] ?? 0),
    'net_pnl_minor'=>(int)($t['realized_pnl_minor'] ?? 0) - (int)($t['fees_minor'] ?? 0),
    'trade_count'=>(int)($t['trade_count'] ?? 0),
    'win_rate'=>(int)($t['trade_count'] ?? 0) > 0 ? round(($wins / max(1, $wins + $losses)) * 100, 2) : 0,
    'average_winning_trade_minor'=>$wins > 0 ? $wins : 0,
    'average_losing_trade_minor'=>$losses > 0 ? -$losses : 0,
    'exposure_by_asset'=>$exposure,
    'period'=>['from'=>$from ?: null,'to'=>$to ?: null],
]]);