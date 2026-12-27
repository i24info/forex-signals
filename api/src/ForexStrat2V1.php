<?php
declare(strict_types=1);
/**
 * ForexStrat2V1 — Strategy No. 2, paper only, two independent directions:
 *   A «Коридор»: mean reversion on EURGBP, AUDNZD, EURCHF, M15, regime filter H4 (ADX 14, EMA 200).
 *   B: classic pair arbitrage on Z-score, EURUSD/GBPUSD and AUDUSD/NZDUSD, H1.
 * Both use a fixed deposit of 100 USD and a fixed 0.01 lot per instrument (B: 0.01 lot on each leg).
 * State lives in its own file (storage/private/forex/strat2.json); the current strategy state
 * (basket.json, «Повернення до середнього на кросах») is only read (quotes, news calendar), never written.
 * Runs on the hosting through ForexBasketV1::tick(), which forecasts/cron.php and /admin/forex_monitor.php already call.
 */
final class ForexStrat2V1
{
    public const VERSION = '1.0';
    public const A_ID = 'strat2a_corridor_bb20_rsi_h4';
    public const B_ID = 'strat2b_pairs_zscore_h1';
    public const A_NAME = 'Стратегія №2 · А «Коридор»';
    public const B_NAME = 'Стратегія №2 · Б «Парний арбітраж Z-score»';

    public const A_PAIRS = ['EURGBP', 'AUDNZD', 'EURCHF'];
    public const B_LINKS = ['EURUSD_GBPUSD' => ['EURUSD', 'GBPUSD'], 'AUDUSD_NZDUSD' => ['AUDUSD', 'NZDUSD']];
    public const CONV = ['EURGBP' => 'GBPUSD', 'AUDNZD' => 'NZDUSD', 'EURCHF' => 'USDCHF'];
    public const SYMBOLS = ['EURGBP', 'AUDNZD', 'EURCHF', 'EURUSD', 'GBPUSD', 'AUDUSD', 'NZDUSD', 'USDCHF'];
    public const MAX_M15 = 3200;
    public const MAX_H1 = 6000;
    public const YAHOO_M15 = 'https://query2.finance.yahoo.com/v8/finance/chart/%s=X?interval=15m&range=1mo';
    public const YAHOO_H1 = 'https://query2.finance.yahoo.com/v8/finance/chart/%s=X?interval=60m&range=730d';
    public const NEWS_URL = 'https://nfs.faireconomy.media/ff_calendar_thisweek.json';
    public const MIN_FETCH_GAP = 20;

    public const DEPOSIT = 100.0;
    public const LOT = 0.01;
    public const UNITS = 1000.0;           // 0.01 lot = 1000 base units

    // ---- A parameters
    public const A_BB_N = 20;
    public const A_BB_K = 2.0;
    public const A_RSI_N = 14;
    public const A_RSI_HI = 70.0;
    public const A_RSI_LO = 30.0;
    public const A_ATR_N = 14;
    public const A_SL_ATR = 1.5;
    public const A_ADX_MAX = 25.0;
    public const A_EMA_N = 200;
    public const A_EMA_FLAT_BARS = 3;
    public const A_EMA_FLAT_ATR = 0.10;
    public const A_SETUP_LOOKBACK = 3;     // exhaustion candle may follow the pierce within 3 candles
    public const A_TIME_STOP = 10;         // M15 candles
    public const A_MAX_OPEN = 2;
    public const A_NEWS_PAD = 1800;        // 30 min before / after
    public const A_DAILY_STOP = -2.0;      // -2% of 100 USD
    public const A_LOSS_STREAK = 3;

    // ---- B parameters
    public const B_N = 100;
    public const B_CORR_MIN = 0.8;
    public const B_ENTRY_Z = 2.0;
    public const B_EXIT_Z = 0.5;
    public const B_STOP_Z = 3.5;
    public const B_STOP_USD = -1.0;        // combined link loss = 1% of 100 USD
    public const B_TIME_STOP = 36 * 3600;  // 36 hours
    public const B_CORR_BREAK = 0.6;
    public const B_DAILY_STOP = -2.0;
    public const B_LOSS_STREAK = 3;

    /** Median Dukascopy ask-bid of 1-minute closes, sampled days Sep-Dec 2026 (pips). */
    public const SPREAD_PIPS = ['EURGBP' => 0.60, 'EURCHF' => 0.90, 'AUDNZD' => 1.80, 'EURUSD' => 0.30, 'GBPUSD' => 0.60, 'AUDUSD' => 0.80, 'NZDUSD' => 0.90];


    /** Learning hook (24.12.2026): parameters tuned by ForexLearnV1 inside their written ranges; defaults otherwise. */
    public static ?array $learnOverride = null;
    public static function lp(string $strategy, string $name, $default)
    {
        if (self::$learnOverride !== null && $strategy === (self::$simStrategy ?? $strategy) && array_key_exists($name, self::$learnOverride)) return self::$learnOverride[$name];
        if (!class_exists('ForexLearnV1')) { $f = __DIR__ . '/ForexLearnV1.php'; if (!is_file($f)) return $default; try { require_once $f; } catch (Throwable $e) { return $default; } }
        try { return ForexLearnV1::param(ForexLearnV1::stateDir(), $strategy, $name); } catch (Throwable $e) { return $default; }
    }
    public static ?string $simStrategy = null;
    public static function learnedBlocked(string $strategy, string $pair, int $ts): bool
    {
        if (!class_exists('ForexLearnV1')) { $f = __DIR__ . '/ForexLearnV1.php'; if (!is_file($f)) return false; try { require_once $f; } catch (Throwable $e) { return false; } }
        try { return ForexLearnV1::blocked(ForexLearnV1::stateDir(), $strategy, $pair, $ts); } catch (Throwable $e) { return false; }
    }

    private static array $cache = [];

    public static function pip(string $pair): float { return str_ends_with($pair, 'JPY') ? 0.01 : 0.0001; }

    // ------------------------------------------------------------------ indicators

    public static function bb(array $c, int $i, int $n = self::A_BB_N, float $k = self::A_BB_K): ?array
    {
        if ($i < $n - 1) return null;
        $s = 0.0;
        for ($j = $i - $n + 1; $j <= $i; $j++) $s += $c[$j];
        $m = $s / $n; $v = 0.0;
        for ($j = $i - $n + 1; $j <= $i; $j++) $v += ($c[$j] - $m) ** 2;
        $sd = sqrt($v / $n);
        return [$m, $m + $k * $sd, $m - $k * $sd];
    }

