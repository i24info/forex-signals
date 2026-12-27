<?php
declare(strict_types=1);
/**
 * ForexBasketV1 — paper strategy «Повернення до середнього на кросах» (Bollinger 50/2, M15, ADX 14 H4). Paper trading only.
 * The class and file keep their old names so the existing hosting hook in forecasts/cron.php and
 * /admin/forex_monitor.php keep working unchanged. The previous strategy «Кореляція + Price Action + EMA 50» is removed:
 * its state is archived next to the state file and never traded again.
 *
 * Data: Yahoo Finance public chart endpoint (free, no key): 15-minute bars (range 1mo) and 60-minute bars (range 3mo).
 *       H4 bars are aggregated from 60-minute bars on UTC boundaries (00, 04, 08, 12, 16, 20 UTC).
 * News: Forex Factory public weekly calendar JSON (free, no key); only central-bank decisions and inflation releases
 *       of EUR, GBP, CHF, AUD, NZD, CAD block entries (±15 min).
 * Decisions are made on completed M15 bars; missed bars are replayed in time order.
 */
final class ForexBasketV1
{
    public const VERSION = '4.0';
    public const STRATEGY_ID = 'meanrev_bb50_adx_h4';
    public const STRATEGY_NAME = 'Повернення до середнього на кросах';
    public const PAIRS = ['EURGBP', 'EURCHF', 'AUDCAD', 'AUDNZD'];
    public const CONV = ['EURGBP' => 'GBPUSD', 'EURCHF' => 'USDCHF', 'AUDCAD' => 'USDCAD', 'AUDNZD' => 'NZDUSD'];
    public const SYMBOLS = ['EURGBP', 'EURCHF', 'AUDCAD', 'AUDNZD', 'GBPUSD', 'USDCHF', 'USDCAD', 'NZDUSD'];
    public const MAX_M15 = 3200;
    public const MAX_H1 = 2400;
    public const YAHOO_M15 = 'https://query2.finance.yahoo.com/v8/finance/chart/%s=X?interval=15m&range=1mo';
    public const YAHOO_H1 = 'https://query2.finance.yahoo.com/v8/finance/chart/%s=X?interval=60m&range=3mo';
    public const NEWS_URL = 'https://nfs.faireconomy.media/ff_calendar_thisweek.json';
    public const NEWS_SOURCE = 'Forex Factory, тижневий календар (JSON, безкоштовно)';
    public const NEWS_REFRESH = 1800;
    public const NEWS_MAX_AGE = 6 * 3600;
    public const NEWS_PAD = 900;               // 15 min before / after
    public const MIN_FETCH_GAP = 20;

    public const BB_N = 50;
    public const BB_K = 2.0;                   // population standard deviation (divide by N)
    public const ADX_N = 14;
    public const ADX_MAX = 25.0;               // H4 ADX must be below 25
    public const ATR_N = 14;                   // Wilder ATR on M15
    public const SL_ATR = 2.0;
    public const MAX_HOLD_BARS = 30;           // M15 bars after entry
    public const START_DEPOSIT = 100.0;
    public const RISK_PCT = 0.005;
    public const MAX_OPEN = 3;                 // 3 x 0.5% = 1.5%

    /** Assumed spread in pips: median Dukascopy ask-bid of 1-minute closes, sampled days Sep-Dec 2026. */
    public const SPREAD_PIPS = ['EURGBP' => 0.60, 'EURCHF' => 0.90, 'AUDCAD' => 1.80, 'AUDNZD' => 1.80];
    /** IC Markets published swaps in points (1 point = 0.00001) per lot per night: [long, short]. */
    public const SWAP_POINTS = ['EURGBP' => [-5.808, 0.063], 'EURCHF' => [4.527, -11.869], 'AUDCAD' => [3.753, -8.404], 'AUDNZD' => [4.410, -10.021]];
    public const POINT = 0.00001;
    private static array $adxCache = [];

    // ------------------------------------------------------------------ data

    public static function pip(string $pair): float { return str_ends_with($pair, 'JPY') ? 0.01 : 0.0001; }

    public static function parseYahoo(string $json): ?array
    {
        $j = json_decode($json, true);
        $r = $j['chart']['result'][0] ?? null;
        if (!is_array($r)) return null;
        $ts = $r['timestamp'] ?? [];
        $q = $r['indicators']['quote'][0] ?? [];
        $bars = [];
        foreach ($ts as $k => $t) {
            $c = $q['close'][$k] ?? null;
            if ($c === null || !is_numeric($c) || $c <= 0) continue;
            $o = $q['open'][$k] ?? $c; $h = $q['high'][$k] ?? $c; $l = $q['low'][$k] ?? $c;
            $bars[(int)$t] = [(float)($o ?? $c), (float)($h ?? $c), (float)($l ?? $c), (float)$c];
        }
        ksort($bars);
        $price = $r['meta']['regularMarketPrice'] ?? null;
        $time = $r['meta']['regularMarketTime'] ?? null;
        if (!is_numeric($price) || $price <= 0) { if (!$bars) return null; $price = end($bars)[3]; $time = array_key_last($bars); }
        return ['bars' => $bars, 'price' => (float)$price, 'time' => (int)($time ?? time())];
    }

