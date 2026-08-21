<?php
declare(strict_types=1);

namespace CIQ\Lib;

use CIQ\Db;

final class TradingRisk
{
    /**
     * Validate a new order against the most-specific user/asset limit.
     * Returns the normalized leverage and required USD margin.
     */
    public static function validateOrder(string $userId, string $asset, string $side, int $quantityMinor, float $price, float $leverage): array
    {
        $leverage = max(1.0, min(100.0, $leverage));
        $scale = 10 ** Pricing::decimals($asset);
        $valueUsd = ($quantityMinor / $scale) * $price;
        $marginMinor = (int)ceil(($valueUsd / $leverage) * 100);
        $pdo = Db::pdo();
        $stmt = $pdo->prepare(
            "SELECT * FROM trading_limits
              WHERE (user_id = :uid OR user_id IS NULL)
                AND (asset = :asset OR asset IS NULL)
              ORDER BY CASE WHEN user_id = :uid THEN 0 ELSE 1 END,
                       CASE WHEN asset = :asset THEN 0 ELSE 1 END
              LIMIT 1"
        );
        $stmt->execute([':uid'=>$userId, ':asset'=>$asset]);
        $limit = $stmt->fetch();
        if ($limit) {
            if ((int)$limit['trading_enabled'] !== 1) {
                \ciq_error('trading_disabled', 'trading is currently disabled for this account or asset', 403);
            }
            if ($limit['max_order_value_minor'] !== null && (int)ceil($valueUsd * 100) > (int)$limit['max_order_value_minor']) {
                \ciq_error('risk_limit', 'order exceeds the configured maximum size', 422);
            }
            if ($limit['max_leverage'] !== null && $leverage > (float)$limit['max_leverage']) {
                \ciq_error('risk_limit', 'requested leverage exceeds the configured maximum', 422);
            }
            if ($limit['max_open_positions'] !== null) {
                $open = $pdo->prepare("SELECT COUNT(*) FROM positions WHERE user_id=:uid AND status='Open'");
                $open->execute([':uid'=>$userId]);
                if ((int)$open->fetchColumn() >= (int)$limit['max_open_positions']) {
                    \ciq_error('risk_limit', 'maximum open positions reached', 422);
                }
            }
            if ($limit['max_exposure_usd'] !== null) {
                $exposure = $pdo->prepare("SELECT COALESCE(SUM(quantity_minor * current_price_usd / 100.0),0) FROM positions WHERE user_id=:uid AND status='Open'");
                $exposure->execute([':uid'=>$userId]);
                if ((float)$exposure->fetchColumn() + $valueUsd > (float)$limit['max_exposure_usd']) {
                    \ciq_error('risk_limit', 'order exceeds the configured exposure limit', 422);
                }
            }
        }
        return ['leverage'=>$leverage, 'value_usd'=>$valueUsd, 'margin_minor'=>$marginMinor];
    }
}