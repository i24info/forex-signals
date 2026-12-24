<?php
declare(strict_types=1);
/**
 * Forex signals runner (CLI only). Usage:
 *   php forex_signals.php [--state=PATH] [--init] [--offline-xml=FILE]
 * Default state: <site root>/storage/private/forex/state.json
 * --init downloads the full ECB history once and replays it as backfill; forward_from = last ECB date of that run.
 * Without --init it merges the ECB 90-day file and processes only new dates as forward paper trades.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once is_file(dirname(__DIR__) . '/src/ForexSignalsV1.php') ? dirname(__DIR__) . '/src/ForexSignalsV1.php' : dirname(__DIR__) . '/api/src/ForexSignalsV1.php';

$opts = getopt('', ['state::', 'init', 'offline-xml::']);
$stateFile = $opts['state'] ?? (is_dir(dirname(__DIR__) . '/src') ? dirname(__DIR__) . '/storage/private/forex/state.json' : dirname(__DIR__, 2) . '/storage/private/forex/state.json');
$lockFile = dirname($stateFile) . '/.run.lock';
if (!is_dir(dirname($stateFile))) mkdir(dirname($stateFile), 0775, true);
$lock = fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { fwrite(STDERR, "another run is active\n"); exit(0); }

$started = gmdate('c');
try {
    $state = ForexSignalsV1::loadState($stateFile);
    $init = isset($opts['init']) || $state['forward_from'] === null;
    if (!empty($opts['offline-xml'])) {
        $xml = (string)file_get_contents($opts['offline-xml']);
    } else {
        $xml = ForexSignalsV1::fetch($init ? ForexSignalsV1::ECB_HIST : ForexSignalsV1::ECB_90D);
    }
    $history = ForexSignalsV1::parseEcb($xml);
    if (count($history) < 30) throw new RuntimeException('ECB data too short: ' . count($history) . ' days');
    $before = ForexSignalsV1::closedCount($state);
    $lastBefore = $state['pairs']['EURUSD']['last_date'];
    $state = ForexSignalsV1::advance($state, $history, $init ? 'init' : 'forward');
    $last = $state['pairs']['EURUSD']['last_date'];
    if ($init) $state['forward_from'] = $last;
    $state['updated_at'] = gmdate('c');
    $run = ['started_at' => $started, 'finished_at' => gmdate('c'), 'mode' => $init ? 'init' : 'forward', 'ecb_days' => count($history),
        'last_rate_date_before' => $lastBefore, 'last_rate_date' => $last, 'new_trades' => ForexSignalsV1::closedCount($state) - $before, 'ok' => true];
    $state['runs'][] = $run;
    if (count($state['runs']) > 200) $state['runs'] = array_slice($state['runs'], -200);
    $state['last_run'] = $run;
    ForexSignalsV1::saveState($stateFile, $state);
    echo json_encode($run, JSON_UNESCAPED_UNICODE), PHP_EOL;
} catch (Throwable $e) {
    $msg = ['started_at' => $started, 'finished_at' => gmdate('c'), 'ok' => false, 'error' => substr($e->getMessage(), 0, 200)];
    try {
        $state = ForexSignalsV1::loadState($stateFile);
        $state['runs'][] = $msg; $state['last_run_error'] = $msg;
        if (count($state['runs']) > 200) $state['runs'] = array_slice($state['runs'], -200);
        ForexSignalsV1::saveState($stateFile, $state);
    } catch (Throwable $ignored) {}
    fwrite(STDERR, json_encode($msg, JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}
