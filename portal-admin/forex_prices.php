<?php
declare(strict_types=1);
require __DIR__.'/_auth.php';
adminRequire();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
require_once dirname(__DIR__).'/api/src/ForexBasketV1.php';
require_once dirname(__DIR__).'/api/src/ForexFxcoV1.php';
require_once dirname(__DIR__).'/api/src/ForexRoboV1.php';

/**
 * Price-only feed for /admin/forex.php (ADMIN ONLY). Requested by the open, visible page every 30 s.
 * Returns fresh market prices and the floating USD / pips that the page shows for open paper positions,
 * recomputed in memory from those prices with the same formulas as the monitor.
 * It does NOT advance any paper strategy, does NOT open or close orders, does NOT evaluate TP/SL,
 * does NOT run learning and does NOT write or lock any strategy state file (storage/private/forex/*.json).
 * Fresh quotes are cached for 25 s in storage/private/forex/price_cache.json (separate cache file),
 * so several open tabs share one external fetch. A failed fetch keeps the previous cached price.
 */
final class ForexPriceRefresh
{
    public const TTL = 25;
    public const YAHOO = ['EURGBP', 'EURCHF', 'AUDCAD', 'AUDNZD', 'GBPUSD', 'USDCHF', 'USDCAD', 'NZDUSD', 'EURUSD', 'AUDUSD', 'USDJPY'];
    public const YAHOO_URL = 'https://query2.finance.yahoo.com/v8/finance/chart/%s=X?interval=1m&range=1d';
    public const FXCO = 'https://www.fx.co/ajax/get-quotes-hloc';

    public static function readJson(string $file): ?array
    {
        if (!is_file($file)) return null;
        $j = json_decode((string)@file_get_contents($file), true);
        return is_array($j) ? $j : null;
    }

    /** fx.co instruments shown on the page: open or pending orders of any FX.co book. */
    public static function fxcoInstruments(?array $fx): array
    {
        $out = [];
        foreach (($fx['books'] ?? []) as $b) {
            foreach (($b['orders'] ?? []) as $o) {
                if (!is_array($o) || ($o['status'] ?? '') === 'closed') continue;
                $ins = (string)($o['instr'] ?? '');
                if ($ins !== '') $out[$ins] = true;
            }
        }
        return array_keys($out);
    }

