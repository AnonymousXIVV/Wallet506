<?php
declare(strict_types=1);

/**
 * GET /api/platform/settings
 *
 * Public endpoint — no auth required.
 * Returns the current platform branding/UI settings so that the user
 * landing page can render the correct theme, name, and hero text
 * server-side on every load, regardless of localStorage state.
 *
 * Serves from a file cache (60 s TTL) to avoid hitting the DB on every
 * page load. The cache is busted by settings_put.php on every save.
 *
 * 200: { settings: { ...platformSettings } }
 */

use CIQ\Db;

$cacheFile = CIQ_STORAGE . '/cache/platform_settings.json';
$cacheTtl  = 60; // seconds

// Serve from cache if fresh.
if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
    $cached = file_get_contents($cacheFile);
    if ($cached !== false && $cached !== '') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo $cached;
        exit;
    }
}

// Cache miss or stale — read from DB.
$row = Db::pdo()
    ->query("SELECT value FROM platform_settings WHERE key = 'main' LIMIT 1")
    ->fetch();

if (!$row) {
    ciq_json(['settings' => (object)[]]);
}

$settings = json_decode($row['value'], true) ?: [];
$payload  = json_encode(['settings' => $settings], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

// Write to cache (best-effort — ignore failures).
$cacheDir = dirname($cacheFile);
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0775, true);
}
@file_put_contents($cacheFile, $payload, LOCK_EX);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo $payload;
exit;
