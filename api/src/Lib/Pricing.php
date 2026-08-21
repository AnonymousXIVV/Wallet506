<?php
declare(strict_types=1);

namespace CIQ\Lib;

/**
 * Asset pricing for the trade endpoint.
 *
 * We pull live USD spot from CoinGecko and cache the result on disk for
 * 60 seconds so trade execution always uses real market prices but we
 * stay well under the upstream rate-limit.
 *
 * Fallback chain (no hardcoded seed data):
 *   1. Fresh on-disk cache (< CACHE_TTL seconds old) → use immediately.
 *   2. Cache stale or missing → fetch live from CoinGecko and refresh cache.
 *   3. CoinGecko unreachable but a stale cache exists → use the stale cache
 *      (real data, just older than TTL).
 *   4. CoinGecko unreachable AND no cache → throw RuntimeException.
 *      The trade endpoint must surface this as a 503 and refuse the trade.
 *      Hardcoded "seed" prices are intentionally absent — stale invented prices
 *      are worse than an honest error.
 *
 * Minor-unit scales (matches `balances` table columns):
 *   USD  → cents          (1 USD  = 1e2 minor)
 *   BTC  → satoshis       (1 BTC  = 1e8 minor)
 *   ETH  → gwei           (1 ETH  = 1e9 minor — fits in INTEGER)
 *   USDT → minor          (1 USDT = 1e2 minor)
 *   CARD → minor          (1 CARD = 1e2 minor — admin-managed, not tradable)
 *   SOL  → lamports       (1 SOL  = 1e9 minor)
 *   BNB  → sat-equiv      (1 BNB  = 1e8 minor)
 *   DOGE → koinu          (1 DOGE = 1e8 minor)
 *   TRX  → sun            (1 TRX  = 1e6 minor)
 *   USDC → micro          (1 USDC = 1e6 minor)
 *   BCH  → sat-equiv      (1 BCH  = 1e8 minor)
 *   LINK → gwei-equiv     (1 LINK = 1e9 minor)
 */
final class Pricing
{
    /**
     * Decimal scale per asset (constant, never queried from the network).
     * CARD is intentionally excluded — it has no live price and is not tradable.
     * @var array<string,int>
     */
    private const DECIMALS = [
        'USD'  => 2,
        'BTC'  => 8,
        'ETH'  => 9,
        'USDT' => 2,
        'SOL'  => 9,
        'BNB'  => 8,
        'DOGE' => 8,
        'TRX'  => 6,
        'USDC' => 6,
        'BCH'  => 8,
        'LINK' => 9,
    ];

    /** Asset → CoinGecko id. USD is excluded — it's always 1. */
    private const COINGECKO_IDS = [
        'BTC'  => 'bitcoin',
        'ETH'  => 'ethereum',
        'USDT' => 'tether',
        'SOL'  => 'solana',
        'BNB'  => 'binancecoin',
        'DOGE' => 'dogecoin',
        'TRX'  => 'tron',
        'USDC' => 'usd-coin',
        'BCH'  => 'bitcoin-cash',
        'LINK' => 'chainlink',
    ];

    /**
     * Assets accepted on either side of a trade swap.
     * CARD is excluded — it is admin-managed (top-ups only), not user-tradable.
     */
    public const TRADABLE = ['USD', 'BTC', 'ETH', 'USDT', 'SOL', 'BNB', 'DOGE', 'TRX', 'USDC', 'BCH', 'LINK'];

    /** Cache TTL for the live price snapshot, in seconds. */
    private const CACHE_TTL = 60;

    /**
     * Process-local memo so multiple convertMinor() calls in one request
     * don't each re-read the cache file.
     * @var array<string,float>|null
     */
    private static ?array $memo = null;

    /** True if the given ticker is in our supported set. */
    public static function isSupported(string $asset): bool
    {
        return isset(self::DECIMALS[strtoupper($asset)]);
    }

    /** Decimal scale of the asset's minor-unit storage. */
    public static function decimals(string $asset): int
    {
        $key = strtoupper($asset);
        if (!isset(self::DECIMALS[$key])) {
            throw new \InvalidArgumentException("unsupported asset: $asset");
        }
        return self::DECIMALS[$key];
    }

    /** Live USD spot for one whole unit of `asset`. */
    public static function usdPrice(string $asset): float
    {
        $key    = strtoupper($asset);
        $prices = self::loadPrices();
        if (!isset($prices[$key])) {
            throw new \InvalidArgumentException("unsupported asset: $asset");
        }
        return $prices[$key];
    }

    /**
     * Convert `amountMinor` of `fromAsset` into the equivalent integer
     * minor-unit amount of `toAsset` using the live USD price as the bridge.
     * Returns the result rounded *down* (truncation) so a chain of round-trip
     * conversions can never mint value.
     */
    public static function convertMinor(int $amountMinor, string $fromAsset, string $toAsset): int
    {
        if ($amountMinor < 0) {
            throw new \InvalidArgumentException('amount must be non-negative');
        }
        $fromWhole = $amountMinor / pow(10, self::decimals($fromAsset));
        $usd       = $fromWhole * self::usdPrice($fromAsset);
        $toWhole   = $usd / self::usdPrice($toAsset);
        $toMinor   = $toWhole * pow(10, self::decimals($toAsset));
        return (int)floor($toMinor);
    }

