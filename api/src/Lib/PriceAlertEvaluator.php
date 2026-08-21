<?php
declare(strict_types=1);

namespace CIQ\Lib;

use CIQ\Db;
use CIQ\Ulid;

/**
 * Evaluates pending target-price alerts for a single user and fires
 * in-app notifications when a condition is met.
 *
 * Called from GET /api/client/me so alerts are checked on every session
 * load without requiring a background process.
 *
 * Intentionally silent on failure: a CoinGecko outage or stale cache
 * must never break the login/me endpoint.
 */
final class PriceAlertEvaluator
{
    /** Assets that have live USD prices via Pricing::usdPrice(). */
    private const PRICEABLE = ['BTC','ETH','USDT','SOL','BNB','DOGE','TRX','USDC','BCH','LINK'];

    /**
     * Evaluate all pending alerts for $userId.
     * Fires notifications and marks triggered alerts in one DB transaction.
     * Any exception is swallowed so callers stay unaffected.
     */
    public static function runForUser(string $userId): void
    {
        try {
            self::doRun($userId);
        } catch (\Throwable) {
            // Silently skip — pricing outage must not break the me endpoint.
        }
    }

    private static function doRun(string $userId): void
    {
        $pdo = Db::pdo();

        // Load only pending alerts for this user.
        $stmt = $pdo->prepare(
            'SELECT id, asset, condition, target_usd
               FROM price_alerts
              WHERE user_id = :uid
                AND triggered_at IS NULL
              ORDER BY created_at ASC'
        );
        $stmt->execute([':uid' => $userId]);
        $pending = $stmt->fetchAll();

        if (empty($pending)) return;

        // Collect distinct assets we need prices for.
        $needed = array_unique(array_column($pending, 'asset'));
        $prices = [];
        foreach ($needed as $asset) {
            if (!in_array($asset, self::PRICEABLE, true)) continue;
            try {
                $prices[$asset] = Pricing::usdPrice($asset);
            } catch (\Throwable) {
                // Skip assets whose price is unavailable.
            }
        }

        if (empty($prices)) return;

        $now      = gmdate('Y-m-d\TH:i:s\Z');
        $toFire   = [];

        foreach ($pending as $alert) {
            $asset  = $alert['asset'];
            $cond   = $alert['condition'];   // 'above' | 'below'
            $target = (float)$alert['target_usd'];

            if (!isset($prices[$asset])) continue;
            $current = $prices[$asset];

            $hit = ($cond === 'above' && $current >= $target)
                || ($cond === 'below' && $current <= $target);

            if ($hit) {
                $toFire[] = $alert;
            }
        }

        if (empty($toFire)) return;

        $pdo->beginTransaction();
        try {
            $markStmt = $pdo->prepare(
                'UPDATE price_alerts SET triggered_at = :now WHERE id = :id'
            );
            $notifStmt = $pdo->prepare(
                'INSERT INTO notifications (id, user_id, kind, message, read_at, created_at)
                 VALUES (:id, :uid, :kind, :msg, NULL, :ts)'
            );

            foreach ($toFire as $alert) {
                $asset   = $alert['asset'];
                $cond    = $alert['condition'];
                $target  = (float)$alert['target_usd'];
                $current = $prices[$asset];

                $msg = sprintf(
                    'Price alert: %s is %s $%s (your target: %s $%s).',
                    $asset,
                    $cond === 'above' ? 'above' : 'below',
                    number_format($current, $current >= 1 ? 2 : 6),
                    $cond === 'above' ? '≥' : '≤',
                    number_format($target, $target >= 1 ? 2 : 6)
                );

                $markStmt->execute([':now' => $now, ':id' => $alert['id']]);
                $notifStmt->execute([
                    ':id'   => Ulid::generate(),
                    ':uid'  => $userId,
                    ':kind' => 'price_alert',
                    ':msg'  => $msg,
                    ':ts'   => $now,
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