    /** Wilder RSI(14) per index. */
    public static function rsiSeries(array $c, int $n = self::A_RSI_N): array
    {
        $N = count($c); $out = array_fill(0, $N, null);
        if ($N <= $n) return $out;
        $g = 0.0; $l = 0.0;
        for ($i = 1; $i <= $n; $i++) { $d = $c[$i] - $c[$i - 1]; if ($d > 0) $g += $d; else $l -= $d; }
        $g /= $n; $l /= $n;
        $out[$n] = $l == 0.0 ? 100.0 : 100 - 100 / (1 + $g / $l);
        for ($i = $n + 1; $i < $N; $i++) {
            $d = $c[$i] - $c[$i - 1];
            $g = ($g * ($n - 1) + max($d, 0)) / $n; $l = ($l * ($n - 1) + max(-$d, 0)) / $n;
            $out[$i] = $l == 0.0 ? 100.0 : 100 - 100 / (1 + $g / $l);
        }
        return $out;
    }

    public static function emaSeries(array $c, int $n): array
    {
        $N = count($c); $out = array_fill(0, $N, null);
        if ($N < $n) return $out;
        $e = array_sum(array_slice($c, 0, $n)) / $n; $out[$n - 1] = $e; $a = 2 / ($n + 1);
        for ($i = $n; $i < $N; $i++) { $e = $c[$i] * $a + $e * (1 - $a); $out[$i] = $e; }
        return $out;
    }

    /**
     * Bullish pin bar (dir 1) / bearish pin bar (dir -1) on bar $b=[t,o,h,l,c] beyond the band.
     * Prior project definition: rejection wick >= 60% of range, >= 2 bodies, body <= 35% of range; plus close back inside the bands.
     */
    public static function pinBar(array $b, int $dir, array $band): bool
    {
        [, $o, $h, $l, $c] = $b;
        $range = $h - $l;
        if ($range <= 0) return false;
        $body = abs($c - $o);
        if ($body > 0.35 * $range) return false;
        [$mid, $up, $lo] = $band;
        if (!($c < $up && $c > $lo)) return false;
        if ($dir === 1) { $w = min($o, $c) - $l; return $w >= 0.6 * $range && $w >= 2 * $body && $l < $lo; }
        $w = $h - max($o, $c);
        return $w >= 0.6 * $range && $w >= 2 * $body && $h > $up;
    }

    /** Engulfing (prior project definition) that closes back inside the bands; the pierce happened on this or the previous candle. */
    public static function engulfing(array $prev, array $b, int $dir, array $band, array $prevBand): bool
    {
        [, $o, , , $c] = $b; [, $po, , , $pc] = $prev;
        $top = max($o, $c); $bot = min($o, $c); $ptop = max($po, $pc); $pbot = min($po, $pc);
        if ($top < $ptop || $bot > $pbot || ($top - $bot) <= ($ptop - $pbot)) return false;
        [$mid, $up, $lo] = $band;
        if (!($c < $up && $c > $lo)) return false;
        if ($dir === 1) {
            if (!($c > $o && $pc < $po)) return false;
            return $prev[3] < $prevBand[2] || $b[3] < $lo;
        }
        if (!($c < $o && $pc > $po)) return false;
        return $prev[2] > $prevBand[1] || $b[2] > $up;
    }

    /**
     * Strategy A signal on completed M15 bar index $i (trigger candle).
     * Returns ['dir'=>1|-1,'pattern'=>string,'mid'=>float,'extreme'=>float] or null, plus reason via $why.
     */
    public static function aSignal(array $bars, int $i, array $rsi, ?string &$why = null): ?array
    {
        $why = null;
        if ($i < self::A_BB_N + self::A_SETUP_LOOKBACK + 1) return null;
        $closes = array_column($bars, 4);
        $band = self::bb($closes, $i);
        if ($band === null) return null;
        foreach ([1, -1] as $dir) {
            $prevBand = self::bb($closes, $i - 1);
            $pattern = null;
            if (self::pinBar($bars[$i], $dir, $band)) $pattern = 'пін-бар';
            elseif ($prevBand !== null && self::engulfing($bars[$i - 1], $bars[$i], $dir, $band, $prevBand)) $pattern = 'поглинання';
            if ($pattern === null) continue;
            // overextension: a pierce of the outer band within the last SETUP_LOOKBACK+1 candles, with RSI beyond 70/30 there
            $pierced = false; $rsiOk = false; $rsiSeen = null;
            for ($j = $i - self::A_SETUP_LOOKBACK; $j <= $i; $j++) {
                $bj = self::bb($closes, $j);
                if ($bj === null) continue;
                $p = $dir === 1 ? $bars[$j][3] < $bj[2] : $bars[$j][2] > $bj[1];
                if (!$p) continue;
                $pierced = true;
                if ($rsi[$j] !== null) {
                    $rsiSeen = $rsiSeen === null ? $rsi[$j] : ($dir === 1 ? min($rsiSeen, $rsi[$j]) : max($rsiSeen, $rsi[$j]));
                    if ($dir === 1 ? $rsi[$j] < self::A_RSI_LO : $rsi[$j] > self::A_RSI_HI) $rsiOk = true;
                }
            }
            if (!$pierced) { $why = $pattern . ': без проколу смуги'; continue; }
            if (!$rsiOk) { $why = sprintf('%s: RSI на проколі %s, потрібно %s', $pattern, $rsiSeen === null ? '—' : number_format($rsiSeen, 1), $dir === 1 ? '< 30' : '> 70'); continue; }
            return ['dir' => $dir, 'pattern' => $pattern, 'mid' => $band[0], 'extreme' => $dir === 1 ? $bars[$i][3] : $bars[$i][2]];
        }
        return null;
    }

    /** H4 regime for pair at time $ts (unix, end of the M15 trigger). */
    public static function aRegime(array $state, string $pair, int $ts): array
    {
        $h1 = ForexBasketV1::series($state, $pair, 'h1', null, 3600);
        $h4 = ForexBasketV1::h4($h1, $ts);
        $n = count($h4);
        $res = ['adx' => null, 'ema' => null, 'ema_change' => null, 'atr_h4' => null, 'flat' => null, 'ok' => false, 'bars' => $n];
        if ($n < self::A_EMA_N + 10) return $res;
        $adx = ForexBasketV1::adxSeries($h4);
        $ema = self::emaSeries(array_column($h4, 4), self::A_EMA_N);
        $atr = ForexBasketV1::atrSeries($h4);
        $k = $n - 1;
        $res['adx'] = $adx[$k]; $res['ema'] = $ema[$k]; $res['atr_h4'] = $atr[$k];
        if ($ema[$k] !== null && $ema[$k - self::A_EMA_FLAT_BARS] !== null) $res['ema_change'] = abs($ema[$k] - $ema[$k - self::A_EMA_FLAT_BARS]);
        if ($res['ema_change'] !== null && $atr[$k] !== null) $res['flat'] = $res['ema_change'] < self::A_EMA_FLAT_ATR * $atr[$k];
        $res['ok'] = $res['adx'] !== null && $res['adx'] < (float)self::lp('s2a', 'adx_max', self::A_ADX_MAX) && $res['flat'] === true;
        return $res;
    }

