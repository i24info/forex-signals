<?php
declare(strict_types=1);
require __DIR__.'/_auth.php';
adminRequire();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
require_once dirname(__DIR__).'/api/src/ForexBasketV1.php';
/**
 * Monitoring feed for /admin/forex.php (ADMIN ONLY). Polled by the page every 30 s.
 * Read-only since 27.12.2026: only reads the state saved by the cron api/cron/forex.php
 * (storage/private/forex/*.json) and returns the same monitor payload. It does not fetch quotes or news,
 * does not advance any paper strategy, does not run learning and does not write or lock any file.
 * No broker connection, no real orders.
 */
$file = dirname(__DIR__).'/storage/private/forex/basket.json';
try {
    if (!is_file($file)) {
        $state = ForexBasketV1::emptyState();
    } else {
        $raw = file_get_contents($file);
        $state = $raw === false ? null : json_decode($raw, true);
        if (!is_array($state)) throw new RuntimeException('Forex state file is unreadable');
        // Same defaults as ForexBasketV1::loadState(), but without its archive copy on a strategy mismatch.
        $state += ForexBasketV1::emptyState();
    }
    echo json_encode(ForexBasketV1::monitor($state), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'monitor_failed'], JSON_UNESCAPED_UNICODE);
}