    public static function httpGet(string $url, int $timeout = 12): ?string
    {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'Mozilla/5.0 (BETS paper simulation)', 'ignore_errors' => true],
            'https' => ['timeout' => $timeout]]);
        $body = @file_get_contents($url, false, $ctx);
        return is_string($body) && $body !== '' ? $body : null;
    }

    /** Default fetcher since 27.12.2026: RoboForex candles. symbol => ['m15'=>parsed|null, 'h1'=>parsed|null]. Conversion symbols need only h1. */
    public static function fetchSymbol(string $sym): array
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $m15 = in_array($sym, self::PAIRS, true) ? ForexRoboV1::series($sym, 'M15', 35 * 86400) : null;
        $h1 = ForexRoboV1::series($sym, 'H1', 100 * 86400);
        return ['m15' => $m15, 'h1' => $h1];
    }

    /**
     * One-time switch to RoboForex (27.12.2026): replace the stored Yahoo candle history with RoboForex candles.
     * Trades, balances, markers (last_processed_bar) and events are kept; nothing is replayed here.
     * Returns null if any needed series could not be loaded (state must stay unchanged).
     */
    public static function rebuildRobo(array $state, int $now): ?array
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $new = [];
        foreach (self::SYMBOLS as $p) {
            $wantM15 = in_array($p, self::PAIRS, true) || !empty($state['data'][$p]['m15']);
            $m15 = null;
            if ($wantM15) {
                $m15 = ForexRoboV1::series($p, 'M15', 45 * 86400, $now);
                if ($m15 === null) return null;
            }
            $h1 = ForexRoboV1::series($p, 'H1', 120 * 86400, $now);
            if ($h1 === null) return null;
            $new[$p] = [$m15, $h1];
        }
        foreach ($new as $p => [$m15, $h1]) {
            if ($m15 !== null) {
                $state['data'][$p]['m15'] = [];
                foreach ($m15['bars'] as $t => $b) if (((int)$t) % 900 === 0) $state['data'][$p]['m15'][(string)$t] = $b;
            }
            $state['data'][$p]['h1'] = [];
            foreach ($h1['bars'] as $t => $b) if (((int)$t) % 3600 === 0) $state['data'][$p]['h1'][(string)$t] = $b;
            $src = $m15 ?? $h1;
            $state['data'][$p]['price'] = $src['price'];
            $state['data'][$p]['price_time'] = $src['time'];
        }
        $state['candle_source'] = ForexRoboV1::SOURCE;
        $state['candle_rebuilt_at'] = gmdate('c', $now);
        $state['source'] = 'RoboForex, 15-minute and 60-minute bars';
        return $state;
    }

    /** Parse FF weekly JSON into all timed events [['ts'=>int,'ccy'=>string,'title'=>string,'impact'=>string]]. Null if invalid. */
    public static function parseNews(string $json): ?array
    {
        $j = json_decode($json, true);
        if (!is_array($j) || !$j) return null;
        $out = []; $seen = 0; $maxTs = 0;
        foreach ($j as $e) {
            if (!is_array($e) || !isset($e['date'], $e['country'])) continue;
            $seen++;
            try { $ts = (new DateTimeImmutable((string)$e['date']))->getTimestamp(); } catch (Throwable $x) { continue; }
            $maxTs = max($maxTs, $ts);
            $impact = (string)($e['impact'] ?? '');
            if ($impact === 'Holiday') continue;
            $out[] = ['ts' => $ts, 'ccy' => strtoupper((string)$e['country']), 'title' => (string)($e['title'] ?? ''), 'impact' => $impact];
        }
        if (!$seen) return null;
        return ['events' => $out, 'week_end' => $maxTs, 'total' => $seen];
    }

    /** Central-bank rate decision (not minutes, speeches, accounts). */
    public static function isCentralBankDecision(string $title): bool
    {
        $t = strtolower($title);
        if (preg_match('/minutes|speaks|speech|testif|accounts|summary of deliberations|hearings|bulletin|survey|review/', $t)) return false;
        return (bool)preg_match('/official bank rate|official cash rate|cash rate|overnight rate|policy rate|main refinancing rate|rate statement|monetary policy statement|monetary policy assessment|monetary policy summary|monetary policy report|interest rate decision|rate decision|bank rate votes|federal funds rate|fomc statement|press conference/', $t);
    }

    /** Inflation release (CPI / HICP / inflation rate), excluding expectations. */
    public static function isInflation(string $title): bool
    {
        $t = strtolower($title);
        if (str_contains($t, 'expectation')) return false;
        return (bool)preg_match('/\bcpi\b|\bhicp\b|inflation rate|consumer price/', $t);
    }

    public static function isRelevantNews(array $e): bool
    {
        return in_array($e['ccy'], ['EUR', 'GBP', 'CHF', 'AUD', 'NZD', 'CAD'], true)
            && (self::isCentralBankDecision((string)$e['title']) || self::isInflation((string)$e['title']));
    }

    // ------------------------------------------------------------------ time helpers

    public static function kyiv(int $ts): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Kyiv'));
    }
    public static function kyivMinutes(int $ts): int { $d = self::kyiv($ts); return (int)$d->format('G') * 60 + (int)$d->format('i'); }
    public static function kyivDay(int $ts): string { return self::kyiv($ts)->format('Y-m-d'); }

    /** 23:30–00:30 Kyiv: spreads widen around midnight. */
    public static function inMidnight(int $ts): bool
    {
        $m = self::kyivMinutes($ts);
        return $m >= 23 * 60 + 30 || $m < 30;
    }

    /** Number of swap charges between open and close: rollover 17:00 New York, Mon–Fri, Wednesday triple. */
    public static function rollovers(int $open, int $close): int
    {
        $ny = new DateTimeZone('America/New_York');
        $d = (new DateTimeImmutable('@' . $open))->setTimezone($ny)->setTime(0, 0)->modify('-1 day');
        $n = 0;
        for ($k = 0; $k < 400; $k++, $d = $d->modify('+1 day')) {
            $r = $d->setTime(17, 0)->getTimestamp();
            if ($r > $close) break;
            $w = (int)$d->format('N');
            if ($r > $open && $w <= 5) $n += $w === 3 ? 3 : 1;
        }
        return $n;
    }

    // ------------------------------------------------------------------ series helpers

    /** Bars of $sym/$kind as list [t,o,h,l,c] sorted, optionally only those with start <= $upto. */
    public static function series(array $state, string $sym, string $kind, ?int $upto = null, int $step = 0): array
    {
        $out = [];
        foreach (($state['data'][$sym][$kind] ?? []) as $t => $b) {
            $t = (int)$t;
            if ($step && $t % $step !== 0) continue;
            if ($upto !== null && $t > $upto) continue;
            $out[] = [$t, (float)$b[0], (float)$b[1], (float)$b[2], (float)$b[3]];
        }
        return $out;
    }

    /** H4 bars aggregated from H1 bars (UTC boundaries). Only H4 bars fully ended by $until (unix) are returned. */
    public static function h4(array $h1, int $until): array
    {
        $g = [];
        foreach ($h1 as $b) {
            if ($b[0] + 3600 > $until) continue;
            $k = intdiv($b[0], 14400) * 14400;
            if (!isset($g[$k])) $g[$k] = [$k, $b[1], $b[2], $b[3], $b[4]];
            else { $g[$k][2] = max($g[$k][2], $b[2]); $g[$k][3] = min($g[$k][3], $b[3]); $g[$k][4] = $b[4]; }
        }
        ksort($g);
        $out = [];
        foreach ($g as $k => $x) if ($k + 14400 <= $until) $out[] = $x;
        return $out;
    }

    /** Bollinger at index $i: [middle, upper, lower] or null. Population standard deviation. */
    public static function bollinger(array $closes, int $i, int $n = self::BB_N, float $k = self::BB_K): ?array
    {
        if ($i < $n - 1) return null;
        $sum = 0.0;
        for ($j = $i - $n + 1; $j <= $i; $j++) $sum += $closes[$j];
        $m = $sum / $n; $v = 0.0;
        for ($j = $i - $n + 1; $j <= $i; $j++) $v += ($closes[$j] - $m) ** 2;
        $sd = sqrt($v / $n);
        return [$m, $m + $k * $sd, $m - $k * $sd];
    }

    /** Wilder ATR(14) per bar index. */
    public static function atrSeries(array $bars, int $n = self::ATR_N): array
    {
        $out = array_fill(0, count($bars), null); $trs = []; $a = null;
        for ($i = 1; $i < count($bars); $i++) {
            $tr = max($bars[$i][2] - $bars[$i][3], abs($bars[$i][2] - $bars[$i - 1][4]), abs($bars[$i][3] - $bars[$i - 1][4]));
            $trs[] = $tr;
            if (count($trs) === $n) $a = array_sum($trs) / $n;
            elseif (count($trs) > $n) $a = ($a * ($n - 1) + $tr) / $n;
            else continue;
            $out[$i] = $a;
        }
        return $out;
    }

    /** Wilder ADX(14) per bar index. */
    public static function adxSeries(array $bars, int $n = self::ADX_N): array
    {
        $N = count($bars);
        $out = array_fill(0, $N, null);
        if ($N < 2 * $n + 1) return $out;
        $trs = []; $pdm = []; $mdm = [];
        for ($i = 1; $i < $N; $i++) {
            $up = $bars[$i][2] - $bars[$i - 1][2]; $dn = $bars[$i - 1][3] - $bars[$i][3];
            $pdm[] = ($up > $dn && $up > 0) ? $up : 0.0;
            $mdm[] = ($dn > $up && $dn > 0) ? $dn : 0.0;
            $trs[] = max($bars[$i][2] - $bars[$i][3], abs($bars[$i][2] - $bars[$i - 1][4]), abs($bars[$i][3] - $bars[$i - 1][4]));
        }
        $str = array_sum(array_slice($trs, 0, $n)); $sp = array_sum(array_slice($pdm, 0, $n)); $sm = array_sum(array_slice($mdm, 0, $n));
        $dxs = []; $adx = null;
        for ($i = $n; $i <= count($trs); $i++) {
            if ($i > $n) { $str = $str - $str / $n + $trs[$i - 1]; $sp = $sp - $sp / $n + $pdm[$i - 1]; $sm = $sm - $sm / $n + $mdm[$i - 1]; }
            $pdi = $str ? 100 * $sp / $str : 0.0; $mdi = $str ? 100 * $sm / $str : 0.0;
            $dx = ($pdi + $mdi) ? 100 * abs($pdi - $mdi) / ($pdi + $mdi) : 0.0;
            $dxs[] = $dx;
            if (count($dxs) === $n) $adx = array_sum($dxs) / $n;
            elseif (count($dxs) > $n) $adx = ($adx * ($n - 1) + $dx) / $n;
            if ($adx !== null) $out[$i] = $adx;
        }
        return $out;
    }

    /** Last completed H4 ADX at time $ts. */
    public static function adxH4(array $state, string $pair, int $ts): ?float
    {
        $h1 = self::series($state, $pair, 'h1', null, 3600);
        $key = $pair . '|' . count($h1) . '|' . ($h1 ? $h1[count($h1) - 1][0] . '|' . $h1[0][0] : '') . '|' . intdiv($ts, 3600);
        if (isset(self::$adxCache[$key])) return self::$adxCache[$key];
        $h4 = self::h4($h1, $ts);
        $adx = self::adxSeries($h4);
        $res = null;
        for ($i = count($h4) - 1; $i >= 0; $i--) if ($adx[$i] !== null) { $res = $adx[$i]; break; }
        if (count(self::$adxCache) > 500) self::$adxCache = [];
        return self::$adxCache[$key] = $res;
    }

    /**
     * Signal on completed M15 bar index $i (the return candle): previous candle closed outside a band, this one closed inside.
     * Returns ['dir'=>1|-1, 'mid'=>float] or null.
     */
    public static function signalAt(array $closes, int $i): ?array
    {
        if ($i < self::BB_N) return null;
        $b0 = self::bollinger($closes, $i - 1); $b1 = self::bollinger($closes, $i);
        if ($b0 === null || $b1 === null) return null;
        $inside = $closes[$i] > $b1[2] && $closes[$i] < $b1[1];
        if (!$inside) return null;
        if ($closes[$i - 1] < $b0[2]) return ['dir' => 1, 'mid' => $b1[0]];
        if ($closes[$i - 1] > $b0[1]) return ['dir' => -1, 'mid' => $b1[0]];
        return null;
    }

    // ------------------------------------------------------------------ money

    /** USD value of 1 unit of the quote currency at time $ts (from H1 of the conversion pair). */
    public static function quoteUsd(array $state, string $pair, int $ts): ?float
    {
        $c = self::CONV[$pair];
        $h1 = $state['data'][$c]['h1'] ?? [];
        ksort($h1, SORT_NUMERIC);
        $keys = array_map('intval', array_keys($h1));
        $best = null;
        // binary search: last h1 bar with start + 3600 <= ts
        $lo = 0; $hi = count($keys) - 1;
        while ($lo <= $hi) {
            $m = intdiv($lo + $hi, 2);
            if ($keys[$m] + 3600 <= $ts) { $best = [$keys[$m], (float)$h1[array_keys($h1)[$m]][3]]; $lo = $m + 1; } else $hi = $m - 1;
        }
        if ($best === null) {
            $px = $state['data'][$c]['price'] ?? null;
            if (!$px) return null;
            $best = [0, (float)$px];
        }
        $q = substr($pair, 3, 3);
        return $q === 'GBP' ? $best[1] : 1.0 / $best[1];
    }

    public static function equity(array $state): float
    {
        return self::START_DEPOSIT + (float)($state['totals']['realized_usd'] ?? 0.0);
    }

    // ------------------------------------------------------------------ state

    public static function emptyState(): array
    {
        $data = [];
        foreach (self::SYMBOLS as $s) $data[$s] = ['m15' => [], 'h1' => [], 'price' => null, 'price_time' => null];
        return ['version' => self::VERSION, 'strategy' => self::STRATEGY_ID, 'created_at' => gmdate('c'), 'updated_at' => null,
            'source' => 'RoboForex, 15-minute and 60-minute bars', 'data' => $data, 'open' => [], 'pending' => [], 'trade_seq' => 0,
            'closed' => [], 'events' => [], 'pairs_status' => [], 'news' => ['fetched_at' => null, 'ok' => false, 'events' => [], 'error' => null],
            'totals' => ['trades' => 0, 'wins' => 0, 'losses' => 0, 'realized_usd' => 0.0, 'gross_usd' => 0.0, 'spread_usd' => 0.0, 'swap_usd' => 0.0],
            'quotes' => ['fetched_at' => null, 'ok_pairs' => [], 'failed_pairs' => [], 'error' => null], 'last_processed_bar' => null];
    }

    public static function loadState(string $file): array
    {
        if (!is_file($file)) return self::emptyState();
        $j = json_decode((string)file_get_contents($file), true);
        if (!is_array($j)) throw new RuntimeException('Forex state file is corrupt');
        if (($j['strategy'] ?? '') !== self::STRATEGY_ID) {
            $prev = (string)($j['strategy'] ?? '');
            $tag = $prev === 'scalp_corr_pa_ema50' ? 'scalp_corr_pa_ema50' : ($prev !== '' ? preg_replace('/[^a-z0-9_]/i', '', $prev) : 'legacy');
            $arch = dirname($file) . '/basket_archive_' . $tag . '_' . gmdate('Ymd_His') . '.json';
            if (!is_file($arch)) @copy($file, $arch);
            $s = self::emptyState();
            $name = $prev === 'scalp_corr_pa_ema50' ? 'Кореляція + Price Action + EMA 50' : ($prev !== '' ? $prev : '1 доллар у корзину');
            self::event($s, 'switch', 'Попередню стратегію «' . $name . '» вимкнено; її стан збережено в архіві ' . basename($arch) . '. Запущено «' . self::STRATEGY_NAME . '».');
            return $s;
        }
        return $j + self::emptyState();
    }

    public static function saveState(string $file, array $state): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Cannot create state dir');
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)) === false) throw new RuntimeException('Cannot write state');
        if (!rename($tmp, $file)) throw new RuntimeException('Cannot replace state');
    }

    private static function event(array &$state, string $type, string $text, ?string $at = null): void
    {
        $state['events'][] = ['at' => $at ?? gmdate('c'), 'type' => $type, 'text' => $text];
        if (count($state['events']) > 300) $state['events'] = array_slice($state['events'], -300);
    }

    // ------------------------------------------------------------------ news

    public static function newsUsable(array $state, int $now): bool
    {
        $n = $state['news'] ?? [];
        if (empty($n['ok']) || empty($n['fetched_at'])) return false;
        if ($now - strtotime((string)$n['fetched_at']) > self::NEWS_MAX_AGE) return false;
        if (!empty($n['week_end']) && $now > (int)$n['week_end'] + 2 * 86400) return false;
        return true;
    }

    /** Relevant news (CB decision / inflation) for currencies of the pair within ±15 min of $ts, or null. */
    public static function newsBlock(array $state, string $pair, int $ts): ?array
    {
        $ccys = [substr($pair, 0, 3), substr($pair, 3, 3)];
        foreach (($state['news']['events'] ?? []) as $e) {
            if (in_array($e['ccy'], $ccys, true) && abs($ts - (int)$e['ts']) <= self::NEWS_PAD && self::isRelevantNews($e)) return $e;
        }
        return null;
    }

    // ------------------------------------------------------------------ strategy

    private static function barAt(array $state, string $pair, int $t): ?array
    {
        $b = $state['data'][$pair]['m15'][(string)$t] ?? $state['data'][$pair]['m15'][$t] ?? null;
        return $b ? [(float)$b[0], (float)$b[1], (float)$b[2], (float)$b[3]] : null;
    }

    private static function openPairs(array $state): array
    {
        return array_map(static fn($o) => $o['pair'], $state['open']);
    }

    private static function pnlQuote(array $o, float $price): float { return $o['dir'] * $o['units'] * ($price - $o['entry']); }

    private static function closeTrade(array &$state, int $idx, float $price, int $ts, string $reason): void
    {
        $o = $state['open'][$idx];
        $conv = self::quoteUsd($state, $o['pair'], $ts) ?? (float)($o['conv'] ?? 1.0);
        $gross = self::pnlQuote($o, $price) * $conv;
        $spread = self::SPREAD_PIPS[$o['pair']] * self::pip($o['pair']) * $o['units'] * $conv;
        $nights = self::rollovers(strtotime($o['opened_at']), $ts);
        $pts = self::SWAP_POINTS[$o['pair']][$o['dir'] === 1 ? 0 : 1];
        $swap = $nights * $pts * self::POINT * $o['units'] * $conv;
        $net = $gross - $spread + $swap;
        $pips = $o['dir'] * ($price - $o['entry']) / self::pip($o['pair']);
        $o['exit'] = $price; $o['exit_at'] = gmdate('c', $ts); $o['exit_reason'] = $reason;
        $o['gross_usd'] = $gross; $o['spread_usd'] = $spread; $o['swap_usd'] = $swap; $o['nights'] = $nights;
        $o['pnl_usd'] = $net; $o['pips'] = $pips; $o['held_seconds'] = max(0, $ts - strtotime($o['opened_at']));
        $state['closed'][] = $o;
        if (count($state['closed']) > 500) $state['closed'] = array_slice($state['closed'], -500);
        array_splice($state['open'], $idx, 1);
        $state['totals']['trades']++;
        $state['totals']['realized_usd'] += $net;
        $state['totals']['gross_usd'] = (float)($state['totals']['gross_usd'] ?? 0) + $gross;
        $state['totals']['spread_usd'] = (float)($state['totals']['spread_usd'] ?? 0) + $spread;
        $state['totals']['swap_usd'] = (float)($state['totals']['swap_usd'] ?? 0) + $swap;
        if ($net > 0) $state['totals']['wins']++; elseif ($net < 0) $state['totals']['losses']++;
        self::event($state, 'close', sprintf('Закрито %s %s #%d: %s, %+.1f п., нетто %+.2f USD (спред −%.2f, своп %+.2f)', $o['pair'], $o['dir'] === 1 ? 'купівля' : 'продаж', $o['id'], $reason,
            $pips, $net, $spread, $swap), gmdate('c', $ts));
    }

    /** Fill pending entries at the open of bar $t. Pairs processed in PAIRS order. */
    private static function fillPending(array &$state, int $t): void
    {
        $keep = [];
        $order = array_flip(self::PAIRS);
        usort($state['pending'], static fn($a, $b) => $order[$a['pair']] <=> $order[$b['pair']]);
        foreach ($state['pending'] as $p) {
            if ($p['entry_bar'] > $t) { $keep[] = $p; continue; }
            $pair = $p['pair'];
            $bar = self::barAt($state, $pair, $t);
            $why = null;
            if ($p['entry_bar'] < $t || $bar === null) $why = 'наступна свічка відсутня';
            $open = self::openPairs($state);
            if (!$why && in_array($pair, $open, true)) $why = 'вже відкрита угода по цій парі';
            if (!$why && count($open) >= self::MAX_OPEN) $why = 'досягнуто сумарний ризик 1.5% (3 угоди)';
            if (!$why && in_array($pair, ['AUDCAD', 'AUDNZD'], true) && in_array($pair === 'AUDCAD' ? 'AUDNZD' : 'AUDCAD', $open, true)) $why = 'AUDCAD і AUDNZD разом не відкриваються';
            if (!$why && self::inMidnight($t)) $why = 'близько опівночі за Києвом (23:30–00:30)';
            if (!$why && !self::newsUsable($state, $t) && !self::newsUsable($state, time())) $why = 'календар новин недоступний';
            if (!$why && ($nb = self::newsBlock($state, $pair, $t))) $why = 'новини: ' . $nb['ccy'] . ' ' . $nb['title'];
            if (!$why && class_exists('ForexLearnV1')) { try { if (ForexLearnV1::blocked(ForexLearnV1::stateDir(), 'meanrev', $pair, $t)) $why = 'блок «пара + години» вимкнено навчанням'; } catch (Throwable $e) {} }
            $d = (int)$p['dir'];
            if (!$why) {
                $entry = $bar[0];
                $sl = $entry - $d * self::SL_ATR * $p['atr'];
                $tp = (float)$p['mid'];
                if ($d * ($tp - $entry) <= 0) $why = 'середня лінія вже не в бік угоди';
            }
            if ($why) {
                self::event($state, 'skip', sprintf('%s: вхід скасовано — %s', $pair, $why), gmdate('c', $t));
                $state['pairs_status'][$pair] = ['status' => 'пропуск', 'reason' => 'вхід скасовано — ' . $why, 'bar' => gmdate('c', $t)];
                continue;
            }
            $conv = self::quoteUsd($state, $pair, $t);
            if ($conv === null || $conv <= 0) {
                self::event($state, 'skip', sprintf('%s: вхід скасовано — немає курсу перерахунку в USD', $pair), gmdate('c', $t));
                continue;
            }
            $equity = self::equity($state);
            $riskUsd = $equity * self::RISK_PCT;
            $stopDist = self::SL_ATR * $p['atr'];
            $units = $riskUsd / ($stopDist * $conv);
            $state['trade_seq']++;
            $pip = self::pip($pair);
            $state['open'][] = ['id' => $state['trade_seq'], 'pair' => $pair, 'dir' => $d, 'entry' => $entry, 'opened_at' => gmdate('c', $t),
                'units' => $units, 'lots' => $units / 100000.0, 'risk_usd' => $riskUsd, 'equity_at_entry' => $equity, 'conv' => $conv,
                'sl' => $sl, 'tp' => $tp, 'atr' => $p['atr'], 'adx_h4' => $p['adx'], 'sl_pips' => round($stopDist / $pip, 1),
                'tp_pips' => round($d * ($tp - $entry) / $pip, 1), 'bars' => 0, 'signal_bar' => $p['signal_bar']];
            self::event($state, 'open', sprintf('Відкрито %s %s #%d по %.5f, SL %.5f (%.1f п.), TP %.5f (середня лінія, %.1f п.), обсяг %.4f лота, ризик %.2f USD', $pair,
                $d === 1 ? 'купівля' : 'продаж', $state['trade_seq'], $entry, $sl, $stopDist / $pip, $tp, $d * ($tp - $entry) / $pip, $units / 100000.0, $riskUsd), gmdate('c', $t));
        }
        $state['pending'] = $keep;
    }

    /** Manage open trades over bar $t. SL first when SL and TP are both touched. */
    private static function manage(array &$state, int $t): void
    {
        $ids = array_map(static fn($o) => $o['id'], $state['open']);
        foreach ($ids as $id) {
            $i = null;
            foreach ($state['open'] as $k => $x) if ($x['id'] === $id) { $i = $k; break; }
            if ($i === null) continue;   // closed earlier in this bar
            $o = $state['open'][$i];
            $b = self::barAt($state, $o['pair'], $t);
            if ($b === null) continue;
            [$op, $h, $l, $c] = $b;
            $state['open'][$i]['bars'] = (int)$o['bars'] + 1;
            $bars = (int)$o['bars'] + 1;
            $end = $t + 900;
            $ex = null;
            if ($o['dir'] === 1) {
                if ($op <= $o['sl']) $ex = [$op, 'стоп-лос (розрив)'];
                elseif ($l <= $o['sl']) $ex = [$o['sl'], 'стоп-лос'];
                elseif ($op >= $o['tp']) $ex = [$op, 'тейк (розрив)'];
                elseif ($h >= $o['tp']) $ex = [$o['tp'], 'тейк'];
            } else {
                if ($op >= $o['sl']) $ex = [$op, 'стоп-лос (розрив)'];
                elseif ($h >= $o['sl']) $ex = [$o['sl'], 'стоп-лос'];
                elseif ($op <= $o['tp']) $ex = [$op, 'тейк (розрив)'];
                elseif ($l <= $o['tp']) $ex = [$o['tp'], 'тейк'];
            }
            if (!$ex && $bars >= self::MAX_HOLD_BARS) $ex = [$c, '30 свічок без повернення'];
            if ($ex) self::closeTrade($state, $i, (float)$ex[0], $end, $ex[1]);
        }
        $state['open'] = array_values($state['open']);
    }

    /** Evaluate signals on the M15 bar starting at $t (closed at $t+900). */
    private static function signals(array &$state, int $t): void
    {
        $sigT = $t + 900;
        foreach (self::PAIRS as $pair) {
            $m15 = self::series($state, $pair, 'm15', $t, 900);
            $n = count($m15);
            $st = ['status' => 'очікування', 'reason' => '', 'bar' => gmdate('c', $t)];
            if ($n < self::BB_N + 2 || $m15[$n - 1][0] !== $t) { $st['reason'] = $n < self::BB_N + 2 ? 'мало історії M15' : 'немає свічки M15'; $state['pairs_status'][$pair] = $st + self::indicators($state, $pair, $m15, $sigT); continue; }
            $closes = array_column($m15, 4);
            $ind = self::indicators($state, $pair, $m15, $sigT);
            $sig = self::signalAt($closes, $n - 1);
            $open = self::openPairs($state);
            if (in_array($pair, $open, true)) { $state['pairs_status'][$pair] = ['status' => 'в угоді', 'reason' => 'угода відкрита', 'bar' => gmdate('c', $t)] + $ind; continue; }
            if (!$sig) {
                $b = self::bollinger($closes, $n - 1);
                $pos = $b ? ($closes[$n - 1] > $b[1] ? 'закриття вище верхньої смуги' : ($closes[$n - 1] < $b[2] ? 'закриття нижче нижньої смуги' : 'ціна всередині смуг')) : '';
                $state['pairs_status'][$pair] = ['status' => 'немає сигналу', 'reason' => $pos, 'bar' => gmdate('c', $t)] + $ind;
                continue;
            }
            $dirTxt = $sig['dir'] === 1 ? 'купівля' : 'продаж';
            $adx = $ind['adx_h4'];
            if ($adx === null) { $state['pairs_status'][$pair] = ['status' => 'пропуск', 'reason' => $dirTxt . ': немає ADX H4', 'bar' => gmdate('c', $t)] + $ind; continue; }
            if ($adx >= self::ADX_MAX) {
                $state['pairs_status'][$pair] = ['status' => 'пропуск', 'reason' => sprintf('%s: ADX(14) H4 %.1f ≥ 25 (сильний тренд)', $dirTxt, $adx), 'bar' => gmdate('c', $t)] + $ind;
                self::event($state, 'skip', sprintf('%s: сигнал на %s, але ADX(14) H4 %.1f ≥ 25', $pair, $dirTxt, $adx), gmdate('c', $sigT));
                continue;
            }
            $atr = self::atrSeries($m15)[$n - 1] ?? null;
            if ($atr === null || $atr <= 0) { $state['pairs_status'][$pair] = ['status' => 'пропуск', 'reason' => 'немає ATR', 'bar' => gmdate('c', $t)] + $ind; continue; }
            // entry bar = next M15 slot
            $state['pending'] = array_values(array_filter($state['pending'], static fn($p) => $p['pair'] !== $pair));
            $state['pending'][] = ['pair' => $pair, 'dir' => $sig['dir'], 'mid' => $sig['mid'], 'atr' => $atr, 'adx' => $adx, 'entry_bar' => $t + 900, 'signal_bar' => gmdate('c', $t)];
            $state['pairs_status'][$pair] = ['status' => 'сигнал', 'reason' => sprintf('%s: повернення всередину смуг, ADX H4 %.1f; вхід на відкритті наступної свічки', $dirTxt, $adx), 'bar' => gmdate('c', $t)] + $ind;
            self::event($state, 'signal', sprintf('%s: сигнал на %s, ADX H4 %.1f, вхід на відкритті наступної свічки M15', $pair, $dirTxt, $adx), gmdate('c', $sigT));
        }
    }

    private static function indicators(array $state, string $pair, array $m15, int $sigT): array
    {
        $n = count($m15);
        $closes = array_column($m15, 4);
        $b = $n ? self::bollinger($closes, $n - 1) : null;
        $atr = $n ? (self::atrSeries($m15)[$n - 1] ?? null) : null;
        return ['close' => $n ? $closes[$n - 1] : null, 'bb_mid' => $b[0] ?? null, 'bb_up' => $b[1] ?? null, 'bb_low' => $b[2] ?? null,
            'atr' => $atr, 'adx_h4' => self::adxH4($state, $pair, $sigT)];
    }

    /** Process one M15 bar starting at $t. */
    public static function processBar(array $state, int $t): array
    {
        self::fillPending($state, $t);
        self::manage($state, $t);
        self::signals($state, $t);
        $state['updated_at'] = gmdate('c', $t + 900);
        return $state;
    }

    public static function completedBars(array $state, int $now): array
    {
        $set = [];
        foreach (self::PAIRS as $p) foreach (($state['data'][$p]['m15'] ?? []) as $t => $_) {
            $t = (int)$t;
            if ($t % 900 === 0 && $t + 900 <= $now) $set[$t] = true;
        }
        $bars = array_keys($set); sort($bars);
        return $bars;
    }

    public static function replay(array $state, int $now): array
    {
        $done = self::completedBars($state, $now);
        if (!$done) return $state;
        $latest = end($done);
        $marker = $state['last_processed_bar'];
        if ($marker === null) $marker = $latest - 900;   // fresh start: begin with the latest completed bar, no back-trading
        $marker = (int)$marker;
        $todo = array_values(array_filter($done, static fn($t) => $t > $marker));
        $c0 = count($state['closed']); $o0 = (int)$state['trade_seq'];
        foreach ($todo as $t) {
            foreach (self::SYMBOLS as $p) {
                $best = null;
                foreach (($state['data'][$p]['m15'] ?? []) as $k => $b) { $k = (int)$k; if ($k <= $t && ($best === null || $k > $best[0])) $best = [$k, (float)$b[3]]; }
                if ($best && in_array($p, self::PAIRS, true)) { $state['data'][$p]['price'] = $best[1]; $state['data'][$p]['price_time'] = $best[0] + 900; }
            }
            $state = self::processBar($state, $t);
            $state['last_processed_bar'] = $t;
        }
        if (!$todo && $state['last_processed_bar'] === null) $state['last_processed_bar'] = $marker;
        $state['replay'] = ['at' => gmdate('c', $now), 'bars' => count($todo), 'from' => $todo ? gmdate('c', $todo[0]) : null,
            'to' => $todo ? gmdate('c', end($todo)) : null, 'closed' => count($state['closed']) - $c0, 'opened' => (int)$state['trade_seq'] - $o0];
        return $state;
    }

    public static function tick(string $file, ?callable $fetcher = null, ?int $now = null, bool $force = false, string $source = 'page', ?callable $newsFetcher = null): array
    {
        $now = $now ?? time();
        $dir = dirname($file);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $lock = fopen($dir . '/.basket.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $state = self::loadState($file);
            if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
            if (!ForexRoboV1::switched($state)) {
                $rb = self::rebuildRobo($state, $now);
                if ($rb === null) {
                    // RoboForex history unavailable: keep the saved state untouched and do not calculate on old-source candles.
                    $state['quotes']['error'] = 'RoboForex: історію свічок не завантажено, перехід відкладено ' . gmdate('c', $now);
                    self::strat2($file, $now, $source);
                    return $state;
                }
                $state = $rb;
                $force = true;
            }
            $last = $state['quotes']['fetched_at'] ?? null;
            if (!$force && $last && ($now - strtotime($last)) < self::MIN_FETCH_GAP && $source !== 'switch') { self::strat2($file, $now, $source); return $state; }
            $fetcher = $fetcher ?? static fn(string $p) => self::fetchSymbol($p);
            $ok = []; $bad = [];
            foreach (self::SYMBOLS as $p) {
                $q = null;
                try { $q = $fetcher($p); } catch (Throwable $e) { $q = null; }
                $got = false;
                foreach (['m15', 'h1'] as $kind) {
                    if (empty($q[$kind]['bars'])) continue;
                    $got = true;
                    $step = $kind === 'm15' ? 900 : 3600;
                    foreach ($q[$kind]['bars'] as $t => $b) if (((int)$t) % $step === 0) $state['data'][$p][$kind][(string)$t] = $b;
                    ksort($state['data'][$p][$kind], SORT_NUMERIC);
                    $max = $kind === 'm15' ? self::MAX_M15 : self::MAX_H1;
                    if (count($state['data'][$p][$kind]) > $max) $state['data'][$p][$kind] = array_slice($state['data'][$p][$kind], -$max, null, true);
                }
                if ($got) {
                    $ok[] = $p;
                    $src = $q['m15'] ?? $q['h1'];
                    if ($src) { $state['data'][$p]['price'] = $src['price']; $state['data'][$p]['price_time'] = $src['time']; }
                } else $bad[] = $p;
            }
            $state['quotes'] = ['fetched_at' => gmdate('c', $now), 'ok_pairs' => $ok, 'failed_pairs' => $bad,
                'error' => $bad ? ('Немає котирувань: ' . implode(', ', $bad)) : null];
            // news calendar
            $nf = $state['news']['fetched_at'] ?? null;
            if (!$nf || $now - strtotime((string)$nf) >= self::NEWS_REFRESH || empty($state['news']['ok'])) {
                $newsFetcher = $newsFetcher ?? static fn() => self::httpGet(self::NEWS_URL, 12);
                $body = null;
                try { $body = $newsFetcher(); } catch (Throwable $e) { $body = null; }
                $pn = is_string($body) ? self::parseNews($body) : null;
                if ($pn !== null) {
                    $state['news'] = ['fetched_at' => gmdate('c', $now), 'ok' => true, 'events' => $pn['events'], 'error' => null, 'week_end' => $pn['week_end'], 'total' => $pn['total']];
                } else {
                    $state['news']['error'] = 'не вдалося завантажити календар ' . gmdate('c', $now);
                    $state['news']['last_try'] = gmdate('c', $now);
                }
            }
            $state = self::replay($state, $now);
            $state['last_tick'] = ['at' => gmdate('c', $now), 'source' => $source];
            if ($source === 'cron') $state['last_cron_tick'] = ['at' => gmdate('c', $now)] + ($state['replay'] ?? []);
            self::saveState($file, $state);
            self::strat2($file, $now, $source);
            return $state;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /** Strategy No. 2 (A «Коридор» and B Z-score), added 24.12.2026. Own state file strat2.json; failures never affect this strategy. */
    private static function strat2(string $file, int $now, string $source): void
    {
        $dir = dirname($file);
        if (class_exists('ForexLearnV1')) ForexLearnV1::$dir = $dir;
        try {
            $lib = __DIR__ . '/ForexStrat2V1.php';
            if (is_file($lib)) {
                require_once $lib;
                ForexStrat2V1::tick(dirname($file) . '/strat2.json', $file, $now, $source);
            }
        } catch (Throwable $e) {
            error_log('BETS forex strategy 2: ' . get_class($e));
        }
        // Scalping (main «Трендовий відкат M5» + backup «Азійський діапазон»), added 24.12.2026. Own state scalp.json.
        try {
            $lib = __DIR__ . '/ForexScalpV1.php';
            if (is_file($lib)) {
                require_once $lib;
                ForexScalpV1::tick(dirname($file) . '/scalp.json', $file, $now, $source);
            }
        } catch (Throwable $e) {
            error_log('BETS forex scalping: ' . get_class($e));
        }
        // «Ціна − SMA» (filter on, author stacking) and Double Bollinger (code, D1), added 25.12.2026. Own state extra.json.
        try {
            $lib = __DIR__ . '/ForexExtraV1.php';
            if (is_file($lib)) {
                require_once $lib;
                ForexExtraV1::tick(dirname($file) . '/extra.json', $now, $source);
            }
        } catch (Throwable $e) {
            error_log('BETS forex extra strategies: ' . get_class($e));
        }
        // Asian Breakout, XAUUSD and GBPUSD only, added 25.12.2026. Own state asian.json.
        try {
            $lib = __DIR__ . '/ForexAsianV1.php';
            if (is_file($lib)) {
                require_once $lib;
                ForexAsianV1::tick(dirname($file) . '/asian.json', $now, $source);
            }
        } catch (Throwable $e) {
            error_log('BETS forex asian breakout: ' . get_class($e));
        }
        // «Сигнали FX.co, фіксовані правила», added 27.12.2026. Own state fxco.json.
        try {
            $lib = __DIR__ . '/ForexFxcoV1.php';
            if (is_file($lib)) {
                require_once $lib;
                ForexFxcoV1::tick(dirname($file) . '/fxco.json', $now, $source);
            }
        } catch (Throwable $e) {
            error_log('BETS forex fx.co signals: ' . get_class($e));
        }
        // Daily self-learning of every strategy, added 24.12.2026. Failures never affect trading.
        try {
            $lib = __DIR__ . '/ForexLearnV1.php';
            if (is_file($lib)) {
                require_once $lib;
                ForexLearnV1::$dir = $dir;
                ForexLearnV1::maybeRun($dir, $now, $source);
            }
        } catch (Throwable $e) {
            error_log('BETS forex learning: ' . get_class($e));
        }
    }

    private static function extraMonitor(): array
    {
        $out = ['scalp' => null, 'learn' => null, 'extra' => null, 'asian' => null, 'fxco' => null];
        $dir = dirname(__DIR__, 2) . '/storage/private/forex';
        try {
            $lib = __DIR__ . '/ForexScalpV1.php';
            if (is_file($lib)) { require_once $lib; if (is_file($dir . '/scalp.json')) $out['scalp'] = ForexScalpV1::monitorFile($dir . '/scalp.json'); }
        } catch (Throwable $e) { $out['scalp'] = ['ok' => false]; }
        try {
            $lib = __DIR__ . '/ForexLearnV1.php';
            if (is_file($lib)) { require_once $lib; $out['learn'] = ForexLearnV1::monitor($dir, time()); }
        } catch (Throwable $e) { $out['learn'] = ['ok' => false]; }
        try {
            $lib = __DIR__ . '/ForexExtraV1.php';
            if (is_file($lib)) { require_once $lib; if (is_file($dir . '/extra.json')) $out['extra'] = ForexExtraV1::monitorFile($dir . '/extra.json'); }
        } catch (Throwable $e) { $out['extra'] = ['ok' => false]; }
        try {
            $lib = __DIR__ . '/ForexAsianV1.php';
            if (is_file($lib)) { require_once $lib; if (is_file($dir . '/asian.json')) $out['asian'] = ForexAsianV1::monitorFile($dir . '/asian.json'); }
        } catch (Throwable $e) { $out['asian'] = ['ok' => false]; }
        try {
            $lib = __DIR__ . '/ForexFxcoV1.php';
            if (is_file($lib)) { require_once $lib; if (is_file($dir . '/fxco.json')) $out['fxco'] = ForexFxcoV1::monitorFile($dir . '/fxco.json'); }
        } catch (Throwable $e) { $out['fxco'] = ['ok' => false]; }
        return $out;
    }

    public static function monitor(array $state): array
    {
        $now = time();
        $open = [];
        foreach ($state['open'] as $o) {
            $px = $state['data'][$o['pair']]['price'] ?? null;
            $o['price'] = $px;
            $conv = self::quoteUsd($state, $o['pair'], $now) ?? (float)$o['conv'];
            $o['pnl_usd'] = $px === null ? null : self::pnlQuote($o, (float)$px) * $conv - self::SPREAD_PIPS[$o['pair']] * self::pip($o['pair']) * $o['units'] * $conv;
            $o['pips_now'] = $px === null ? null : $o['dir'] * ($px - $o['entry']) / self::pip($o['pair']);
            $open[] = $o;
        }
        $pairs = [];
        foreach (self::PAIRS as $p) {
            $s = $state['pairs_status'][$p] ?? [];
            $pend = null;
            foreach ($state['pending'] as $q) if ($q['pair'] === $p) $pend = $q;
            $pairs[] = ['pair' => $p, 'price' => $state['data'][$p]['price'] ?? null, 'status' => $s['status'] ?? '—', 'reason' => $s['reason'] ?? 'ще не оцінено',
                'close' => $s['close'] ?? null, 'bb_mid' => $s['bb_mid'] ?? null, 'bb_up' => $s['bb_up'] ?? null, 'bb_low' => $s['bb_low'] ?? null,
                'atr' => $s['atr'] ?? null, 'adx_h4' => $s['adx_h4'] ?? null, 'bar' => $s['bar'] ?? null, 'pending' => $pend,
                'spread_pips' => self::SPREAD_PIPS[$p]];
        }
        $news = $state['news'] ?? [];
        $upcoming = [];
        foreach (($news['events'] ?? []) as $e) if ((int)$e['ts'] >= $now - 3600 && self::isRelevantNews($e))
            $upcoming[] = ['at' => gmdate('c', (int)$e['ts']), 'ccy' => $e['ccy'], 'title' => $e['title'], 'kind' => self::isInflation((string)$e['title']) ? 'інфляція' : 'центробанк'];
        usort($upcoming, static fn($x, $y) => strcmp($x['at'], $y['at']));
        $tot = $state['totals'] ?? [];
        return [
            'ok' => true, 'strategy' => self::STRATEGY_NAME, 'strategy_id' => self::STRATEGY_ID, 'updated_at' => $state['updated_at'] ?? null, 'server_time' => gmdate('c'),
            'quotes' => $state['quotes'] ?? null, 'pairs' => $pairs, 'open' => $open, 'pending' => $state['pending'] ?? [],
            'closed' => array_slice(array_reverse($state['closed'] ?? []), 0, 30), 'totals' => $tot,
            'account' => ['deposit' => self::START_DEPOSIT, 'equity' => self::equity($state), 'risk_pct' => self::RISK_PCT * 100, 'risk_usd' => self::equity($state) * self::RISK_PCT,
                'open_risk_usd' => array_sum(array_map(static fn($o) => (float)$o['risk_usd'], $state['open'])), 'max_open' => self::MAX_OPEN],
            'midnight_now' => self::inMidnight($now),
            'news' => ['source' => self::NEWS_SOURCE, 'ok' => self::newsUsable($state, $now), 'fetched_at' => $news['fetched_at'] ?? null,
                'error' => $news['error'] ?? null, 'relevant_count' => count(array_filter($news['events'] ?? [], [self::class, 'isRelevantNews'])), 'upcoming' => array_slice($upcoming, 0, 8)],
            'events' => array_slice(array_reverse($state['events'] ?? []), 0, 30),
            'replay' => $state['replay'] ?? null, 'last_cron_tick' => $state['last_cron_tick'] ?? null,
            'strat2' => self::strat2Monitor(),
        ] + self::extraMonitor();
    }

    private static function strat2Monitor(): ?array
    {
        try {
            $lib = __DIR__ . '/ForexStrat2V1.php';
            if (!is_file($lib)) return null;
            require_once $lib;
            $dir = dirname(__DIR__, 2) . '/storage/private/forex/strat2.json';
            return ForexStrat2V1::monitorFile($dir);
        } catch (Throwable $e) {
            return ['ok' => false];
        }
    }
}