    /** Session windows (Kyiv, start inclusive, end exclusive): EURGBP/EURCHF 10:00-19:00, AUDNZD 01:00-09:00. Rollover 23:00-01:00. */
    public static function aSessionOk(string $pair, int $ts): bool
    {
        $m = ForexBasketV1::kyivMinutes($ts);
        if ($m >= 23 * 60 || $m < 60) return false;
        if ($pair === 'AUDNZD') return $m >= 60 && $m < 9 * 60;
        return $m >= 10 * 60 && $m < 19 * 60;
    }

    public static function newsUsable(array $news, int $now): bool
    {
        if (empty($news['ok']) || empty($news['fetched_at'])) return false;
        if ($now - strtotime((string)$news['fetched_at']) > 6 * 3600) return false;
        if (!empty($news['week_end']) && $now > (int)$news['week_end'] + 2 * 86400) return false;
        return true;
    }

    /** Red (High impact) news on either currency of the cross within ±30 min. */
    public static function aNewsBlock(array $news, string $pair, int $ts): ?array
    {
        $cc = [substr($pair, 0, 3), substr($pair, 3, 3)];
        foreach (($news['events'] ?? []) as $e) {
            if (($e['impact'] ?? '') !== 'High' || !in_array($e['ccy'], $cc, true)) continue;
            if (abs($ts - (int)$e['ts']) <= self::A_NEWS_PAD) return $e;
        }
        return null;
    }

    // ------------------------------------------------------------------ B indicators

    /** Z-score, correlation and ratio at aligned index $i. Correlation = Pearson of log returns over the last 100 returns. */
    public static function bStats(array $c1, array $c2, int $i): ?array
    {
        if ($i < self::B_N) return null;
        $r = [];
        for ($j = $i - self::B_N + 1; $j <= $i; $j++) $r[] = $c1[$j] / $c2[$j];
        $m = array_sum($r) / self::B_N; $v = 0.0;
        foreach ($r as $x) $v += ($x - $m) ** 2;
        $sd = sqrt($v / self::B_N);
        $z = $sd > 0 ? ($r[self::B_N - 1] - $m) / $sd : 0.0;
        $a = []; $b = [];
        for ($j = $i - self::B_N + 1; $j <= $i; $j++) { $a[] = log($c1[$j] / $c1[$j - 1]); $b[] = log($c2[$j] / $c2[$j - 1]); }
        $ma = array_sum($a) / self::B_N; $mb = array_sum($b) / self::B_N;
        $sab = 0.0; $saa = 0.0; $sbb = 0.0;
        for ($k = 0; $k < self::B_N; $k++) { $sab += ($a[$k] - $ma) * ($b[$k] - $mb); $saa += ($a[$k] - $ma) ** 2; $sbb += ($b[$k] - $mb) ** 2; }
        $rho = ($saa > 0 && $sbb > 0) ? $sab / sqrt($saa * $sbb) : 0.0;
        return ['ratio' => $r[self::B_N - 1], 'mean' => $m, 'sd' => $sd, 'z' => $z, 'rho' => $rho];
    }

    /** Aligned H1 closes of a link: list of [t, c1, c2, o1, h1, l1, o2, h2, l2] with bar start <= $upto. */
    public static function bAligned(array $state, string $s1, string $s2, ?int $upto = null): array
    {
        $a = $state['data'][$s1]['h1'] ?? []; $b = $state['data'][$s2]['h1'] ?? [];
        $out = [];
        foreach ($a as $t => $x) {
            $t = (int)$t;
            if ($t % 3600 !== 0) continue;
            if ($upto !== null && $t > $upto) continue;
            $y = $b[(string)$t] ?? $b[$t] ?? null;
            if (!$y) continue;
            $out[] = [$t, (float)$x[3], (float)$y[3], (float)$x[0], (float)$x[1], (float)$x[2], (float)$y[0], (float)$y[1], (float)$y[2]];
        }
        usort($out, static fn($p, $q) => $p[0] <=> $q[0]);
        return $out;
    }

    // ------------------------------------------------------------------ money

    public static function quoteUsd(array $state, string $pair, int $ts): ?float
    {
        if (substr($pair, 3, 3) === 'USD') return 1.0;
        $c = self::CONV[$pair] ?? null;
        if ($c === null) return null;
        $h1 = $state['data'][$c]['h1'] ?? [];
        $best = null;
        foreach ($h1 as $t => $b) { $t = (int)$t; if ($t + 3600 <= $ts && ($best === null || $t > $best[0])) $best = [$t, (float)$b[3]]; }
        if ($best === null) { $px = $state['data'][$c]['price'] ?? null; if (!$px) return null; $best = [0, (float)$px]; }
        return substr($pair, 3, 3) === 'GBP' || substr($pair, 3, 3) === 'NZD' ? $best[1] : 1.0 / $best[1];
    }

    public static function spreadUsd(string $pair, float $conv): float
    {
        return (self::SPREAD_PIPS[$pair] ?? 0.0) * self::pip($pair) * self::UNITS * $conv;
    }

    // ------------------------------------------------------------------ state

    public static function emptyState(): array
    {
        $data = [];
        foreach (self::SYMBOLS as $s) $data[$s] = ['m15' => [], 'h1' => [], 'price' => null, 'price_time' => null];
        $mk = static fn(string $id) => ['strategy' => $id, 'started_at' => null, 'open' => [], 'closed' => [], 'events' => [], 'trade_seq' => 0,
            'status' => [], 'loss_streak' => 0, 'pause_day' => null, 'daily_stop_day' => null,
            'totals' => ['trades' => 0, 'wins' => 0, 'losses' => 0, 'realized_usd' => 0.0, 'gross_usd' => 0.0, 'spread_usd' => 0.0],
            'last_processed_bar' => null];
        return ['version' => self::VERSION, 'created_at' => gmdate('c'), 'data' => $data, 'news' => ['fetched_at' => null, 'ok' => false, 'events' => []],
            'quotes' => ['fetched_at' => null, 'ok_pairs' => [], 'failed_pairs' => []], 'a' => $mk(self::A_ID), 'b' => $mk(self::B_ID)];
    }

    public static function loadState(string $file): array
    {
        if (!is_file($file)) return self::emptyState();
        $j = json_decode((string)file_get_contents($file), true);
        if (!is_array($j)) throw new RuntimeException('Strategy 2 state file is corrupt');
        $e = self::emptyState();
        $j += $e;
        foreach (self::SYMBOLS as $s) $j['data'][$s] = ($j['data'][$s] ?? []) + $e['data'][$s];
        $j['a'] += $e['a']; $j['b'] += $e['b'];
        return $j;
    }

    private static function event(array &$st, string $type, string $text, int $ts): void
    {
        $st['events'][] = ['at' => gmdate('c', $ts), 'type' => $type, 'text' => $text];
        if (count($st['events']) > 200) $st['events'] = array_slice($st['events'], -200);
    }

