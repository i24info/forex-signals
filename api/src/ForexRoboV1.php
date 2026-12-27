<?php
declare(strict_types=1);

/**
 * ForexRoboV1 — RoboForex public market data (price.rbtech.pro, the feed of the public RoboForex charts).
 * No login, no account, no orders. Added 27.12.2026.
 *
 *  - quotes:  GET https://price.rbtech.pro/prime/md  -> md[] {s symbol, st time ms, bp bid, ap ask}
 *  - candles: GET https://price.rbtech.pro/prime/{year}/{symbol}/{M5|M15|H1}/b?jsonp=jsonp1&from=i&to=j
 *             -> jsonp1({"status":200,"ohlc":[{"l","h","s","e"}]}); s=open, e=close; null = no bar.
 *    Bar index i counts periods from 31 Dec 22:00 UTC of the previous year (the feed uses UTC+2,
 *    newYearTimezoneOffset 7200 s). Verified against stored Yahoo/fx.co bars: shift 0 gives the best match
 *    (H1 EURUSD corr 0.97, M15 EURGBP 0.94, H1 LTCUSD vs fx.co 0.999), +-1 bar gives ~0.
 *
 * Candles are bid prices. Results use the same shape as ForexBasketV1::parseYahoo():
 *   ['bars' => [ts => [open, high, low, close]], 'price' => bid, 'time' => quote time]
 */
final class ForexRoboV1
{
    public const BASE = 'https://price.rbtech.pro/prime';
    public const TZ_OFFSET = 7200;
    public const SOURCE = 'roboforex';
    public const CHUNK = 1500;          // bars per request (the feed rejects very large ranges)
    public const STEPS = ['M5' => 300, 'M15' => 900, 'H1' => 3600];

    /** FX.co instrument names -> RoboForex symbols (prices only; signals stay from fx.co). */
    public const MAP = ['#Bitcoin' => 'BTCUSD', '#Litecoin' => 'LTCUSD', 'BITCOIN' => 'BTCUSD', 'LITECOIN' => 'LTCUSD'];

    private static ?array $md = null;
    private static bool $mdTried = false;
    private static array $memo = [];
    /** Test hook: callable(string $url): ?string */
    public static $http = null;

