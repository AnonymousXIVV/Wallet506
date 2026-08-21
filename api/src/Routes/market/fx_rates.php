<?php
declare(strict_types=1);

/**
 * GET /api/market/fx-rates
 *
 * Proxy Frankfurter exchange rates (server-side, no CORS issues).
 * Returns USD-based rates for EUR, GBP, CAD, AUD.
 *
 * Cache hierarchy (fastest → slowest):
 *   1. APCu in-process cache   (1 hour TTL)  — when the extension is loaded
 *   2. File cache              (1 hour TTL)  — always available
 *   3. Live Frankfurter fetch  (4 s timeout) — network required
 *
 * If the live fetch fails and both caches are empty, returns 503 rather than
 * silently serving stale hardcoded rates that may be significantly wrong.
 *
 * File cache location: api/storage/cache/fx_rates.json
 */

const CIQ_FX_FILE_CACHE = CIQ_STORAGE . '/cache/fx_rates.json';
const CIQ_FX_TTL        = 3600;   // 1 hour

// ── 1. APCu (in-process, fastest) ───────────────────────────────────────────
$cacheKey = 'ciq_fx_rates';
$cached   = function_exists('apcu_fetch') ? apcu_fetch($cacheKey) : false;

if ($cached !== false) {
    header('Content-Type: application/json');
    header('X-FX-Cache: apcu-hit');
    echo $cached;
    exit;
}

// ── 2. File cache ────────────────────────────────────────────────────────────
$fileAge = is_file(CIQ_FX_FILE_CACHE) ? (time() - filemtime(CIQ_FX_FILE_CACHE)) : PHP_INT_MAX;
if ($fileAge < CIQ_FX_TTL) {
    $fileCached = @file_get_contents(CIQ_FX_FILE_CACHE);
    if ($fileCached !== false && $fileCached !== '') {
        // Warm APCu for the next request if the extension appeared mid-process.
        if (function_exists('apcu_store')) {
            apcu_store($cacheKey, $fileCached, CIQ_FX_TTL - $fileAge);
        }
        header('Content-Type: application/json');
        header('X-FX-Cache: file-hit');
        echo $fileCached;
        exit;
    }
}

// ── 3. Live fetch ────────────────────────────────────────────────────────────
$ctx = stream_context_create([
    'http' => [
        'method'  => 'GET',
        'timeout' => 4,
        'header'  => "Accept: application/json\r\nUser-Agent: Chain-IQ/1.0\r\n",
    ],
]);

$raw = @file_get_contents('https://api.frankfurter.app/latest?from=USD&to=EUR,GBP,CAD,AUD', false, $ctx);

if ($raw === false) {
    // Live fetch failed. Try the file cache regardless of age as a last resort.
    $stale = is_file(CIQ_FX_FILE_CACHE) ? @file_get_contents(CIQ_FX_FILE_CACHE) : false;
    if ($stale !== false && $stale !== '') {
        header('Content-Type: application/json');
        header('X-FX-Cache: file-stale');
        echo $stale;
        exit;
    }
    // All sources exhausted — fail explicitly rather than silently serve wrong rates.
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'fx_unavailable', 'message' => 'Exchange rates are temporarily unavailable']);
    exit;
}

$data  = json_decode($raw, true);
$rates = ['USD' => 1];
if (isset($data['rates']) && is_array($data['rates'])) {
    $rates = array_merge($rates, $data['rates']);
}

$body = json_encode(['rates' => $rates], JSON_UNESCAPED_SLASHES);

// Persist to both caches so the next request is fast even without APCu.
if (function_exists('apcu_store')) {
    apcu_store($cacheKey, $body, CIQ_FX_TTL);
}
@file_put_contents(CIQ_FX_FILE_CACHE, $body, LOCK_EX);

header('Content-Type: application/json');
header('X-FX-Cache: miss');
echo $body;