    private static function realizedOnDay(array $st, string $day): float
    {
        $s = 0.0;
        foreach ($st['closed'] as $c) if (ForexBasketV1::kyivDay(strtotime($c['exit_at'])) === $day) $s += (float)$c['pnl_usd'];
        return $s;
    }

    /** Limits shared by A and B: daily stop -2 USD realized (Kyiv day) and pause after 3 losses in a row until next Kyiv day. */
    private static function limitBlock(array $st, int $ts, float $dailyStop, string $tag): ?string
    {
        $day = ForexBasketV1::kyivDay($ts);
        if (($st['pause_day'] ?? null) === $day) return '3 збиткові угоди поспіль — пауза до наступного дня';
        $r = self::realizedOnDay($st, $day);
        if ($r <= $dailyStop + 1e-9) return sprintf('денний стоп: реалізовано %+.2f USD за день', $r);
        return null;
    }

    private static function afterClose(array &$st, float $net, int $ts): void
    {
        if ($net < 0) {
            $st['loss_streak'] = (int)($st['loss_streak'] ?? 0) + 1;
            if ($st['loss_streak'] >= self::A_LOSS_STREAK) {
                $st['pause_day'] = ForexBasketV1::kyivDay($ts);
                $st['loss_streak'] = 0;
                self::event($st, 'pause', '3 збиткові угоди поспіль — нові входи призупинено до наступного дня за Києвом', $ts);
            }
        } else {
            $st['loss_streak'] = 0;
        }
    }

    // ------------------------------------------------------------------ strategy A

    private static function aBar(array $state, string $pair, int $t): ?array
    {
        $b = $state['data'][$pair]['m15'][(string)$t] ?? $state['data'][$pair]['m15'][$t] ?? null;
        return $b ? [(float)$b[0], (float)$b[1], (float)$b[2], (float)$b[3]] : null;
    }

    private static function aClose(array &$state, int $idx, float $price, int $ts, string $reason): void
    {
        $a = &$state['a'];
        $o = $a['open'][$idx];
        $conv = self::quoteUsd($state, $o['pair'], $ts) ?? (float)$o['conv'];
        $gross = $o['dir'] * self::UNITS * ($price - $o['entry']) * $conv;
        $spread = self::spreadUsd($o['pair'], $conv);
        $net = $gross - $spread;
        $o['exit'] = $price; $o['exit_at'] = gmdate('c', $ts); $o['exit_reason'] = $reason;
        $o['gross_usd'] = $gross; $o['spread_usd'] = $spread; $o['pnl_usd'] = $net;
        $o['pips'] = $o['dir'] * ($price - $o['entry']) / self::pip($o['pair']);
        $a['closed'][] = $o;
        if (count($a['closed']) > 500) $a['closed'] = array_slice($a['closed'], -500);
        array_splice($a['open'], $idx, 1);
        $a['totals']['trades']++; $a['totals']['realized_usd'] += $net; $a['totals']['gross_usd'] += $gross; $a['totals']['spread_usd'] += $spread;
        if ($net > 0) $a['totals']['wins']++; elseif ($net < 0) $a['totals']['losses']++;
        self::event($a, 'close', sprintf('Закрито %s %s #%d: %s, %+.1f п., нетто %+.2f USD', $o['pair'], $o['dir'] === 1 ? 'купівля' : 'продаж', $o['id'], $reason, $o['pips'], $net), $ts);
        self::afterClose($a, $net, $ts);
        unset($a);
    }

    /** Manage open A trades over M15 bar $t (bars strictly after the entry candle). */
    private static function aManage(array &$state, int $t): void
    {
        $ids = array_map(static fn($o) => $o['id'], $state['a']['open']);
        foreach ($ids as $id) {
            $i = null;
            foreach ($state['a']['open'] as $k => $x) if ($x['id'] === $id) { $i = $k; break; }
            if ($i === null) continue;
            $o = $state['a']['open'][$i];
            if ($t < strtotime($o['opened_at'])) continue;   // entry is at the close of the trigger candle
            $b = self::aBar($state, $o['pair'], $t);
            if ($b === null) continue;
            [$op, $h, $l, $c] = $b;
            $bars = (int)$o['bars'] + 1;
            $state['a']['open'][$i]['bars'] = $bars;
            $ex = null;
            if ($o['dir'] === 1) {
                if ($op <= $o['sl']) $ex = [$op, 'стоп-лос (розрив)'];
                elseif ($l <= $o['sl']) $ex = [$o['sl'], 'стоп-лос'];
                elseif ($op >= $o['tp']) $ex = [$op, 'тейк (розрив)'];
                elseif ($h >= $o['tp']) $ex = [$o['tp'], 'тейк (середня лінія)'];
            } else {
                if ($op >= $o['sl']) $ex = [$op, 'стоп-лос (розрив)'];
                elseif ($h >= $o['sl']) $ex = [$o['sl'], 'стоп-лос'];
                elseif ($op <= $o['tp']) $ex = [$op, 'тейк (розрив)'];
                elseif ($l <= $o['tp']) $ex = [$o['tp'], 'тейк (середня лінія)'];
            }
            if (!$ex && $bars >= (int)self::lp('s2a', 'time_stop', self::A_TIME_STOP)) $ex = [$c, 'часовий стоп: ' . (int)self::lp('s2a', 'time_stop', self::A_TIME_STOP) . ' свічок'];
            if ($ex) self::aClose($state, $i, (float)$ex[0], $t + 900, $ex[1]);
        }
        $state['a']['open'] = array_values($state['a']['open']);
    }