    /**
     * Snapshot of the prices used for a single trade so the response can echo
     * the rate back to the client.
     *
     * @return array{from_asset:string,to_asset:string,from_price_usd:float,to_price_usd:float,rate:float}
     */
    public static function snapshot(string $fromAsset, string $toAsset): array
    {
        $from = strtoupper($fromAsset);
        $to   = strtoupper($toAsset);
        $fp   = self::usdPrice($from);
        $tp   = self::usdPrice($to);
        return [
            'from_asset'     => $from,
            'to_asset'       => $to,
            'from_price_usd' => $fp,
            'to_price_usd'   => $tp,
            'rate'           => $tp > 0 ? ($fp / $tp) : 0.0,
        ];
    }

    /**
     * Map an asset ticker to the column name on the `balances` table.
     * Centralised so handlers can't drift from the schema's column naming.
     */
    public static function balanceColumn(string $asset): string
    {
        return match (strtoupper($asset)) {
            'USD'  => 'fiat_minor',
            'BTC'  => 'btc_sat',
            'ETH'  => 'eth_wei_e9',
            'USDT' => 'usdt_minor',
            'CARD' => 'card_minor',
            'SOL'  => 'sol_lamport',
            'BNB'  => 'bnb_sat',
            'DOGE' => 'doge_sat',
            'TRX'  => 'trx_sun',
            'USDC' => 'usdc_minor',
            'BCH'  => 'bch_sat',
            'LINK' => 'link_gwei',
            default => throw new \InvalidArgumentException("no balance column for asset: $asset"),
        };
    }

    // -----------------------------------------------------------------------
    // Internal: live-price loader with file cache + multi-tier fallback
    // -----------------------------------------------------------------------

    /**
     * Returns the current USD price map for all supported assets.
     * USD is always 1.0. CARD has no live price and is not included.
     * Cached in-process for the duration of the request.
     */
    private static function loadPrices(): array
    {
        if (self::$memo !== null) return self::$memo;

        $cacheDir  = CIQ_STORAGE . '/cache';
        $cacheFile = $cacheDir . '/pricing.json';

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }

        // Fresh cache → use as-is (require at minimum BTC/ETH/USDT).
        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < self::CACHE_TTL) {
            $cached = @json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['BTC'], $cached['ETH'], $cached['USDT'])) {
                $cached['USD'] = 1.0;
                self::$memo = $cached;
                return self::$memo;
            }
        }

        // Stale or missing — try to refresh from CoinGecko.
        $live = self::fetchLive();
        if ($live !== null) {
            @file_put_contents($cacheFile, json_encode($live));
            $live['USD'] = 1.0;
            self::$memo  = $live;
            return self::$memo;
        }

        // Upstream failed — use any cached copy (even stale) as a last resort.
        if (is_file($cacheFile)) {
            $stale = @json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($stale) && isset($stale['BTC'], $stale['ETH'], $stale['USDT'])) {
                $stale['USD'] = 1.0;
                self::$memo = $stale;
                return self::$memo;
            }
        }

        // No live data and no cache at all — refuse to proceed.
        throw new \RuntimeException(
            'pricing_unavailable: live price feed is unreachable and no cached prices exist. ' .
            'Trading is disabled until prices can be fetched.'
        );
    }

    /**
     * Pull current USD prices for all assets in COINGECKO_IDS.
     * Returns null if the required base assets (BTC/ETH/USDT) cannot be
     * fetched. Optional assets that are unavailable are simply omitted from
     * the result rather than causing a full failure.
     *
     * @return array<string,float>|null
     */
    private static function fetchLive(): ?array
    {
        if (!function_exists('curl_init')) return null;

        $ids = implode(',', array_values(self::COINGECKO_IDS));
        $url = 'https://api.coingecko.com/api/v3/simple/price'
             . '?ids=' . rawurlencode($ids)
             . '&vs_currencies=usd';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'User-Agent: ChainIQ/1.0 (+pricing)',
            ],
        ]);
        $raw  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $code >= 400) return null;

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return null;

        $required = ['BTC', 'ETH', 'USDT'];
        $out = [];
        foreach (self::COINGECKO_IDS as $ticker => $cgId) {
            $usd = $decoded[$cgId]['usd'] ?? null;
            if (!is_numeric($usd) || $usd <= 0) {
                // Required base assets must be present; others are optional.
                if (in_array($ticker, $required, true)) return null;
                continue;
            }
            $out[$ticker] = (float)$usd;
        }
        // Final guard: ensure all required assets made it into the output.
        foreach ($required as $req) {
            if (!isset($out[$req])) return null;
        }
        return $out;
    }
}
