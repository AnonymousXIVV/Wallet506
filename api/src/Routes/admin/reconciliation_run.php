<?php
declare(strict_types=1);

use CIQ\Db;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

AuthGuard::requireAdmin();
$pdo = Db::pdo();
$id = Ulid::generate();
$now = gmdate('Y-m-d\TH:i:s\Z');
$mismatches = [];
foreach ($pdo->query('SELECT user_id, fiat_minor, btc_sat, eth_wei_e9, usdt_minor FROM balances')->fetchAll() as $b) {
    foreach (['fiat_minor'=>'USD','btc_sat'=>'BTC','eth_wei_e9'=>'ETH','usdt_minor'=>'USDT'] as $col=>$asset) {
        $ledger = $pdo->prepare("SELECT COALESCE(SUM(amount_minor),0) FROM transactions WHERE user_id=:uid AND asset=:asset AND status='Completed'");
        $ledger->execute([':uid'=>$b['user_id'],':asset'=>$asset]);
        $sum = (int)$ledger->fetchColumn();
        if ($sum === 0 && (int)$b[$col] !== 0) $mismatches[] = ['user_id'=>$b['user_id'],'asset'=>$asset,'balance'=>(int)$b[$col],'ledger'=>$sum];
    }
}
$pdo->prepare('INSERT INTO reconciliation_runs (id,status,checked_users,mismatches,details_json,started_at,finished_at) VALUES (:id,:status,:users,:mismatches,:details,:now,:now)')
    ->execute([':id'=>$id,':status'=>empty($mismatches)?'ok':'mismatch',':users'=>$pdo->query('SELECT COUNT(*) FROM balances')->fetchColumn(),':mismatches'=>count($mismatches),':details'=>json_encode($mismatches),':now'=>$now]);
ciq_json(['run_id'=>$id,'status'=>empty($mismatches)?'ok':'mismatch','mismatches'=>$mismatches]);