    private static function aSignals(array &$state, int $t, bool $dry = false): void
    {
        $sigT = $t + 900;
        $a = &$state['a'];
        foreach (self::A_PAIRS as $pair) {
            $m15 = ForexBasketV1::series($state, $pair, 'm15', $t, 900);
            $n = count($m15);
            $base = ['bar' => gmdate('c', $t)];
            if ($n < 40 || $m15[$n - 1][0] !== $t) { $a['status'][$pair] = $base + ['status' => 'очікування', 'reason' => $n < 40 ? 'мало історії M15' : 'немає свічки M15']; continue; }
            $closes = array_column($m15, 4);
            $rsi = self::rsiSeries($closes);
            $band = self::bb($closes, $n - 1);
            $atr = ForexBasketV1::atrSeries($m15)[$n - 1] ?? null;
            $reg = self::aRegime($state, $pair, $sigT);
            $ind = ['close' => $closes[$n - 1], 'bb_mid' => $band[0] ?? null, 'bb_up' => $band[1] ?? null, 'bb_low' => $band[2] ?? null,
                'rsi' => $rsi[$n - 1], 'atr' => $atr, 'adx_h4' => $reg['adx'], 'ema_flat' => $reg['flat'], 'ema_change' => $reg['ema_change'], 'atr_h4' => $reg['atr_h4'],
                'session' => self::aSessionOk($pair, $sigT)];
            $openPairs = array_map(static fn($o) => $o['pair'], $a['open']);
            if (in_array($pair, $openPairs, true)) { $a['status'][$pair] = $base + ['status' => 'в угоді', 'reason' => 'угода відкрита'] + $ind; continue; }
            if ($dry) { $a['status'][$pair] = $base + ['status' => 'очікування', 'reason' => 'стратегію щойно запущено; оцінка з наступної свічки M15'] + $ind; continue; }
            $why = null;
            $sig = self::aSignal($m15, $n - 1, $rsi, $why);
            if (!$sig) {
                $pos = $band ? ($m15[$n - 1][2] > $band[1] ? 'прокол верхньої смуги' : ($m15[$n - 1][3] < $band[2] ? 'прокол нижньої смуги' : 'без проколу смуг')) : '';
                $a['status'][$pair] = $base + ['status' => 'немає сигналу', 'reason' => trim(($why ? $why . '; ' : '') . $pos)] + $ind;
                continue;
            }
            $d = $sig['dir']; $dt = $d === 1 ? 'купівля' : 'продаж';
            $skip = null;
            if ($reg['adx'] === null || $reg['flat'] === null) $skip = 'немає режиму H4 (мало історії)';
            elseif ($reg['adx'] >= (float)self::lp('s2a', 'adx_max', self::A_ADX_MAX)) $skip = sprintf('ADX(14) H4 %.1f ≥ %s (тренд)', $reg['adx'], number_format((float)self::lp('s2a', 'adx_max', self::A_ADX_MAX), 0));
            elseif (!$reg['flat']) $skip = sprintf('EMA 200 H4 не пласка (зміна за 3 свічки %.5f ≥ 0.10×ATR H4 %.5f)', $reg['ema_change'], self::A_EMA_FLAT_ATR * $reg['atr_h4']);
            elseif ($atr === null || $atr <= 0) $skip = 'немає ATR';
            elseif (!self::aSessionOk($pair, $sigT)) $skip = $pair === 'AUDNZD' ? 'поза азійською сесією 01:00–09:00 за Києвом' : 'поза лондонською сесією 10:00–19:00 за Києвом';
            elseif (!self::newsUsable($state['news'], $sigT) && !self::newsUsable($state['news'], time())) $skip = 'календар новин недоступний';
            elseif ($nb = self::aNewsBlock($state['news'], $pair, $sigT)) $skip = 'червоні новини: ' . $nb['ccy'] . ' ' . $nb['title'];
            elseif ($lim = self::limitBlock($a, $sigT, self::A_DAILY_STOP, 'A')) $skip = $lim;
            elseif (self::learnedBlocked('s2a', $pair, $sigT)) $skip = 'блок «пара + години» вимкнено навчанням';
            elseif (count($a['open']) >= self::A_MAX_OPEN) $skip = 'вже відкрито 2 позиції';
            $entry = $closes[$n - 1];
            $sl = $d === 1 ? $sig['extreme'] - self::A_SL_ATR * (float)$atr : $sig['extreme'] + self::A_SL_ATR * (float)$atr;
            $tp = (float)$sig['mid'];
            if (!$skip && $d * ($tp - $entry) <= 0) $skip = 'середня лінія вже не в бік угоди';
            if (!$skip && $d * ($entry - $sl) <= 0) $skip = 'стоп не за ціною входу';
            if ($skip) {
                $a['status'][$pair] = $base + ['status' => 'пропуск', 'reason' => $dt . ' (' . $sig['pattern'] . '): ' . $skip] + $ind;
                self::event($a, 'skip', sprintf('%s: сигнал на %s (%s), пропуск — %s', $pair, $dt, $sig['pattern'], $skip), $sigT);
                continue;
            }
            $conv = self::quoteUsd($state, $pair, $sigT);
            if ($conv === null || $conv <= 0) { $a['status'][$pair] = $base + ['status' => 'пропуск', 'reason' => 'немає курсу перерахунку в USD'] + $ind; continue; }
            $a['trade_seq']++;
            $pip = self::pip($pair);
            $a['open'][] = ['id' => $a['trade_seq'], 'pair' => $pair, 'dir' => $d, 'pattern' => $sig['pattern'], 'entry' => $entry, 'opened_at' => gmdate('c', $sigT),
                'units' => self::UNITS, 'lots' => self::LOT, 'conv' => $conv, 'sl' => $sl, 'tp' => $tp, 'atr' => $atr, 'adx_h4' => $reg['adx'],
                'sl_pips' => round(abs($entry - $sl) / $pip, 1), 'tp_pips' => round($d * ($tp - $entry) / $pip, 1), 'bars' => 0];
            $a['status'][$pair] = $base + ['status' => 'в угоді', 'reason' => $dt . ' (' . $sig['pattern'] . '): вхід на закритті свічки'] + $ind;
            self::event($a, 'open', sprintf('Відкрито %s %s #%d (%s) по %.5f, SL %.5f (%.1f п.), TP %.5f (%.1f п.), 0.01 лота', $pair, $dt, $a['trade_seq'], $sig['pattern'],
                $entry, $sl, abs($entry - $sl) / $pip, $tp, $d * ($tp - $entry) / $pip), $sigT);
        }
        unset($a);
    }

    public static function processA(array $state, int $t, bool $dry = false): array
    {
        if (!$dry) self::aManage($state, $t);
        self::aSignals($state, $t, $dry);
        return $state;
    }

    // ------------------------------------------------------------------ strategy B

    private static function bFloating(array $o, float $p1, float $p2): float
    {
        return $o['dir1'] * self::UNITS * ($p1 - $o['entry1']) + $o['dir2'] * self::UNITS * ($p2 - $o['entry2']);
    }

    private static function bClose(array &$state, int $idx, float $p1, float $p2, int $ts, string $reason, ?float $z): void
    {
        $b = &$state['b'];
        $o = $b['open'][$idx];
        $g1 = $o['dir1'] * self::UNITS * ($p1 - $o['entry1']);
        $g2 = $o['dir2'] * self::UNITS * ($p2 - $o['entry2']);
        $gross = $g1 + $g2;
        $spread = self::spreadUsd($o['sym1'], 1.0) + self::spreadUsd($o['sym2'], 1.0);
        $net = $gross - $spread;
        $o += [];
        $o['exit1'] = $p1; $o['exit2'] = $p2; $o['exit_at'] = gmdate('c', $ts); $o['exit_reason'] = $reason; $o['exit_z'] = $z;
        $o['gross_usd'] = $gross; $o['spread_usd'] = $spread; $o['pnl_usd'] = $net; $o['pnl1'] = $g1; $o['pnl2'] = $g2;
        $b['closed'][] = $o;
        if (count($b['closed']) > 500) $b['closed'] = array_slice($b['closed'], -500);
        array_splice($b['open'], $idx, 1);
        $b['totals']['trades']++; $b['totals']['realized_usd'] += $net; $b['totals']['gross_usd'] += $gross; $b['totals']['spread_usd'] += $spread;
        if ($net > 0) $b['totals']['wins']++; elseif ($net < 0) $b['totals']['losses']++;
        self::event($b, 'close', sprintf('Закрито зв\'язку %s/%s #%d: %s, нетто %+.2f USD', $o['sym1'], $o['sym2'], $o['id'], $reason, $net), $ts);
        self::afterClose($b, $net, $ts);
        unset($b);
    }

