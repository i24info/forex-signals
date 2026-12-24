<?php
declare(strict_types=1);
/**
 * ForexSignalsV1 — free daily Forex signals + paper-trading simulation with simple online learning.
 *
 * Data: ECB euro foreign exchange reference rates (daily, ~16:00 CET), free, no key.
 *   - history:  eurofxref-hist.xml (full, since 1999), fetched once to initialise;
 *   - updates:  eurofxref-hist-90d.xml (small), merged into the stored close series.
 * Timeframe: one close per business day (ECB reference rate). No intraday data.
 *
 * Model (transparent): five features per pair in [-1, 1] (trend, momentum, breakout, mean reversion, RSI).
 *   score = sum(w_f * feature_f); BUY if score >= threshold, SELL if score <= -threshold, else no trade.
 * Paper trade: entered at the close of the signal day, held HOLD_DAYS closes, pays SPREAD_PIPS.
 * Learning: after every closed trade each weight moves toward the features that were right and away from
 *   those that were wrong (multiplicative, bounded, renormalised); the threshold rises when recent trades lose
 *   and falls when they win. Every adaptation is logged.
 * Paper trading only: no broker connection, no real orders.
 */
final class ForexSignalsV1
{
    public const VERSION = '1.0';
    public const PAIRS = ['EURUSD', 'GBPUSD', 'USDJPY', 'USDCHF', 'AUDUSD', 'USDCAD', 'NZDUSD'];
    public const FEATURES = ['trend', 'momentum', 'breakout', 'reversion', 'rsi'];
    public const HOLD_DAYS = 5;
    public const WARMUP = 60;
    public const START_BALANCE = 10000.0;
    public const STAKE = 1000.0;          // notional per paper trade, fixed
    public const SPREAD_PIPS = 1.0;
    public const W_MIN = 0.05;
    public const W_MAX = 0.50;
    public const LEARN_RATE = 0.05;
    public const THR_MIN = 0.05;
    public const THR_MAX = 0.30;
    public const THR_INIT = 0.15;
    public const ECB_HIST = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist.xml';
    public const ECB_90D = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist-90d.xml';

    // ------------------------------------------------------------------ data

    /** Parse an ECB eurofxref XML string into [date => [CUR => rate per 1 EUR]] sorted by date ascending. */
    public static function parseEcb(string $xml): array
    {
        $out = [];
        if (!preg_match_all("/<Cube\\s+time=['\"](\\d{4}-\\d{2}-\\d{2})['\"]\\s*>(.*?)<\\/Cube>/s", $xml, $days, PREG_SET_ORDER)) {
            return [];
        }
        foreach ($days as $d) {
            $rates = ['EUR' => 1.0];
            if (preg_match_all("/currency=['\"]([A-Z]{3})['\"]\\s+rate=['\"]([0-9.]+)['\"]/", $d[2], $cs, PREG_SET_ORDER)) {
                foreach ($cs as $c) $rates[$c[1]] = (float)$c[2];
            }
            $out[$d[1]] = $rates;
        }
        ksort($out);
        return $out;
    }

    /** Close price of a pair from EUR-based rates, or null if a currency is missing. */
    public static function pairClose(string $pair, array $rates): ?float
    {
        $b = substr($pair, 0, 3); $q = substr($pair, 3, 3);
        if (empty($rates[$b]) || empty($rates[$q])) return null;
        return $rates[$q] / $rates[$b];
    }

    public static function pip(string $pair): float { return str_ends_with($pair, 'JPY') ? 0.01 : 0.0001; }

