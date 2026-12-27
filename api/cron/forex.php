<?php
declare(strict_types=1);
/**
 * Separate Forex cron for all paper strategies (added 24.12.2026), CLI only:
 *   php api/cron/forex.php
 * Runs one Forex step: current strategy «Повернення до середнього на кросах»,
 * Strategy No. 2 A and B, scalping with the Asian backup, and one learning run.
 * Safe to run alongside forecasts/cron.php: the engines use lock files and skip
 * a repeated fetch within their minimum gap.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Not found'; exit; }
$root = dirname(__DIR__, 2);
$lock = @fopen($root . '/storage/private/forex/.forex_cron.lock', 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { echo json_encode(['forex' => 'busy']) . "\n"; exit(0); }
$t0 = microtime(true);
try {
    $lib = $root . '/api/src/ForexBasketV1.php';
    if (!is_file($lib)) { fwrite(STDERR, "Forex engine missing\n"); exit(2); }
    require_once $lib;
    $fx = ForexBasketV1::tick($root . '/storage/private/forex/basket.json', null, null, false, 'cron');
    echo json_encode([
        'forex' => empty($fx['quotes']['failed_pairs']) ? 'ok' : 'partial',
        'bars' => (int)($fx['replay']['bars'] ?? 0),
        'closed' => (int)($fx['replay']['closed'] ?? 0),
        'opened' => (int)($fx['replay']['opened'] ?? 0),
        'seconds' => round(microtime(true) - $t0, 2),
        'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Forex cron failed: ' . get_class($e) . "\n");
    exit(2);
} finally {
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
}