    /** Process one H1 bar starting at $t (closed at $t+3600) for strategy B. */
    public static function processB(array $state, int $t, bool $dry = false): array
    {
        $end = $t + 3600;
        $b = &$state['b'];
        foreach (self::B_LINKS as $key => [$s1, $s2]) {
            $al = self::bAligned($state, $s1, $s2, $t);
            $n = count($al);
            $base = ['bar' => gmdate('c', $t)];
            if ($n < self::B_N + 2 || $al[$n - 1][0] !== $t) { $b['status'][$key] = $base + ['status' => 'очікування', 'reason' => $n < self::B_N + 2 ? 'мало історії H1' : 'немає спільної свічки H1']; continue; }
            $c1 = array_column($al, 1); $c2 = array_column($al, 2);
            $st = self::bStats($c1, $c2, $n - 1);
            $ind = ['ratio' => $st['ratio'], 'z' => $st['z'], 'rho' => $st['rho'], 'c1' => $c1[$n - 1], 'c2' => $c2[$n - 1]];
            $oi = null;
            foreach ($b['open'] as $k => $o) if ($o['link'] === $key) { $oi = $k; break; }
            if ($oi !== null) {
                $o = $b['open'][$oi];
                if ($end <= strtotime($o['opened_at'])) { continue; }
                $b['open'][$oi]['bars'] = (int)$o['bars'] + 1;
                $fl = self::bFloating($o, $c1[$n - 1], $c2[$n - 1]) - self::spreadUsd($s1, 1.0) - self::spreadUsd($s2, 1.0);
                $reason = null;
                if (abs($st['z']) >= (float)self::lp('s2b', 'stop_z', self::B_STOP_Z)) $reason = sprintf('аварійний стоп: |Z| %.2f ≥ 3.5', abs($st['z']));
                elseif ($fl <= self::B_STOP_USD) $reason = sprintf('аварійний стоп: збиток зв\'язки %.2f USD ≥ 1%% депозиту', -$fl);
                elseif (abs($st['rho']) < (float)self::lp('s2b', 'corr_break', self::B_CORR_BREAK)) $reason = sprintf('кореляція зламалась: |ρ| %.2f < 0.6', abs($st['rho']));
                elseif ($o['side'] === -1 && $st['z'] <= self::B_EXIT_Z) $reason = sprintf('тейк: Z %.2f ≤ 0.5', $st['z']);
                elseif ($o['side'] === 1 && $st['z'] >= -self::B_EXIT_Z) $reason = sprintf('тейк: Z %.2f ≥ −0.5', $st['z']);
                elseif ($end - strtotime($o['opened_at']) >= (int)self::lp('s2b', 'time_stop_h', 36) * 3600) $reason = 'часовий стоп: ' . (int)self::lp('s2b', 'time_stop_h', 36) . ' годин';
                if ($reason) self::bClose($state, $oi, $c1[$n - 1], $c2[$n - 1], $end, $reason, $st['z']);
                else $b['status'][$key] = $base + ['status' => 'в угоді', 'reason' => sprintf('відкрита зв\'язка #%d, плаваючий %+.2f USD', $o['id'], $fl)] + $ind;
                if ($reason) $b['status'][$key] = $base + ['status' => 'закрито', 'reason' => $reason] + $ind;
                continue;
            }
            $z = $st['z'];
            if ($dry) { $b['status'][$key] = $base + ['status' => 'очікування', 'reason' => 'стратегію щойно запущено; оцінка з наступної свічки H1'] + $ind; continue; }
            if (abs($z) < (float)self::lp('s2b', 'entry_z', self::B_ENTRY_Z)) { $b['status'][$key] = $base + ['status' => 'немає сигналу', 'reason' => sprintf('|Z| %.2f < %.2f', abs($z), (float)self::lp('s2b', 'entry_z', self::B_ENTRY_Z))] + $ind; continue; }
            $side = $z > 0 ? -1 : 1;   // -1: short ratio (sell s1, buy s2); +1: long ratio
            $txt = $side === -1 ? sprintf('продаж %s + купівля %s', $s1, $s2) : sprintf('купівля %s + продаж %s', $s1, $s2);
            $skip = null;
            if (abs($st['rho']) < self::B_CORR_MIN) $skip = sprintf('|ρ| %.2f < 0.8', abs($st['rho']));
            elseif (abs($z) >= (float)self::lp('s2b', 'stop_z', self::B_STOP_Z)) $skip = sprintf('|Z| %.2f ≥ 3.5 (зона аварійного стопу)', abs($z));
            elseif ($lim = self::limitBlock($b, $end, self::B_DAILY_STOP, 'B')) $skip = $lim;
            elseif (self::learnedBlocked('s2b', $s1 . '/' . $s2, $end)) $skip = 'блок «зв\'язка + години» вимкнено навчанням';
            if ($skip) {
                $b['status'][$key] = $base + ['status' => 'пропуск', 'reason' => $txt . ': ' . $skip] + $ind;
                self::event($b, 'skip', sprintf('%s/%s: Z %.2f, пропуск — %s', $s1, $s2, $z, $skip), $end);
                continue;
            }
            $b['trade_seq']++;
            $b['open'][] = ['id' => $b['trade_seq'], 'link' => $key, 'sym1' => $s1, 'sym2' => $s2, 'side' => $side, 'dir1' => $side, 'dir2' => -$side,
                'entry1' => $c1[$n - 1], 'entry2' => $c2[$n - 1], 'opened_at' => gmdate('c', $end), 'entry_z' => $z, 'entry_rho' => $st['rho'],
                'lots' => self::LOT, 'units' => self::UNITS, 'bars' => 0];
            $b['status'][$key] = $base + ['status' => 'в угоді', 'reason' => $txt . ': вхід на закритті H1'] + $ind;
            self::event($b, 'open', sprintf('Відкрито зв\'язку #%d: %s, Z %.2f, ρ %.2f, по 0.01 лота', $b['trade_seq'], $txt, $z, $st['rho']), $end);
        }
        unset($b);
        return $state;
    }

    // ------------------------------------------------------------------ replay