    public static function httpGet(string $url, int $timeout = 15): ?string
    {
        if (self::$http !== null) return (self::$http)($url);
        if (function_exists('curl_init')) {
            $h = curl_init($url);
            curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (BETS paper simulation)', CURLOPT_FOLLOWLOCATION => false, CURLOPT_ENCODING => '']);
            $body = curl_exec($h);
            $code = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
            curl_close($h);
            return (is_string($body) && $body !== '' && $code >= 200 && $code < 300) ? $body : null;
        }
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'Mozilla/5.0 (BETS paper simulation)', 'ignore_errors' => true],
            'https' => ['timeout' => $timeout]]);
        $body = @file_get_contents($url, false, $ctx);
        return is_string($body) && $body !== '' ? $body : null;
    }

    public static function symbol(string $ins): string
    {
        if (isset(self::MAP[$ins])) return self::MAP[$ins];
        $s = strtoupper(ltrim($ins, '#'));
        return self::MAP[$s] ?? $s;
    }

    /** All latest quotes: symbol => ['bid'=>, 'ask'=>, 'time'=>]. Empty array if unavailable. */
    public static function quotes(): array
    {
        if (self::$mdTried) return self::$md ?? [];
        self::$mdTried = true;
        $body = self::httpGet(self::BASE . '/md', 12);
        $j = $body === null ? null : json_decode($body, true);
        $out = [];
        foreach (($j['md'] ?? []) as $r) {
            if (!is_array($r) || !isset($r['s'], $r['bp']) || !is_numeric($r['bp']) || (float)$r['bp'] <= 0) continue;
            $t = isset($r['st']) && is_numeric($r['st']) ? intdiv((int)$r['st'], 1000) : time();
            $out[(string)$r['s']] = ['bid' => (float)$r['bp'], 'ask' => isset($r['ap']) && is_numeric($r['ap']) ? (float)$r['ap'] : null, 'time' => $t];
        }
        self::$md = $out;
        return $out;
    }

    public static function quote(string $ins): ?array
    {
        $q = self::quotes();
        return $q[self::symbol($ins)] ?? null;
    }

    private static function yearStart(int $year): int
    {
        return gmmktime(0, 0, 0, 1, 1, $year) - self::TZ_OFFSET;
    }

    private static function indexOf(int $ts, int $year, int $step): int
    {
        return intdiv($ts - self::yearStart($year), $step);
    }

    /** Raw candles of one timeframe between $fromTs and $toTs (inclusive bar opens). Null on failure. */
    public static function candles(string $ins, string $tf, int $fromTs, int $toTs): ?array
    {
        $sym = self::symbol($ins);
        $step = self::STEPS[$tf] ?? null;
        if ($step === null) return null;
        $key = $sym . '|' . $tf . '|' . $fromTs . '|' . $toTs;
        if (array_key_exists($key, self::$memo)) return self::$memo[$key];
        $bars = [];
        $ok = false;
        $y0 = (int)gmdate('Y', $fromTs + self::TZ_OFFSET);
        $y1 = (int)gmdate('Y', $toTs + self::TZ_OFFSET);
        for ($y = $y0; $y <= $y1; $y++) {
            $a = max(0, self::indexOf($fromTs, $y, $step));
            $last = self::indexOf(min($toTs, self::yearStart($y + 1) - 1), $y, $step);
            for ($i = $a; $i <= $last; $i += self::CHUNK) {
                $j = min($i + self::CHUNK - 1, $last);
                $url = self::BASE . '/' . $y . '/' . rawurlencode($sym) . '/' . $tf . '/b?jsonp=jsonp1&from=' . $i . '&to=' . $j;
                $body = self::httpGet($url, 20);
                if ($body === null) continue;
                $s = trim($body);
                if (str_starts_with($s, 'jsonp1(')) $s = substr($s, 7);
                $s = rtrim($s, "; \r\n");
                if (str_ends_with($s, ')')) $s = substr($s, 0, -1);
                $d = json_decode($s, true);
                if (!is_array($d) || (int)($d['status'] ?? 0) !== 200 || !isset($d['ohlc']) || !is_array($d['ohlc'])) continue;
                $ok = true;
                $base = self::yearStart($y);
                foreach ($d['ohlc'] as $k => $b) {
                    if (!is_array($b) || !isset($b['l'], $b['h'], $b['s'], $b['e'])) continue;
                    if ($b['l'] === null || $b['h'] === null || $b['s'] === null || $b['e'] === null) continue;
                    if (!is_numeric($b['e']) || (float)$b['e'] <= 0) continue;
                    $t = $base + ($i + (int)$k) * $step;
                    if ($t < $fromTs - $step || $t > $toTs) continue;
                    $bars[$t] = [(float)$b['s'], (float)$b['h'], (float)$b['l'], (float)$b['e']];
                }
            }
        }
        if (!$ok) { self::$memo[$key] = null; return null; }
        ksort($bars, SORT_NUMERIC);
        self::$memo[$key] = $bars;
        return $bars;
    }

    /**
     * Parsed series in the parseYahoo() shape. $lookback = seconds of history to request.
     * Null if candles could not be loaded.
     */
    public static function series(string $ins, string $tf, int $lookback, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $bars = self::candles($ins, $tf, $now - $lookback, $now);
        if ($bars === null || !$bars) return null;
        $q = self::quote($ins);
        $lastT = (int)array_key_last($bars);
        $price = $q ? $q['bid'] : (float)$bars[$lastT][3];
        $time = $q ? $q['time'] : $lastT + (self::STEPS[$tf] ?? 0);
        return ['bars' => $bars, 'price' => (float)$price, 'time' => (int)$time, 'source' => self::SOURCE];
    }

    /** True when a stored state was already rebuilt from RoboForex candles. */
    public static function switched(array $st): bool
    {
        return ($st['candle_source'] ?? null) === self::SOURCE;
    }
}