    public static function fetch(string $url, int $timeout = 30): string
    {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'BETS-ForexSignals/' . self::VERSION . ' (paper simulation)'],
            'https' => ['timeout' => $timeout]]);
        $body = @file_get_contents($url, false, $ctx);
        if (!is_string($body) || $body === '' || !str_contains($body, 'Cube')) throw new RuntimeException('ECB fetch failed: ' . $url);
        return $body;
    }

    // ------------------------------------------------------------------ features

    /** Features at index $i using closes[0..$i] only (no look-ahead). Needs $i >= WARMUP. */
    public static function features(array $c, int $i): array
    {
        $rets = [];
        for ($k = $i - 19; $k <= $i; $k++) $rets[] = log($c[$k] / $c[$k - 1]);
        $mean = array_sum($rets) / count($rets);
        $var = 0.0; foreach ($rets as $r) $var += ($r - $mean) ** 2;
        $sd = max(sqrt($var / count($rets)), 1e-6);

        $sma = static function (int $n) use ($c, $i): float { $s = 0.0; for ($k = $i - $n + 1; $k <= $i; $k++) $s += $c[$k]; return $s / $n; };
        $trend = tanh((($sma(10) - $sma(50)) / $c[$i]) / ($sd * 3));
        $momentum = tanh(log($c[$i] / $c[$i - 10]) / ($sd * sqrt(10)));

        $hi = -INF; $lo = INF;
        for ($k = $i - 20; $k < $i; $k++) { $hi = max($hi, $c[$k]); $lo = min($lo, $c[$k]); }
        $breakout = $c[$i] > $hi ? 1.0 : ($c[$i] < $lo ? -1.0 : 0.0);

        $m20 = $sma(20); $sv = 0.0;
        for ($k = $i - 19; $k <= $i; $k++) $sv += ($c[$k] - $m20) ** 2;
        $sdPrice = max(sqrt($sv / 20), 1e-9);
        $reversion = -tanh((($c[$i] - $m20) / $sdPrice) / 2);

        $gain = 0.0; $loss = 0.0;
        for ($k = $i - 13; $k <= $i; $k++) { $d = $c[$k] - $c[$k - 1]; if ($d > 0) $gain += $d; else $loss -= $d; }
        $rsi = $loss == 0.0 ? 100.0 : 100.0 - 100.0 / (1.0 + $gain / $loss);
        $rsiF = tanh(($rsi - 50.0) / 25.0);

        return ['trend' => $trend, 'momentum' => $momentum, 'breakout' => $breakout, 'reversion' => $reversion, 'rsi' => $rsiF];
    }

    public static function score(array $weights, array $features): float
    {
        $s = 0.0; foreach (self::FEATURES as $f) $s += ($weights[$f] ?? 0.0) * ($features[$f] ?? 0.0);
        return $s;
    }

    public static function direction(float $score, float $threshold): int
    {
        return $score >= $threshold ? 1 : ($score <= -$threshold ? -1 : 0);
    }

    public static function initialWeights(): array { return array_fill_keys(self::FEATURES, 1.0 / count(self::FEATURES)); }

    // ------------------------------------------------------------------ learning

    /** Multiplicative update of weights from one closed trade. $dir: +1 buy, -1 sell; $ret: signed log move over the holding period. */
    public static function learnWeights(array $w, array $features, int $dir, float $ret): array
    {
        $out = [];
        foreach (self::FEATURES as $f) {
            $agree = ($features[$f] ?? 0.0) * $dir;           // >0: feature supported the trade direction
            $correct = $agree * ($ret <=> 0);                    // sign: did the feature agree with the realised move?
            $mag = min(abs($ret) / 0.01, 1.0);                 // scale by move size, capped at 1%
            $v = ($w[$f] ?? 0.2) * exp(self::LEARN_RATE * $correct * $mag);
            $out[$f] = min(self::W_MAX, max(self::W_MIN, $v));
        }
        // project onto {sum = 1, W_MIN <= w <= W_MAX}: fix saturated weights, rescale the free ones
        $fixed = [];
        for ($it = 0; $it < 10; $it++) {
            $fixedSum = array_sum($fixed); $freeSum = 0.0;
            foreach ($out as $f => $v) if (!isset($fixed[$f])) $freeSum += $v;
            $changed = false;
            foreach ($out as $f => $v) {
                if (isset($fixed[$f]) || $freeSum <= 0) continue;
                $scaled = $v * (1.0 - $fixedSum) / $freeSum;
                if ($scaled > self::W_MAX) { $fixed[$f] = self::W_MAX; $changed = true; }
                elseif ($scaled < self::W_MIN) { $fixed[$f] = self::W_MIN; $changed = true; }
            }
            if (!$changed) {
                foreach ($out as $f => $v) $out[$f] = isset($fixed[$f]) ? $fixed[$f] : $v * (1.0 - $fixedSum) / $freeSum;
                break;
            }
        }
        return $out;
    }

    /** Threshold adaptation from the last closed trades of a pair (net pips). */
    public static function learnThreshold(float $thr, array $recentNetPips): float
    {
        if (count($recentNetPips) < 10) return $thr;
        $wins = count(array_filter($recentNetPips, static fn($p) => $p > 0));
        $wr = $wins / count($recentNetPips);
        if ($wr < 0.45) $thr += 0.01;
        elseif ($wr > 0.55) $thr -= 0.005;
        return min(self::THR_MAX, max(self::THR_MIN, $thr));
    }

    /** Net result of a paper trade. */
    public static function tradeResult(string $pair, int $dir, float $entry, float $exit): array
    {
        $pip = self::pip($pair);
        $gross = $dir * ($exit - $entry) / $pip;
        $net = $gross - self::SPREAD_PIPS;
        $ret = $dir * log($exit / $entry);
        $usd = self::STAKE * $dir * ($exit / $entry - 1.0) - self::STAKE * self::SPREAD_PIPS * $pip / $entry;
        return ['gross_pips' => $gross, 'net_pips' => $net, 'log_return' => $ret, 'usd' => $usd];
    }

    // ------------------------------------------------------------------ state

    public static function emptyState(): array
    {
        $pairs = [];
        foreach (self::PAIRS as $p) $pairs[$p] = ['weights' => self::initialWeights(), 'threshold' => self::THR_INIT, 'open' => null,
            'last_date' => null, 'closes' => [], 'recent' => [], 'learn_events' => 0];
        return ['version' => self::VERSION, 'created_at' => gmdate('c'), 'updated_at' => null, 'forward_from' => null,
            'source' => 'ECB euro reference rates (daily)', 'pairs' => $pairs, 'trades' => [], 'signals' => [], 'learning_log' => [],
            'runs' => [], 'last_run' => null, 'stats' => []];
    }

    public static function loadState(string $file): array
    {
        if (!is_file($file)) return self::emptyState();
        $j = json_decode((string)file_get_contents($file), true);
        if (!is_array($j) || !isset($j['pairs'])) throw new RuntimeException('Forex state file is corrupt: ' . $file);
        return $j;
    }

    public static function saveState(string $file, array $state): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Cannot create ' . $dir);
        $tmp = $file . '.tmp';
        if (file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)) === false) throw new RuntimeException('Cannot write ' . $tmp);
        if (!rename($tmp, $file)) throw new RuntimeException('Cannot replace ' . $file);
    }

    /**
     * Merge new closes and advance the simulation to the latest date. Idempotent: dates already processed are skipped.
     * $history: [date => [CUR => rate]] ascending. $mode: 'init' marks all trades as backfill; 'forward' marks new trades as forward.
     */
    public static function advance(array $state, array $history, string $mode = 'forward'): array
    {
        foreach (self::PAIRS as $pair) {
            $ps = &$state['pairs'][$pair];
            foreach ($history as $date => $rates) {
                $px = self::pairClose($pair, $rates);
                if ($px !== null && $px > 0) $ps['closes'][$date] = round($px, 6);
            }
            ksort($ps['closes']);
            $dates = array_keys($ps['closes']);
            $closes = array_values($ps['closes']);
            $n = count($dates);
            $start = self::WARMUP;
            if ($ps['last_date'] !== null) {
                $idx = array_search($ps['last_date'], $dates, true);
                $start = $idx === false ? self::WARMUP : $idx + 1;
            }
            for ($i = max($start, self::WARMUP); $i < $n; $i++) {
                $date = $dates[$i];
                $phase = $mode === 'init' ? 'backfill' : 'forward';
                // 1) settle open trade if its exit day has come
                if ($ps['open'] !== null && --$ps['open']['bars_left'] <= 0) {
                    $o = $ps['open'];
                    $res = self::tradeResult($pair, $o['dir'], $o['entry'], $closes[$i]);
                    $trade = ['pair' => $pair, 'dir' => $o['dir'], 'entry_date' => $o['date'], 'entry' => $o['entry'], 'exit_date' => $date,
                        'exit' => $closes[$i], 'score' => $o['score'], 'threshold' => $o['threshold'], 'gross_pips' => round($res['gross_pips'], 1),
                        'net_pips' => round($res['net_pips'], 1), 'usd' => round($res['usd'], 2), 'phase' => $o['phase']];
                    $state['trades'][] = $trade;
                    $sk = $pair . '|' . $o['phase'];
                    $st = $state['stats'][$sk] ?? self::blank();
                    $st['trades']++; $st['net_pips'] += $res['net_pips']; $st['usd'] += $res['usd'];
                    if ($res['net_pips'] > 0) $st['wins']++;
                    $state['stats'][$sk] = $st;
                    $before = ['weights' => $ps['weights'], 'threshold' => $ps['threshold']];
                    $ps['weights'] = self::learnWeights($ps['weights'], $o['features'], $o['dir'], $res['log_return']);
                    $ps['recent'][] = $res['net_pips'];
                    if (count($ps['recent']) > 20) array_shift($ps['recent']);
                    $ps['threshold'] = self::learnThreshold($ps['threshold'], $ps['recent']);
                    $ps['learn_events']++;
                    $state['learning_log'][] = ['date' => $date, 'pair' => $pair, 'phase' => $o['phase'], 'net_pips' => $trade['net_pips'],
                        'w_before' => array_map(static fn($v) => round($v, 4), $before['weights']), 'w_after' => array_map(static fn($v) => round($v, 4), $ps['weights']),
                        'thr_before' => round($before['threshold'], 3), 'thr_after' => round($ps['threshold'], 3)];
                    $ps['open'] = null;
                }
                // 2) signal for today
                $f = self::features($closes, $i);
                $score = self::score($ps['weights'], $f);
                $dir = self::direction($score, $ps['threshold']);
                $action = 'none';
                if ($dir !== 0 && $ps['open'] === null) {
                    $ps['open'] = ['dir' => $dir, 'date' => $date, 'entry' => $closes[$i], 'bars_left' => self::HOLD_DAYS,
                        'features' => $f, 'score' => round($score, 4), 'threshold' => $ps['threshold'], 'phase' => $phase];
                    $action = 'open';
                } elseif ($dir !== 0) {
                    $action = 'busy';
                }
                $sig = ['date' => $date, 'pair' => $pair, 'close' => $closes[$i], 'score' => round($score, 4),
                    'threshold' => round($ps['threshold'], 3), 'signal' => $dir === 1 ? 'BUY' : ($dir === -1 ? 'SELL' : 'FLAT'),
                    'action' => $action, 'phase' => $phase];
                $state['signals'][] = $sig;
                $ps['last_signal'] = $sig;
                $ps['last_date'] = $date;
            }
            // keep only the latest closes needed (warmup + buffer) to bound file size
            if (count($ps['closes']) > 400) $ps['closes'] = array_slice($ps['closes'], -400, null, true);
            unset($ps);
        }
        // bound logs
        usort($state['signals'], static fn($a, $b) => [$a['date'], $a['pair']] <=> [$b['date'], $b['pair']]);
        if (count($state['signals']) > 7 * 120) $state['signals'] = array_slice($state['signals'], -7 * 120);
        if (count($state['trades']) > 1500) $state['trades'] = array_slice($state['trades'], -1500);
        usort($state['learning_log'], static fn($a, $b) => [$a['date'], $a['pair']] <=> [$b['date'], $b['pair']]);
        if (count($state['learning_log']) > 600) $state['learning_log'] = array_slice($state['learning_log'], -600);
                return $state;
    }

    public static function closedCount(array $state): int
    {
        $n = 0; foreach (($state['stats'] ?? []) as $st) $n += (int)$st['trades'];
        return $n;
    }

    // ------------------------------------------------------------------ summary for the page

    public static function summary(array $state): array
    {
        $by = [];
        foreach (self::PAIRS as $p) $by[$p] = ['backfill' => self::blank(), 'forward' => self::blank()];
        $tot = ['backfill' => self::blank(), 'forward' => self::blank()];
        foreach (($state['stats'] ?? []) as $sk => $st) {
            [$p, $ph] = explode('|', $sk);
            if (!isset($by[$p][$ph])) continue;
            foreach (['trades', 'wins', 'net_pips', 'usd'] as $k) { $by[$p][$ph][$k] = $st[$k]; $tot[$ph][$k] += $st[$k]; }
        }
        return ['pairs' => $by, 'total' => $tot];
    }

    private static function blank(): array { return ['trades' => 0, 'wins' => 0, 'net_pips' => 0.0, 'usd' => 0.0]; }
}