    public static function replay(array $state, int $now): array
    {
        // A: completed M15 bars
        $set = [];
        foreach (self::A_PAIRS as $p) foreach (($state['data'][$p]['m15'] ?? []) as $t => $_) { $t = (int)$t; if ($t % 900 === 0 && $t + 900 <= $now) $set[$t] = true; }
        $bars = array_keys($set); sort($bars);
        if ($bars) {
            $m = $state['a']['last_processed_bar'];
            if ($m === null) { $m = end($bars); $state = self::processA($state, (int)$m, true); $state['a']['started_at'] = gmdate('c', $now); self::event($state['a'], 'start', 'Стратегію А «Коридор» запущено; історія до цього моменту не торгується.', $now); }
            foreach ($bars as $t) if ($t > (int)$m) { $state = self::processA($state, $t); $state['a']['last_processed_bar'] = $t; }
            if ($state['a']['last_processed_bar'] === null) $state['a']['last_processed_bar'] = (int)$m;
        }
        // B: completed H1 bars present on both legs of any link
        $set = [];
        foreach (self::B_LINKS as [$s1, $s2]) foreach (self::bAligned($state, $s1, $s2) as $row) if ($row[0] + 3600 <= $now) $set[$row[0]] = true;
        $bars = array_keys($set); sort($bars);
        if ($bars) {
            $m = $state['b']['last_processed_bar'];
            if ($m === null) { $m = end($bars); $state = self::processB($state, (int)$m, true); $state['b']['started_at'] = gmdate('c', $now); self::event($state['b'], 'start', 'Стратегію Б «Парний арбітраж Z-score» запущено; історія до цього моменту не торгується.', $now); }
            foreach ($bars as $t) if ($t > (int)$m) { $state = self::processB($state, $t); $state['b']['last_processed_bar'] = $t; }
            if ($state['b']['last_processed_bar'] === null) $state['b']['last_processed_bar'] = (int)$m;
        }
        return $state;
    }