    /** Parallel HTTP. $reqs: key => ['url'=>, 'post'=>?string]. Returns key => body|null. */
    public static function multi(array $reqs, int $timeout = 8): array
    {
        $out = [];
        if (!$reqs) return $out;
        if (function_exists('curl_multi_init')) {
            $mh = curl_multi_init();
            $hs = [];
            foreach ($reqs as $k => $r) {
                $h = curl_init($r['url']);
                curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_USERAGENT => 'Mozilla/5.0 (BETS paper simulation)', CURLOPT_FOLLOWLOCATION => false]);
                if (isset($r['post'])) {
                    curl_setopt($h, CURLOPT_POST, true);
                    curl_setopt($h, CURLOPT_POSTFIELDS, $r['post']);
                    curl_setopt($h, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded', 'X-Requested-With: XMLHttpRequest']);
                }
                curl_multi_add_handle($mh, $h);
                $hs[$k] = $h;
            }
            do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 0.5); } while ($running && $st === CURLM_OK);
            foreach ($hs as $k => $h) {
                $body = curl_multi_getcontent($h);
                $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
                $out[$k] = (is_string($body) && $body !== '' && $code >= 200 && $code < 300) ? $body : null;
                curl_multi_remove_handle($mh, $h);
            }
            curl_multi_close($mh);
            return $out;
        }
        foreach ($reqs as $k => $r) {
            $http = ['timeout' => $timeout, 'user_agent' => 'Mozilla/5.0 (BETS paper simulation)', 'ignore_errors' => true];
            if (isset($r['post'])) {
                $http['method'] = 'POST';
                $http['header'] = "Content-Type: application/x-www-form-urlencoded\r\nX-Requested-With: XMLHttpRequest\r\n";
                $http['content'] = $r['post'];
            }
            $b = @file_get_contents($r['url'], false, stream_context_create(['http' => $http, 'https' => ['timeout' => $timeout]]));
            $out[$k] = is_string($b) && $b !== '' ? $b : null;
        }
        return $out;
    }

    public static function parseYahooPrice(?string $body): ?array
    {
        if ($body === null) return null;
        $j = json_decode($body, true);
        $m = $j['chart']['result'][0]['meta'] ?? null;
        if (!is_array($m)) return null;
        $p = $m['regularMarketPrice'] ?? null;
        if (!is_numeric($p) || (float)$p <= 0) return null;
        return ['price' => (float)$p, 'time' => (int)($m['regularMarketTime'] ?? time())];
    }

    /** Latest fx.co tick close, including the bar that is still forming. */
    public static function parseFxcoPrice(?string $body): ?array
    {
        if ($body === null) return null;
        $j = json_decode($body, true);
        if (!is_array($j) || !$j) return null;
        $k = array_key_first($j);
        $ticks = $j[$k]['ticks'] ?? null;
        if (!is_array($ticks)) return null;
        $best = null;
        foreach ($ticks as $b) {
            if (!isset($b['Date'], $b['Close']) || !is_numeric($b['Close']) || (float)$b['Close'] <= 0) continue;
            if ($best === null || (int)$b['Date'] > $best['time']) $best = ['price' => (float)$b['Close'], 'time' => (int)$b['Date']];
        }
        return $best;
    }

    /** Refresh the quote cache if older than TTL. $fetcher is injectable for tests. */
    public static function quotes(string $dir, array $fxcoIns, int $now, ?callable $fetcher = null): array
    {
        $cacheFile = $dir . '/price_cache.json';
        $lock = @fopen($dir . '/.price_cache.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $cache = self::readJson($cacheFile) ?? [];
            $prices = is_array($cache['prices'] ?? null) ? $cache['prices'] : [];
            $fetchedAt = (int)($cache['fetched_ts'] ?? 0);
            $want = [];
            foreach (self::YAHOO as $s) $want['y:' . $s] = $s;
            $want['f:XAUUSD'] = 'XAUUSD';
            foreach ($fxcoIns as $ins) if ($ins !== 'XAUUSD') $want['f:' . $ins] = $ins;
            $missing = false;
            foreach ($want as $key => $s) if (!isset($prices[$s])) $missing = true;
            $fresh = $fetchedAt > 0 && $now - $fetchedAt < self::TTL && !$missing && (int)($cache['attempt_ts'] ?? 0) === $fetchedAt;
            // After a failed attempt wait TTL before trying the sources again.
            $recentFail = (int)($cache['attempt_ts'] ?? 0) > $fetchedAt && $now - (int)$cache['attempt_ts'] < self::TTL;
            if ($fresh || $recentFail) return ['prices' => $prices, 'fetched_ts' => $fetchedAt, 'cached' => true, 'failed' => $cache['failed'] ?? []];

            // Since 27.12.2026 all display prices come from one RoboForex request (bid). No Yahoo / fx.co fallback:
            // a failed request keeps the previous cached RoboForex price, marked stale.
            foreach ($prices as $s => $v) if (($v['source'] ?? '') !== 'roboforex') unset($prices[$s]);
            $md = null;
            try { $md = $fetcher ? $fetcher(['r:md' => ['url' => ForexRoboV1::BASE . '/md']]) : null; } catch (Throwable $e) { $md = null; }
            if (is_array($md)) {
                $body = $md['r:md'] ?? null;
                $j = is_string($body) ? json_decode($body, true) : null;
                $quotes = [];
                foreach (($j['md'] ?? []) as $r) {
                    if (!is_array($r) || !isset($r['s'], $r['bp']) || !is_numeric($r['bp']) || (float)$r['bp'] <= 0) continue;
                    $quotes[(string)$r['s']] = ['price' => (float)$r['bp'], 'time' => isset($r['st']) && is_numeric($r['st']) ? intdiv((int)$r['st'], 1000) : $now];
                }
            } else {
                $quotes = [];
                foreach (ForexRoboV1::quotes() as $sym => $r) $quotes[$sym] = ['price' => $r['bid'], 'time' => $r['time']];
            }
            $failed = [];
            $got = 0;
            foreach ($want as $key => $s) {
                $sym = ForexRoboV1::symbol($s);
                $q = $quotes[$sym] ?? null;
                // USDRUB in the public feed is frozen since 2024: treat quotes older than 7 days as unavailable.
                if ($q !== null && $now - (int)$q['time'] > 7 * 86400) $q = null;
                if ($q === null) { $failed[] = $s; if (isset($prices[$s])) $prices[$s]['stale'] = true; continue; }
                $prices[$s] = ['price' => $q['price'], 'time' => $q['time'], 'source' => 'roboforex'];
                $got++;
            }
            $cache = ['attempt_ts' => $now, 'fetched_ts' => $got > 0 ? $now : $fetchedAt, 'prices' => $prices, 'failed' => $failed];
            $tmp = $cacheFile . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)) !== false) @rename($tmp, $cacheFile);
            return ['prices' => $prices, 'fetched_ts' => $cache['fetched_ts'], 'cached' => false, 'failed' => $failed];
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    private static function px(array $prices, string $sym): ?float
    {
        $p = $prices[$sym]['price'] ?? null;
        return is_numeric($p) && (float)$p > 0 ? (float)$p : null;
    }

    private static function call(string $class, string $method, array $args)
    {
        $m = new ReflectionMethod($class, $method);
        return $m->invokeArgs(null, $args);
    }

    /** Build the display overlay from saved states (read only) and fresh prices. */
    public static function overlay(string $dir, array $prices): array
    {
        $out = [];
        // Basket «Повернення до середнього на кросах»
        $st = self::readJson($dir . '/basket.json');
        if ($st) {
            $st += ForexBasketV1::emptyState();
            foreach (ForexBasketV1::SYMBOLS as $s) { $p = self::px($prices, $s); if ($p !== null && isset($st['data'][$s])) $st['data'][$s]['price'] = $p; }
            $m = ForexBasketV1::monitor($st);
            $pairs = [];
            foreach ($m['pairs'] as $r) $pairs[$r['pair']] = $r['price'];
            $open = [];
            foreach ($m['open'] as $o) $open[] = ['id' => $o['id'], 'pair' => $o['pair'], 'price' => $o['price'], 'pnl_usd' => $o['pnl_usd'], 'pips_now' => $o['pips_now']];
            $out['basket'] = ['pairs' => $pairs, 'open' => $open];
        }
        // Strategy No. 2
        $lib = dirname(__DIR__) . '/api/src/ForexStrat2V1.php';
        $st = self::readJson($dir . '/strat2.json');
        if ($st && is_file($lib)) {
            require_once $lib;
            $st += ForexStrat2V1::emptyState();
            foreach (ForexStrat2V1::SYMBOLS as $s) { $p = self::px($prices, $s); if ($p !== null && isset($st['data'][$s])) $st['data'][$s]['price'] = $p; }
            $m = ForexStrat2V1::monitor($st);
            $a = $m['a'] ?? []; $b = $m['b'] ?? [];
            $ap = []; foreach (($a['pairs'] ?? []) as $r) $ap[$r['pair']] = $r['price'];
            $ao = []; foreach (($a['open'] ?? []) as $o) $ao[] = ['id' => $o['id'], 'pair' => $o['pair'], 'price' => $o['price'], 'pnl_usd' => $o['pnl_usd'], 'pips_now' => $o['pips_now']];
            $bl = []; foreach (($b['links'] ?? []) as $l) $bl[] = ['sym1' => $l['sym1'], 'sym2' => $l['sym2'], 'price1' => $l['price1'], 'price2' => $l['price2']];
            $bo = []; foreach (($b['open'] ?? []) as $o) $bo[] = ['id' => $o['id'], 'pnl_usd' => $o['pnl_usd']];
            $out['strat2'] = ['a' => ['pairs' => $ap, 'open' => $ao, 'floating' => $a['floating'] ?? null], 'b' => ['links' => $bl, 'open' => $bo, 'floating' => $b['floating'] ?? null]];
        }
        // Scalping
        $lib = dirname(__DIR__) . '/api/src/ForexScalpV1.php';
        $st = self::readJson($dir . '/scalp.json');
        if ($st && is_file($lib)) {
            require_once $lib;
            foreach (ForexScalpV1::SYMBOLS as $s) { $p = self::px($prices, $s); if ($p !== null && isset($st['data'][$s])) $st['data'][$s]['price'] = $p; }
            $m = ForexScalpV1::monitorFile($dir . '/scalp.json');
            $m2 = null;
            // monitorFile reads the file again; recompute from the in-memory copy instead.
            $m2 = self::scalpMonitor($st);
            if ($m2) $m = $m2;
            $mp = []; foreach (($m['main'] ?? []) as $r) $mp[$r['pair']] = $r['price'];
            $apr = []; foreach (($m['asia'] ?? []) as $r) $apr[$r['pair']] = $r['price'];
            $op = []; foreach (($m['open'] ?? []) as $o) $op[] = ['id' => $o['id'], 'pair' => $o['pair'], 'price' => $o['price'], 'pnl_usd' => $o['pnl_usd'], 'pips_now' => $o['pips_now']];
            $out['scalp'] = ['main' => $mp, 'asia' => $apr, 'open' => $op, 'floating' => $m['floating'] ?? null];
        }
        // Extra: SMA crossover and daily Bollinger, EURUSD
        $lib = dirname(__DIR__) . '/api/src/ForexExtraV1.php';
        $st = self::readJson($dir . '/extra.json');
        if ($st && is_file($lib)) {
            require_once $lib;
            $p = self::px($prices, 'EURUSD');
            if ($p !== null) { $st['data'] = ($st['data'] ?? []) + ['price' => null]; $st['data']['price'] = $p; }
            $m = ForexExtraV1::monitor($st + ForexExtraV1::emptyState());
            $so = []; foreach (($m['sma']['open'] ?? []) as $o) $so[] = ['id' => $o['id'], 'price' => $o['price'], 'pnl_usd' => $o['pnl_usd']];
            $d = $m['dbb']['open'] ?? null;
            $out['extra'] = ['price' => $m['price'] ?? null, 'sma' => ['open' => $so, 'floating' => $m['sma']['floating'] ?? null],
                'dbb' => ['open' => $d ? ['id' => $d['id'], 'price' => $d['price'], 'pnl_usd' => $d['pnl_usd']] : null]];
        }
        // Asian Breakout
        $lib = dirname(__DIR__) . '/api/src/ForexAsianV1.php';
        if (is_file($dir . '/asian.json') && is_file($lib)) {
            require_once $lib;
            $st = ForexAsianV1::loadState($dir . '/asian.json');
            foreach (ForexAsianV1::SYMBOLS as $s) { $p = self::px($prices, $s); if ($p !== null) $st['data'][$s]['price'] = $p; }
            $m = ForexAsianV1::monitor($st);
            $sy = [];
            foreach (($m['symbols'] ?? []) as $r) $sy[] = ['pair' => $r['pair'], 'price' => $r['price'], 'open' => !empty($r['open']) ? ['id' => $r['open']['id'], 'price' => $r['open']['price'], 'pnl_usd' => $r['open']['pnl_usd']] : null];
            $out['asian'] = ['symbols' => $sy];
        }
        // FX.co signals
        $lib = dirname(__DIR__) . '/api/src/ForexFxcoV1.php';
        if (is_file($dir . '/fxco.json') && is_file($lib)) {
            require_once $lib;
            $st = ForexFxcoV1::loadState($dir . '/fxco.json');
            foreach (array_keys($st['data'] ?? []) as $s) { $p = self::px($prices, (string)$s); if ($p !== null) $st['data'][$s]['price'] = $p; }
            foreach ($prices as $s => $q) { if (isset($st['data'][$s]) && self::px($prices, (string)$s) !== null) $st['data'][$s]['price'] = self::px($prices, (string)$s); }
            $m = ForexFxcoV1::monitor($st);
            $books = [];
            foreach (($m['books'] ?? []) as $bk => $b) {
                $op = []; foreach (($b['open'] ?? []) as $o) $op[] = ['instr' => $o['instr'], 'order' => $o['order'], 'published_at' => $o['published_at'], 'price' => $o['price'], 'mtm' => $o['mtm']];
                $pe = []; foreach (($b['pending'] ?? []) as $o) $pe[] = ['instr' => $o['instr'], 'order' => $o['order'], 'published_at' => $o['published_at'], 'price' => $o['price']];
                $books[$bk] = ['open' => $op, 'pending' => $pe, 'open_mtm' => $b['open_mtm'] ?? null];
            }
            $out['fxco'] = ['books' => $books];
        }
        return $out;
    }

    private static function scalpMonitor(array $st): ?array
    {
        try { return ForexScalpV1::monitor($st + ForexScalpV1::emptyState()); } catch (Throwable $e) { return null; }
    }
}

$dir = dirname(__DIR__) . '/storage/private/forex';
try {
    $fx = ForexPriceRefresh::readJson($dir . '/fxco.json');
    $q = ForexPriceRefresh::quotes($dir, ForexPriceRefresh::fxcoInstruments($fx), time());
    $prices = [];
    foreach ($q['prices'] as $s => $v) $prices[$s] = ['price' => $v['price'], 'time' => isset($v['time']) ? gmdate('c', (int)$v['time']) : null, 'source' => $v['source'] ?? null, 'stale' => !empty($v['stale'])];
    echo json_encode([
        'ok' => true,
        'server_time' => gmdate('c'),
        'fetched_at' => $q['fetched_ts'] ? gmdate('c', (int)$q['fetched_ts']) : null,
        'cached' => $q['cached'],
        'failed' => array_values($q['failed']),
        'prices' => $prices,
        'display' => ForexPriceRefresh::overlay($dir, $q['prices']),
    ], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'prices_failed'], JSON_UNESCAPED_UNICODE);
}
