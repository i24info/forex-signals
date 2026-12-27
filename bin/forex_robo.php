<?php
declare(strict_types=1);
/**
 * RoboForex paper-strategy runner for GitHub Actions / CLI.
 * Uses the same engines as bets.pp.ua (api/src/Forex*.php) and RoboForex public candles/quotes.
 * State lives in storage/private/forex/*.json under --root (default: repository root).
 * Does not commit state. Never places orders.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
foreach ($argv as $a) if (str_starts_with($a, '--root=')) $root = substr($a, 7);
$dir = rtrim($root, '/') . '/storage/private/forex';
if (!is_dir($dir)) mkdir($dir, 0775, true);
require_once dirname(__DIR__) . '/api/src/ForexBasketV1.php';
$fx = ForexBasketV1::tick($dir . '/basket.json', null, null, false, 'cron');
echo json_encode([
    'forex' => empty($fx['quotes']['failed_pairs']) ? 'ok' : 'partial',
    'candle_source' => $fx['candle_source'] ?? null,
    'failed_pairs' => $fx['quotes']['failed_pairs'] ?? [],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