    /**
     * Called from ForexBasketV1::tick(). $basketFile is the current strategy state (read only: quotes and news).
     * $fetcher($sym, $needM15) may be given for tests.
     */
    /** One-time switch to RoboForex: replace stored Yahoo candles; trades, balances and markers stay. Null if data unavailable. */
    public static function rebuildRobo(array $state, int $now): ?array
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $new = [];
        foreach (self::SYMBOLS as $s) {
            $needM15 = in_array($s, self::A_PAIRS, true) || !empty($state['data'][$s]['m15']);
            $m15 = null;
            if ($needM15) {
                $m15 = ForexRoboV1::series($s, 'M15', 45 * 86400, $now);
                if ($m15 === null) return null;
            }
            $h1 = ForexRoboV1::series($s, 'H1', 400 * 86400, $now);
            if ($h1 === null) return null;
            $new[$s] = [$m15, $h1];
        }
        foreach ($new as $s => [$m15, $h1]) {
            if ($m15 !== null) {
                $state['data'][$s]['m15'] = [];
                foreach ($m15['bars'] as $t => $b) if (((int)$t) % 900 === 0) $state['data'][$s]['m15'][(string)$t] = array_map('floatval', array_slice($b, 0, 4));
                if (count($state['data'][$s]['m15']) > self::MAX_M15) $state['data'][$s]['m15'] = array_slice($state['data'][$s]['m15'], -self::MAX_M15, null, true);
            }
            $state['data'][$s]['h1'] = [];
            foreach ($h1['bars'] as $t => $b) if (((int)$t) % 3600 === 0) $state['data'][$s]['h1'][(string)$t] = array_map('floatval', array_slice($b, 0, 4));
            if (count($state['data'][$s]['h1']) > self::MAX_H1) $state['data'][$s]['h1'] = array_slice($state['data'][$s]['h1'], -self::MAX_H1, null, true);
            $src = $m15 ?? $h1;
            $state['data'][$s]['price'] = (float)$src['price'];
            $state['data'][$s]['price_time'] = (int)$src['time'];
        }
        $state['candle_source'] = ForexRoboV1::SOURCE;
        $state['candle_rebuilt_at'] = gmdate('c', $now);
        return $state;
    }

    public static function tick(string $file, string $basketFile, ?int $now = null, string $source = 'page', ?callable $fetcher = null): array
    {
        $now = $now ?? time();
        $dir = dirname($file);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $lock = fopen($dir . '/.strat2.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $state = self::loadState($file);
            if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
            $roboForce = false;
            if (!ForexRoboV1::switched($state)) {
                $rb = self::rebuildRobo($state, $now);
                if ($rb === null) return $state;   // keep saved state; retry on the next tick
                $state = $rb;
                $roboForce = true;
            }
            $basket = null;
            if (is_file($basketFile)) { $bj = json_decode((string)@file_get_contents($basketFile), true); if (is_array($bj)) $basket = $bj; }
            // news: reuse the calendar already downloaded by the current strategy when it is fresh
            if ($basket && !empty($basket['news']['ok']) && !empty($basket['news']['fetched_at'])) {
                $mine = $state['news']['fetched_at'] ?? null;
                if (!$mine || strtotime((string)$basket['news']['fetched_at']) >= strtotime((string)$mine)) $state['news'] = $basket['news'];
            }
            if (!self::newsUsable($state['news'], $now)) {
                $lt = $state['news']['last_try'] ?? null;
                if (!$lt || $now - strtotime((string)$lt) >= 1800) {
                    $body = ForexBasketV1::httpGet(self::NEWS_URL, 12);
                    $pn = is_string($body) ? ForexBasketV1::parseNews($body) : null;
                    $state['news']['last_try'] = gmdate('c', $now);
                    if ($pn !== null) $state['news'] = ['fetched_at' => gmdate('c', $now), 'ok' => true, 'events' => $pn['events'], 'week_end' => $pn['week_end'], 'error' => null];
                }
            }
            $last = $state['quotes']['fetched_at'] ?? null;
            if ($roboForce || !$last || $now - strtotime((string)$last) >= self::MIN_FETCH_GAP) {
                $ok = []; $bad = [];
                foreach (self::SYMBOLS as $s) {
                    $needM15 = in_array($s, self::A_PAIRS, true);
                    $q = null;
                    if ($fetcher) { try { $q = $fetcher($s, $needM15); } catch (Throwable $e) { $q = null; } }
                    else {
                        $q = ['m15' => null, 'h1' => null];
                        // reuse fresh RoboForex data of the current strategy for symbols it already downloads
                        $bd = $basket['data'][$s] ?? null;
                        $bf = $basket['quotes']['fetched_at'] ?? null;
                        $fresh = $bd && $bf && $basket && ForexRoboV1::switched($basket) && $now - strtotime((string)$bf) < 600;
                        if ($fresh && (!$needM15 || !empty($bd['m15'])) && !empty($bd['h1'])) {
                            $q = ['m15' => $needM15 ? ['bars' => $bd['m15'], 'price' => $bd['price'] ?? null, 'time' => $bd['price_time'] ?? null] : null,
                                  'h1' => ['bars' => $bd['h1'], 'price' => $bd['price'] ?? null, 'time' => $bd['price_time'] ?? null], 'reuse' => true];
                        } else {
                            if ($needM15) $q['m15'] = ForexRoboV1::series($s, 'M15', 35 * 86400, $now);
                            $q['h1'] = ForexRoboV1::series($s, 'H1', 400 * 86400, $now);
                        }
                    }
                    $got = false;
                    foreach (['m15', 'h1'] as $kind) {
                        if (empty($q[$kind]['bars'])) continue;
                        $got = true;
                        $step = $kind === 'm15' ? 900 : 3600;
                        foreach ($q[$kind]['bars'] as $t => $bb) if (((int)$t) % $step === 0) $state['data'][$s][$kind][(string)$t] = array_map('floatval', array_slice($bb, 0, 4));
                        ksort($state['data'][$s][$kind], SORT_NUMERIC);
                        $max = $kind === 'm15' ? self::MAX_M15 : self::MAX_H1;
                        if (count($state['data'][$s][$kind]) > $max) $state['data'][$s][$kind] = array_slice($state['data'][$s][$kind], -$max, null, true);
                    }
                    if ($got) {
                        $ok[] = $s;
                        $src = !empty($q['m15']['price']) ? $q['m15'] : ($q['h1'] ?? null);
                        if ($src && !empty($src['price'])) { $state['data'][$s]['price'] = (float)$src['price']; $state['data'][$s]['price_time'] = (int)($src['time'] ?? $now); }
                    } else $bad[] = $s;
                }
                $state['quotes'] = ['fetched_at' => gmdate('c', $now), 'ok_pairs' => $ok, 'failed_pairs' => $bad, 'error' => $bad ? 'Немає котирувань: ' . implode(', ', $bad) : null];
            }
            $state = self::replay($state, $now);
            $state['last_tick'] = ['at' => gmdate('c', $now), 'source' => $source];
            if ($source === 'cron') $state['last_cron_tick'] = ['at' => gmdate('c', $now)];
            ForexBasketV1::saveState($file, $state);
            return $state;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    // ------------------------------------------------------------------ monitor

    public static function monitorFile(string $file): array
    {
        if (!is_file($file)) return ['ok' => false];
        $s = json_decode((string)@file_get_contents($file), true);
        if (!is_array($s)) return ['ok' => false];
        return self::monitor($s + self::emptyState());
    }

    public static function monitor(array $state): array
    {
        $now = time();
        $a = $state['a']; $b = $state['b'];
        $aOpen = [];
        foreach ($a['open'] as $o) {
            $px = $state['data'][$o['pair']]['price'] ?? null;
            $conv = self::quoteUsd($state, $o['pair'], $now) ?? (float)$o['conv'];
            $o['price'] = $px;
            $o['pnl_usd'] = $px === null ? null : $o['dir'] * self::UNITS * ((float)$px - $o['entry']) * $conv - self::spreadUsd($o['pair'], $conv);
            $o['pips_now'] = $px === null ? null : $o['dir'] * ((float)$px - $o['entry']) / self::pip($o['pair']);
            $aOpen[] = $o;
        }
        $aPairs = [];
        foreach (self::A_PAIRS as $p) {
            $s = $a['status'][$p] ?? [];
            $aPairs[] = ['pair' => $p, 'price' => $state['data'][$p]['price'] ?? null, 'spread_pips' => self::SPREAD_PIPS[$p]] + $s + ['status' => '—', 'reason' => 'ще не оцінено'];
        }
        $bOpen = [];
        foreach ($b['open'] as $o) {
            $p1 = $state['data'][$o['sym1']]['price'] ?? null; $p2 = $state['data'][$o['sym2']]['price'] ?? null;
            $o['price1'] = $p1; $o['price2'] = $p2;
            $o['pnl_usd'] = ($p1 === null || $p2 === null) ? null : self::bFloating($o, (float)$p1, (float)$p2) - self::spreadUsd($o['sym1'], 1.0) - self::spreadUsd($o['sym2'], 1.0);
            $al = self::bAligned($state, $o['sym1'], $o['sym2']);
            $n = count($al);
            $st = $n > self::B_N ? self::bStats(array_column($al, 1), array_column($al, 2), $n - 1) : null;
            $o['z_now'] = $st['z'] ?? null; $o['rho_now'] = $st['rho'] ?? null;
            $o['hours'] = round(($now - strtotime($o['opened_at'])) / 3600, 1);
            $bOpen[] = $o;
        }
        $bLinks = [];
        foreach (self::B_LINKS as $key => [$s1, $s2]) {
            $s = $b['status'][$key] ?? [];
            $bLinks[] = ['link' => $key, 'sym1' => $s1, 'sym2' => $s2, 'price1' => $state['data'][$s1]['price'] ?? null, 'price2' => $state['data'][$s2]['price'] ?? null]
                + $s + ['status' => '—', 'reason' => 'ще не оцінено'];
        }
        $day = ForexBasketV1::kyivDay($now);
        $pack = static function (array $st, array $open, float $ds) use ($day) {
            $fl = 0.0; foreach ($open as $o) if ($o['pnl_usd'] !== null) $fl += $o['pnl_usd'];
            return ['open' => $open, 'closed' => array_slice(array_reverse($st['closed']), 0, 20), 'totals' => $st['totals'],
                'balance' => self::DEPOSIT, 'equity' => self::DEPOSIT + (float)$st['totals']['realized_usd'], 'floating' => $fl, 'lot' => self::LOT,
                'day_realized' => self::realizedOnDay($st, $day), 'daily_stop' => $ds, 'loss_streak' => (int)($st['loss_streak'] ?? 0),
                'paused_today' => ($st['pause_day'] ?? null) === $day, 'started_at' => $st['started_at'] ?? null,
                'last_bar' => $st['last_processed_bar'] ? gmdate('c', (int)$st['last_processed_bar']) : null,
                'events' => array_slice(array_reverse($st['events']), 0, 15)];
        };
        return ['ok' => true,
            'a' => $pack($a, $aOpen, self::A_DAILY_STOP) + ['name' => self::A_NAME, 'pairs' => $aPairs, 'news_ok' => self::newsUsable($state['news'], $now)],
            'b' => $pack($b, $bOpen, self::B_DAILY_STOP) + ['name' => self::B_NAME, 'links' => $bLinks],
            'quotes' => $state['quotes'] ?? null, 'last_tick' => $state['last_tick'] ?? null, 'last_cron_tick' => $state['last_cron_tick'] ?? null,
            'news' => ['ok' => self::newsUsable($state['news'], $now), 'fetched_at' => $state['news']['fetched_at'] ?? null]];
    }
}
