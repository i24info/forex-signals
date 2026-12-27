<?php
declare(strict_types=1);
/**
 * ForexScalpV1 — scalping, paper only (added 24.12.2026):
 *   main   «Трендовий відкат M5» (Raschke + Brooks + VWAP): EURUSD, GBPUSD, USDJPY; London open 10:15–12:00 and overlap 15:00–18:00 Kyiv.
 *   backup «Азійський діапазон»: AUDUSD, USDJPY; 02:00–09:00 Kyiv.
 * Fixed deposit 100 USD, fixed 0.01 lot (1000 units) per trade.
 * Decisions on completed M5 bars; pending stop orders are filled on later M5 bars. Missed bars are replayed in time order.
 * Own state: storage/private/forex/scalp.json. Quotes: Yahoo Finance M5 (range 60d) and M15 (range 60d). News: FF weekly JSON.
 * Holiday pause removed 25.12.2026: scalping may open new entries every day, including 24.12.2026–02.01.2027.
 * Weekend, Friday after 19:00 and rollover blocks stay as written in the strategy rules.
 */
final class ForexScalpV1
{
    public const VERSION = '1.0';
    public const ID = 'scalp_m5_pullback_vwap';
    public const NAME = 'Скальпінг · «Трендовий відкат M5» + запасна «Азійський діапазон»';
    public const MAIN_PAIRS = ['EURUSD', 'GBPUSD', 'USDJPY'];
    public const ASIA_PAIRS = ['AUDUSD', 'USDJPY'];
    public const SYMBOLS = ['EURUSD', 'GBPUSD', 'USDJPY', 'AUDUSD'];
    public const YAHOO_M5 = 'https://query2.finance.yahoo.com/v8/finance/chart/%s=X?interval=5m&range=60d';
    public const YAHOO_M15 = 'https://query2.finance.yahoo.com/v8/finance/chart/%s=X?interval=15m&range=60d';
    public const MAX_M5 = 18000;
    public const MAX_M15 = 6000;
    public const MIN_FETCH_GAP = 20;
    public const DEPOSIT = 100.0;
    public const LOT = 0.01;
    public const UNITS = 1000.0;

    public const EMA_M15 = 50;
    public const EMA_M5 = 20;
    public const ADX_N = 14;
    public const ATR_N = 14;
    public const RSI_N = 14;
    public const ADX_OVERHEAT = 40.0;       // third/fourth pullback skipped when ADX is above this
    public const PENDING_BARS = 3;          // pending stop order expires after 3 M5 candles
    public const SECOND_ENTRY_BARS = 3;     // second attempt within 3 M5 candles after the first was stopped
    public const CHAOS_MULT = 2.0;
    public const DAILY_STOP_USD = -2.0;     // -2R with fixed lot, R varies -> -2.00 USD realized per Kyiv day
    public const WEEKLY_STOP_USD = -5.0;    // -5% of 100 USD
    public const LOSS_STREAK = 3;
    public const HOLIDAY_FROM = '2026-12-24';
    public const HOLIDAY_TO = '2027-01-02';

    public const BB_N = 20;
    public const BB_K = 2.0;
    public const ASIA_ADX_MAX = 20.0;
    public const ASIA_BREAK_ATR = 0.25;

    /** Median Dukascopy ask-bid, pips (filled from measurement; see page). */
    public const SPREAD_PIPS = ['EURUSD' => 0.30, 'GBPUSD' => 0.60, 'USDJPY' => 0.40, 'AUDUSD' => 0.80];

    /** Parameters that learning may tune (ranges from the instruction). Defaults = deterministic choices. */
    public static array $P = [];
    public const DEFAULTS = ['adx_min' => 25.0, 'stop_offset' => 1.0, 'time_stop' => 7, 'news_pad_min' => 15, 'max_day' => 6, 'range_max' => 15.0, 'sl_atr' => 1.25];

    private static array $C = [];
    private static array $M = [];
    private static function stamp(array $state, string $sym, string $kind): string
    {
        $d = $state['data'][$sym][$kind] ?? [];
        return count($d) . ':' . (string)array_key_last($d);
    }
    private static function cachedSeries(array $state, string $sym, string $kind): array
    {
        $k = $sym . $kind . self::stamp($state, $sym, $kind);
        if (!isset(self::$C[$k])) {
            if (count(self::$C) > 40) self::$C = [];
            $arr = self::series($state, $sym, $kind);
            $idx = [];
            foreach ($arr as $j => $b) $idx[$b[0]] = $j;
            $cl = array_column($arr, 4);
            $c = ['bars' => $arr, 'idx' => $idx];
            if ($kind === 'm5') { $c['ema20'] = self::ema($cl, self::EMA_M5); $c['adx'] = ForexBasketV1::adxSeries($arr); $c['atr'] = ForexBasketV1::atrSeries($arr); $c['rsi'] = self::rsi($cl); }
            else { $c['ema50'] = self::ema($cl, self::EMA_M15); $c['adx'] = ForexBasketV1::adxSeries($arr); }
            self::$C[$k] = $c;
        }
        return self::$C[$k];
    }
    /** Last index with bar start <= $upto, or -1. */
    private static function lastIdx(array $c, int $upto): int
    {
        $b = $c['bars']; $lo = 0; $hi = count($b) - 1; $r = -1;
        while ($lo <= $hi) { $m = intdiv($lo + $hi, 2); if ($b[$m][0] <= $upto) { $r = $m; $lo = $m + 1; } else $hi = $m - 1; }
        return $r;
    }

    public static function pip(string $pair): float { return str_ends_with($pair, 'JPY') ? 0.01 : 0.0001; }
    private static function p(string $k) { return self::$P[$k] ?? self::DEFAULTS[$k]; }

    // ------------------------------------------------------------------ indicators

    public static function ema(array $c, int $n): array
    {
        $out = array_fill(0, count($c), null); $k = 2 / ($n + 1); $e = null;
        for ($i = 0; $i < count($c); $i++) {
            if ($i < $n - 1) continue;
            if ($e === null) { $e = array_sum(array_slice($c, 0, $n)) / $n; } else { $e = $c[$i] * $k + $e * (1 - $k); }
            $out[$i] = $e;
        }
        return $out;
    }

    public static function rsi(array $c, int $n = self::RSI_N): array
    {
        $out = array_fill(0, count($c), null); $g = null; $l = null;
        for ($i = 1; $i < count($c); $i++) {
            $d = $c[$i] - $c[$i - 1]; $up = max($d, 0); $dn = max(-$d, 0);
            if ($i <= $n) { $g = ($g ?? 0) + $up; $l = ($l ?? 0) + $dn; if ($i < $n) continue; $g /= $n; $l /= $n; }
            else { $g = ($g * ($n - 1) + $up) / $n; $l = ($l * ($n - 1) + $dn) / $n; }
            $out[$i] = $l == 0 ? 100.0 : 100 - 100 / (1 + $g / $l);
        }
        return $out;
    }

    public static function bb(array $c, int $i, int $n = self::BB_N, float $k = self::BB_K): ?array
    {
        if ($i < $n - 1) return null;
        $s = 0.0; for ($j = $i - $n + 1; $j <= $i; $j++) $s += $c[$j];
        $m = $s / $n; $v = 0.0; for ($j = $i - $n + 1; $j <= $i; $j++) $v += ($c[$j] - $m) ** 2;
        $sd = sqrt($v / $n);
        return [$m, $m + $k * $sd, $m - $k * $sd];
    }

    private static function median(array $a): ?float
    {
        $a = array_values(array_filter($a, static fn($x) => $x !== null));
        if (!$a) return null;
        sort($a); $n = count($a);
        return $n % 2 ? $a[intdiv($n, 2)] : ($a[$n / 2 - 1] + $a[$n / 2]) / 2;
    }

    // ------------------------------------------------------------------ time filters

    public static function kyivDay(int $ts): string { return ForexBasketV1::kyivDay($ts); }
    public static function kyivMin(int $ts): int { return ForexBasketV1::kyivMinutes($ts); }

    public static function holiday(int $ts): bool
    {
        return false;   // holiday pause removed 25.12.2026
    }

    /** Common forbidden windows: rollover 23:00–01:00, Friday from 19:00, weekend, holiday pause. */
    public static function commonBlock(int $ts): ?string
    {
        $d = ForexBasketV1::kyiv($ts); $m = self::kyivMin($ts); $w = (int)$d->format('N');
        if ($w >= 6) return 'вихідні';
        if ($m >= 23 * 60 || $m < 60) return 'ролловер 23:00–01:00';
        if ($w === 5 && $m >= 19 * 60) return 'п\'ятниця після 19:00';
        return null;
    }

    /** Main strategy session at decision time $ts: london (10:15–12:00) or overlap (15:00–18:00), else null. */
    public static function mainSession(int $ts): ?string
    {
        $m = self::kyivMin($ts);
        if ($m >= 10 * 60 + 15 && $m < 12 * 60) return 'london';
        if ($m >= 15 * 60 && $m < 18 * 60) return 'overlap';
        return null;
    }

    public static function asiaSession(int $ts): bool
    {
        $m = self::kyivMin($ts);
        return $m >= 2 * 60 && $m < 9 * 60;
    }

    /** Session VWAP start (unix) for a bar time: London open 10:00 Kyiv, reset at New York open 15:00 Kyiv; before 10:00 from 00:00 Kyiv. */
    public static function vwapStart(int $ts): int
    {
        $d = ForexBasketV1::kyiv($ts); $m = self::kyivMin($ts);
        $mid = new DateTimeImmutable($d->format('Y-m-d') . ' 00:00', new DateTimeZone('Europe/Kyiv'));
        $h = $m >= 15 * 60 ? 15 : ($m >= 10 * 60 ? 10 : 0);
        return $mid->getTimestamp() + $h * 3600;
    }

    /** Unweighted cumulative average of typical price (H+L+C)/3 from the session start (Yahoo volume is zero). */
    public static function vwap(array $m5, int $i, int $start): ?float
    {
        $s = 0.0; $n = 0;
        for ($j = $i; $j >= 0; $j--) {
            if ($m5[$j][0] < $start) break;
            $s += ($m5[$j][2] + $m5[$j][3] + $m5[$j][4]) / 3; $n++;
        }
        return $n ? $s / $n : null;
    }

    // ------------------------------------------------------------------ news

    public static function newsBlock(array $news, string $pair, int $ts): ?array
    {
        $cc = [substr($pair, 0, 3), substr($pair, 3, 3)];
        $pad = (int)self::p('news_pad_min') * 60;
        foreach (($news['events'] ?? []) as $e) {
            if (($e['impact'] ?? '') !== 'High' || !in_array($e['ccy'], $cc, true)) continue;
            if (abs($ts - (int)$e['ts']) <= $pad) return $e;
        }
        return null;
    }

    // ------------------------------------------------------------------ state

    public static function emptyState(): array
    {
        $data = [];
        foreach (self::SYMBOLS as $s) $data[$s] = ['m5' => [], 'm15' => [], 'price' => null, 'price_time' => null];
        return ['version' => self::VERSION, 'strategy' => self::ID, 'created_at' => gmdate('c'), 'started_at' => null, 'data' => $data,
            'news' => ['fetched_at' => null, 'ok' => false, 'events' => []], 'quotes' => ['fetched_at' => null, 'ok_pairs' => [], 'failed_pairs' => []],
            'open' => [], 'pending' => [], 'closed' => [], 'events' => [], 'trade_seq' => 0, 'setups' => [], 'status' => [],
            'loss_streak' => 0, 'pause_day' => null, 'totals' => ['trades' => 0, 'wins' => 0, 'losses' => 0, 'realized_usd' => 0.0, 'gross_usd' => 0.0, 'spread_usd' => 0.0],
            'last_processed_bar' => null, 'last_tick' => null, 'last_cron_tick' => null];
    }

    public static function loadState(string $file): array
    {
        if (!is_file($file)) return self::emptyState();
        $j = json_decode((string)file_get_contents($file), true);
        if (!is_array($j)) throw new RuntimeException('Scalp state file is corrupt');
        $e = self::emptyState();
        $j += $e;
        foreach (self::SYMBOLS as $s) $j['data'][$s] = ($j['data'][$s] ?? []) + $e['data'][$s];
        return $j;
    }

    public static function saveState(string $file, array $state): void
    {
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        rename($tmp, $file);
    }

    private static function event(array &$st, string $type, string $text, int $ts): void
    {
        $st['events'][] = ['at' => gmdate('c', $ts), 'type' => $type, 'text' => $text];
        if (count($st['events']) > 300) $st['events'] = array_slice($st['events'], -300);
    }

    private static function series(array $state, string $sym, string $kind, ?int $upto = null): array
    {
        $out = [];
        $step = $kind === 'm5' ? 300 : 900;
        foreach (($state['data'][$sym][$kind] ?? []) as $t => $b) {
            $t = (int)$t;
            if ($t % $step !== 0) continue;
            if ($upto !== null && $t > $upto) continue;
            $out[] = [$t, (float)$b[0], (float)$b[1], (float)$b[2], (float)$b[3]];
        }
        return $out;
    }

    private static function quoteUsd(array $state, string $pair, float $price): float
    {
        return str_ends_with($pair, 'JPY') ? 1.0 / max($price, 1e-9) : 1.0;
    }

    private static function spreadUsd(array $state, string $pair, float $price): float
    {
        return self::SPREAD_PIPS[$pair] * self::pip($pair) * self::UNITS * self::quoteUsd($state, $pair, $price);
    }

    // ------------------------------------------------------------------ limits

    private static function realized(array $st, callable $f): float
    {
        $s = 0.0; foreach ($st['closed'] as $c) if ($f(strtotime($c['exit_at']))) $s += (float)$c['pnl_usd'];
        return $s;
    }

    private static function entriesOnDay(array $st, string $day): int
    {
        $n = 0;
        foreach ($st['closed'] as $c) if (self::kyivDay(strtotime($c['opened_at'])) === $day) $n++;
        foreach ($st['open'] as $c) if (self::kyivDay(strtotime($c['opened_at'])) === $day) $n++;
        return $n;
    }

    /** Shared risk limits of the scalping strategy (main + backup). */
    public static function limitBlock(array $st, int $ts): ?string
    {
        $day = self::kyivDay($ts);
        if (($st['pause_day'] ?? null) === $day) return '3 збиткові угоди поспіль — пауза до завтра';
        $r = self::realized($st, static fn($x) => self::kyivDay($x) === $day);
        if ($r <= self::DAILY_STOP_USD + 1e-9) return sprintf('денний стоп −2 USD: сьогодні %+.2f USD', $r);
        $wk = (new DateTimeImmutable($day . ' 00:00', new DateTimeZone('Europe/Kyiv')))->modify('monday this week')->format('Y-m-d');
        $rw = self::realized($st, static fn($x) => self::kyivDay($x) >= $wk && self::kyivDay($x) <= $day);
        if ($rw <= self::WEEKLY_STOP_USD + 1e-9) return sprintf('тижневий ліміт −5 USD: за тиждень %+.2f USD', $rw);
        if (self::entriesOnDay($st, $day) + count($st['pending']) >= (int)self::p('max_day')) return sprintf('ліміт %d угод на день', (int)self::p('max_day'));
        return null;
    }

    private static function afterClose(array &$st, float $net, int $ts): void
    {
        if ($net < 0) {
            $st['loss_streak'] = (int)$st['loss_streak'] + 1;
            if ($st['loss_streak'] >= self::LOSS_STREAK) { $st['pause_day'] = self::kyivDay($ts); $st['loss_streak'] = 0; self::event($st, 'pause', '3 збиткові угоди поспіль — нові входи скальпінгу призупинено до завтра', $ts); }
        } else $st['loss_streak'] = 0;
    }

    // ------------------------------------------------------------------ trade management

    private static function close(array &$st, int $idx, float $price, int $ts, string $reason): void
    {
        $o = $st['open'][$idx];
        $conv = self::quoteUsd($st, $o['pair'], $price);
        $gross = $o['dir'] * self::UNITS * ($price - $o['entry']) * $conv;
        $spread = self::spreadUsd($st, $o['pair'], $price);
        $net = $gross - $spread;
        $o['exit'] = $price; $o['exit_at'] = gmdate('c', $ts); $o['exit_reason'] = $reason;
        $o['gross_usd'] = $gross; $o['spread_usd'] = $spread; $o['pnl_usd'] = $net;
        $o['pips'] = $o['dir'] * ($price - $o['entry']) / self::pip($o['pair']);
        $st['closed'][] = $o;
        if (count($st['closed']) > 1000) $st['closed'] = array_slice($st['closed'], -1000);
        array_splice($st['open'], $idx, 1);
        $st['totals']['trades']++; $st['totals']['realized_usd'] += $net; $st['totals']['gross_usd'] += $gross; $st['totals']['spread_usd'] += $spread;
        if ($net > 0) $st['totals']['wins']++; elseif ($net < 0) $st['totals']['losses']++;
        self::event($st, 'close', sprintf('Закрито %s %s #%d: %s, %+.1f п., нетто %+.2f USD', $o['pair'], $o['dir'] === 1 ? 'купівля' : 'продаж', $o['id'], $reason, $o['pips'], $net), $ts);
        self::afterClose($st, $net, $ts);
        // second entry after a stopped first main entry
        if (($o['setup'] ?? '') === 'main' && (int)($o['attempt'] ?? 1) === 1 && str_starts_with($reason, 'стоп')) {
            $key = $o['pair'];
            $st['setups'][$key]['second'] = ['dir' => $o['dir'], 'until' => $ts + self::SECOND_ENTRY_BARS * 300, 'pull_ext' => $o['pull_ext'], 'impulse_ext' => $o['impulse_ext'], 'avg_imp' => $o['avg_imp']];
        }
    }

    private static function barAt(array $state, string $pair, int $t): ?array
    {
        $b = $state['data'][$pair]['m5'][(string)$t] ?? null;
        return $b ? [(float)$b[0], (float)$b[1], (float)$b[2], (float)$b[3]] : null;
    }

    /** Fill pending stop orders and manage open trades on the M5 bar starting at $t. */
    private static function manageBar(array &$st, int $t): void
    {
        $end = $t + 300;
        // pending orders
        $keep = [];
        foreach ($st['pending'] as $p) {
            if ($t < $p['active_from']) { $keep[] = $p; continue; }
            $b = self::barAt($st, $p['pair'], $t);
            if ($b === null) { if ($t >= $p['expires_at']) self::event($st, 'expire', $p['pair'] . ': відкладений ордер скасовано (немає свічок)', $end); else $keep[] = $p; continue; }
            [$op, $h, $l, $c] = $b;
            $d = $p['dir'];
            $hit = $d === 1 ? $h >= $p['stop_price'] : $l <= $p['stop_price'];
            if (!$hit) {
                if ($t + 300 >= $p['expires_at']) { self::event($st, 'expire', sprintf('%s: відкладений ордер #%d не спрацював за %d свічки M5, скасовано', $p['pair'], $p['id'], self::PENDING_BARS), $end); $st['setups'][$p['pair']]['pending_expired'] = $end; }
                else $keep[] = $p;
                continue;
            }
            $why = self::commonBlock($t);
            if (!$why && ($lim = self::limitBlock($st, $t))) $why = $lim;
            foreach ($st['open'] as $o) if ($o['pair'] === $p['pair']) $why = 'вже відкрита угода по цій парі';
            if ($why) { self::event($st, 'skip', sprintf('%s: відкладений ордер скасовано — %s', $p['pair'], $why), $end); continue; }
            $entry = $d === 1 ? max($op, $p['stop_price']) : min($op, $p['stop_price']);
            $o = $p + ['entry' => $entry, 'opened_at' => gmdate('c', $t), 'bars' => 0, 'mfe' => 0.0, 'fill_bar' => $t];
            unset($o['stop_price'], $o['active_from'], $o['expires_at']);
            $o['entry_level'] = $p['stop_price'];
            $st['open'][] = $o;
            self::event($st, 'open', sprintf('Відкрито %s %s #%d (%s, спроба %d) по %.5f, SL %.5f, TP %.5f, 0.01 лота', $p['pair'], $d === 1 ? 'купівля' : 'продаж', $p['id'], $p['setup'] === 'main' ? 'відкат M5' : 'азійський діапазон', $p['attempt'] ?? 1, $entry, $p['sl'], $p['tp']), $t);
            // same bar: stop/target after fill (conservative: stop first)
            $i = count($st['open']) - 1;
            $ex = self::exitOnBar($st['open'][$i], $op, $h, $l, $c, true, $d === 1 ? $l : $h);
            if ($ex) self::close($st, $i, $ex[0], $end, $ex[1]);
        }
        $st['pending'] = $keep;
        $st['open'] = array_values($st['open']);

        // open trades
        $ids = array_map(static fn($o) => $o['id'], $st['open']);
        foreach ($ids as $id) {
            $i = null; foreach ($st['open'] as $k => $x) if ($x['id'] === $id) { $i = $k; break; }
            if ($i === null) continue;
            $o = $st['open'][$i];
            if ((int)($o['fill_bar'] ?? 0) === $t) continue;
            $b = self::barAt($st, $o['pair'], $t);
            if ($b === null) continue;
            [$op, $h, $l, $c] = $b;
            $bars = (int)$o['bars'] + 1;
            $st['open'][$i]['bars'] = $bars;
            $pip = self::pip($o['pair']);
            $fav = $o['dir'] === 1 ? ($h - $o['entry']) / $pip : ($o['entry'] - $l) / $pip;
            $st['open'][$i]['mfe'] = max((float)($o['mfe'] ?? 0), $fav);
            $ex = self::exitOnBar($o, $op, $h, $l, $c, false, null);
            if (!$ex && ($o['setup'] ?? '') === 'main') {
                $tsl = (int)self::p('time_stop');
                if ($bars >= $tsl && $st['open'][$i]['mfe'] < 1.0) $ex = [$c, sprintf('часовий стоп: %d свічок без руху на користь', $tsl)];
                elseif ($bars >= $tsl + 1) $ex = [$c, sprintf('часовий стоп: %d свічок', $tsl + 1)];
            }
            if (!$ex && ($o['setup'] ?? '') === 'asia' && !self::asiaSession($end)) $ex = [$c, 'кінець азійської сесії 09:00'];
            if ($ex) self::close($st, $i, (float)$ex[0], $end, $ex[1]);
        }
        $st['open'] = array_values($st['open']);
    }

    private static function exitOnBar(array $o, float $op, float $h, float $l, float $c, bool $fillBar, ?float $unused): ?array
    {
        if ($o['dir'] === 1) {
            if (!$fillBar && $op <= $o['sl']) return [$op, 'стоп-лос (розрив)'];
            if ($l <= $o['sl']) return [$o['sl'], 'стоп-лос'];
            if (!$fillBar && $op >= $o['tp']) return [$op, 'тейк (розрив)'];
            if ($h >= $o['tp'] && !$fillBar) return [$o['tp'], 'тейк'];
        } else {
            if (!$fillBar && $op >= $o['sl']) return [$op, 'стоп-лос (розрив)'];
            if ($h >= $o['sl']) return [$o['sl'], 'стоп-лос'];
            if (!$fillBar && $op <= $o['tp']) return [$op, 'тейк (розрив)'];
            if ($l <= $o['tp'] && !$fillBar) return [$o['tp'], 'тейк'];
        }
        return null;
    }

    // ------------------------------------------------------------------ context

    /** M15 context at decision time $end: +1 buy only, -1 sell only, 0 none. */
    public static function context(array $state, string $pair, array $m5, int $i5, int $end): array
    {
        $c15 = self::cachedSeries($state, $pair, 'm15');
        $m15 = $c15['bars'];
        $k = self::lastIdx($c15, $end - 900);
        if ($k < self::EMA_M15 + 3) return ['dir' => 0, 'why' => 'мало історії M15'];
        $ema = $c15['ema50'];
        $close = $m15[$k][4];
        $vw = self::vwap($m5, $i5, self::vwapStart($end - 1));
        $slope = $ema[$k] - $ema[$k - 1];
        $dir = 0;
        if ($vw !== null) {
            if ($close > $ema[$k] && $close > $vw && $slope > 0) $dir = 1;
            elseif ($close < $ema[$k] && $close < $vw && $slope < 0) $dir = -1;
        }
        return ['dir' => $dir, 'ema50' => $ema[$k], 'slope' => $slope, 'vwap' => $vw, 'close15' => $close, 'why' => $dir === 0 ? 'M15 без напрямку дня' : ''];
    }

    private static function busy(array $st, string $pair): bool
    {
        foreach ($st['open'] as $o) if ($o['pair'] === $pair) return true;
        foreach ($st['pending'] as $o) if ($o['pair'] === $pair) return true;
        return false;
    }

    // ------------------------------------------------------------------ main setup

    private static function mainSignals(array &$st, string $pair, int $t, bool $dry): void
    {
        $end = $t + 300;
        $c5 = self::cachedSeries($st, $pair, 'm5');
        $m5 = $c5['bars'];
        $i = $c5['idx'][$t] ?? -1;
        $n = $i + 1;
        $base = ['bar' => gmdate('c', $t)];
        if ($n < 300 || $i < 0) { $st['status'][$pair]['main'] = $base + ['status' => 'очікування', 'reason' => $n < 300 ? 'мало історії M5' : 'немає свічки M5']; return; }
        $closes = array_column($m5, 4);
        $ema = $c5['ema20'];
        $adx = $c5['adx'];
        $atr = $c5['atr'];
        $ctx = self::context($st, $pair, $m5, $i, $end);
        $sess = self::mainSession($end);
        $ind = ['close' => $closes[$i], 'ema20' => $ema[$i], 'adx' => $adx[$i], 'atr' => $atr[$i], 'ema50_m15' => $ctx['ema50'] ?? null, 'vwap' => $ctx['vwap'] ?? null,
            'context' => $ctx['dir'], 'session' => $sess];
        if (!is_array($st['setups'][$pair] ?? null)) $st['setups'][$pair] = [];
        $su = &$st['setups'][$pair];
        $su += ['trend' => 0, 'pullbacks' => 0, 'in_pull' => false, 'imp_ext' => null, 'imp_start' => null, 'traded_pull' => 0];

        // impulse / pullback tracking runs always (also outside sessions) so the count is right when the session opens
        $dir = (int)$ctx['dir'];
        $a = $adx[$i];
        if ($dir === 0 || $a === null) { $su['trend'] = 0; $su['pullbacks'] = 0; $su['in_pull'] = false; }
        else {
            if ($su['trend'] !== $dir) { $su['trend'] = $dir; $su['pullbacks'] = 0; $su['in_pull'] = false; $su['imp_ext'] = $dir === 1 ? $m5[$i][2] : $m5[$i][3]; $su['trend_t'] = $m5[$i][0]; }
            $touch = $dir === 1 ? $m5[$i][3] <= $ema[$i] : $m5[$i][2] >= $ema[$i];
            if ($touch && !$su['in_pull']) { $su['pullbacks']++; $su['in_pull'] = true; $su['pull_ext'] = $dir === 1 ? $m5[$i][3] : $m5[$i][2]; }
            elseif ($touch) { $su['pull_ext'] = $dir === 1 ? min($su['pull_ext'], $m5[$i][3]) : max($su['pull_ext'], $m5[$i][2]); }
            elseif ($su['in_pull']) {
                // pullback ends when a candle closes beyond EMA20 in trend direction and beyond the previous candle extreme
                $away = $dir === 1 ? ($closes[$i] > $ema[$i] && $closes[$i] > $m5[$i - 1][2]) : ($closes[$i] < $ema[$i] && $closes[$i] < $m5[$i - 1][3]);
                if ($away) $su['in_pull'] = false;
            }
            if (!$su['in_pull']) $su['imp_ext'] = $dir === 1 ? max((float)$su['imp_ext'], $m5[$i][2]) : min((float)$su['imp_ext'], $m5[$i][3]);
        }
        $ind['pullbacks'] = $su['pullbacks'];

        if (self::busy($st, $pair)) { $st['status'][$pair]['main'] = $base + ['status' => 'в угоді', 'reason' => 'угода або ордер по парі'] + $ind; unset($su); return; }
        if ($dry) { $st['status'][$pair]['main'] = $base + ['status' => 'очікування', 'reason' => 'стратегію щойно запущено; оцінка з наступної свічки M5'] + $ind; unset($su); return; }

        // second entry
        $second = $su['second'] ?? null;
        if ($second && $end > $second['until']) { unset($su['second']); $second = null; }

        $skipWhy = null;
        if ($cb = self::commonBlock($end)) $skipWhy = $cb;
        elseif ($sess === null) $skipWhy = 'поза сесіями 10:15–12:00 та 15:00–18:00';
        if ($skipWhy) { $st['status'][$pair]['main'] = $base + ['status' => 'очікування', 'reason' => $skipWhy] + $ind; unset($su); return; }
        if ($dir === 0) { $st['status'][$pair]['main'] = $base + ['status' => 'немає сигналу', 'reason' => 'M15: немає напрямку дня (ціна й EMA 50 / VWAP не узгоджені)'] + $ind; unset($su); return; }
        if ($a === null || $a <= (float)self::p('adx_min')) { $st['status'][$pair]['main'] = $base + ['status' => 'немає сигналу', 'reason' => sprintf('ADX(14) M5 %s ≤ %s (немає імпульсу)', $a === null ? '—' : number_format($a, 1), number_format((float)self::p('adx_min'), 0))] + $ind; unset($su); return; }

        $attempt = 1;
        if ($second && (int)$second['dir'] === $dir) $attempt = 2;
        elseif ($su['pullbacks'] !== 1) {
            $why = $su['pullbacks'] === 0 ? 'імпульс ще без відкату до EMA 20' : sprintf('відкат №%d, а торгується лише перший', $su['pullbacks']);
            if ($su['pullbacks'] >= 3 && $a > self::ADX_OVERHEAT) $why .= sprintf(' (ADX %.1f перегрітий)', $a);
            $st['status'][$pair]['main'] = $base + ['status' => 'немає сигналу', 'reason' => $why] + $ind; unset($su); return;
        } elseif (!$su['in_pull']) { $st['status'][$pair]['main'] = $base + ['status' => 'немає сигналу', 'reason' => 'перший відкат уже завершився'] + $ind; unset($su); return; }
        elseif ((int)$su['traded_pull'] === (int)$su['imp_start'] + 1000000 * $su['pullbacks'] || !empty($su['used_first']) && $su['used_first'] === $su['trend_id']) {
            // handled below via used marker
        }
        if ($attempt === 1 && ($su['first_done_key'] ?? null) === self::pullKey($su)) { $st['status'][$pair]['main'] = $base + ['status' => 'немає сигналу', 'reason' => 'перший відкат уже використано'] + $ind; unset($su); return; }

        // trigger candle
        [$op, $h, $l, $c] = array_slice($m5[$i], 1);
        $rng = $h - $l;
        $trig = null;
        if ($rng > 0) {
            if ($dir === 1) {
                if ($c > $op && ($h - $c) <= 0.25 * $rng) $trig = 'бичача свічка біля максимуму';
                elseif (($op - $l >= 0 && (min($op, $c) - $l) >= 0.6 * $rng) && (max($op, $c) - min($op, $c)) <= 0.35 * $rng) $trig = 'пін-бар з хвостом вниз';
            } else {
                if ($c < $op && ($c - $l) <= 0.25 * $rng) $trig = 'ведмежа свічка біля мінімуму';
                elseif ((max($op, $c) <= $h && ($h - max($op, $c)) >= 0.6 * $rng) && (max($op, $c) - min($op, $c)) <= 0.35 * $rng) $trig = 'пін-бар з хвостом вгору';
            }
        }
        $zone = $dir === 1 ? ($l <= $ema[$i] || ($ctx['vwap'] !== null && $l <= $ctx['vwap'] && $l <= $ema[$i] + 0.5 * (float)$atr[$i]))
                           : ($h >= $ema[$i] || ($ctx['vwap'] !== null && $h >= $ctx['vwap'] && $h >= $ema[$i] - 0.5 * (float)$atr[$i]));
        if (!$trig || !$zone) { $st['status'][$pair]['main'] = $base + ['status' => 'відкат', 'reason' => $trig ? 'тригерна свічка не в зоні EMA 20 / VWAP' : 'чекаємо тригерну свічку в зоні EMA 20'] + $ind; unset($su); return; }

        $dt = $dir === 1 ? 'купівля' : 'продаж';
        $skip = null;
        // chaos filter
        $med = self::atrMedian20d($m5, $atr, $i);
        if ($atr[$i] !== null && $med !== null && $atr[$i] > self::CHAOS_MULT * $med) $skip = sprintf('хаос: ATR M5 %.5f > 2 × медіана 20 днів %.5f', $atr[$i], $med);
        elseif (!ForexStrat2V1::newsUsable($st['news'], $end) && !ForexStrat2V1::newsUsable($st['news'], time())) $skip = 'календар новин недоступний';
        elseif ($nb = self::newsBlock($st['news'], $pair, $end)) $skip = 'червоні новини: ' . $nb['ccy'] . ' ' . $nb['title'];
        elseif ($lim = self::limitBlock($st, $end)) $skip = $lim;
        elseif (class_exists('ForexLearnV1') && ForexLearnV1::blocked(ForexLearnV1::stateDir(), 'scalp', $pair, $end)) $skip = 'блок «пара + години» вимкнено навчанням';

        $pip = self::pip($pair);
        $off = (float)self::p('stop_offset') * $pip;
        $stopPrice = $dir === 1 ? $h + $off : $l - $off;
        $pullExt = $attempt === 2 ? (float)$second['pull_ext'] : (float)$su['pull_ext'];
        $sl = $dir === 1 ? $pullExt - $pip * 0.0 : $pullExt + $pip * 0.0;
        $impExt = $attempt === 2 ? (float)$second['impulse_ext'] : (float)$su['imp_ext'];
        $avgImp = self::avgImpulseRange($m5, $i, $dir);
        // take profit: previous impulse extreme if it is beyond entry, else half the average impulse candle
        $tp = $impExt;
        if ($dir * ($tp - $stopPrice) < 5 * $pip) $tp = $stopPrice + $dir * 0.5 * $avgImp;
        if (!$skip && $dir * ($stopPrice - $sl) <= 0) $skip = 'стоп не за ціною входу';
        if (!$skip && $dir * ($tp - $stopPrice) <= 0) $skip = 'ціль не в бік угоди';
        if ($skip) {
            $st['status'][$pair]['main'] = $base + ['status' => 'пропуск', 'reason' => $dt . ' (' . $trig . '): ' . $skip] + $ind;
            self::event($st, 'skip', sprintf('%s: сигнал на %s (%s), пропуск — %s', $pair, $dt, $trig, $skip), $end);
            unset($su); return;
        }
        $st['trade_seq']++;
        $st['pending'][] = ['id' => $st['trade_seq'], 'pair' => $pair, 'dir' => $dir, 'setup' => 'main', 'attempt' => $attempt, 'pattern' => $trig, 'session' => $sess,
            'stop_price' => $stopPrice, 'active_from' => $end, 'expires_at' => $end + self::PENDING_BARS * 300, 'sl' => $sl, 'tp' => $tp,
            'pull_ext' => $pullExt, 'impulse_ext' => $impExt, 'avg_imp' => $avgImp, 'adx' => $a, 'lots' => self::LOT, 'units' => self::UNITS,
            'sl_pips' => round(abs($stopPrice - $sl) / $pip, 1), 'tp_pips' => round(abs($tp - $stopPrice) / $pip, 1), 'signal_bar' => gmdate('c', $t)];
        if ($attempt === 1) $su['first_done_key'] = self::pullKey($su); else unset($su['second']);
        $st['status'][$pair]['main'] = $base + ['status' => 'ордер', 'reason' => sprintf('%s (%s): %s-stop %.5f, діє %d свічки', $dt, $trig, $dir === 1 ? 'buy' : 'sell', $stopPrice, self::PENDING_BARS)] + $ind;
        self::event($st, 'signal', sprintf('%s: %s (%s, спроба %d), відкладений стоп-ордер %.5f на %d свічки M5, SL %.5f, TP %.5f', $pair, $dt, $trig, $attempt, $stopPrice, self::PENDING_BARS, $sl, $tp), $end);
        unset($su);
    }

    private static function pullKey(array $su): string { return (string)$su['trend'] . ':' . (string)($su['trend_t'] ?? '') . ':' . (string)$su['pullbacks']; }

    private static function hasOpen(array $st, string $pair): bool
    {
        foreach ($st['open'] as $o) if ($o['pair'] === $pair) return true;
        return false;
    }

    private static function atrMedian20d(array $m5, array $atr, int $i): ?float
    {
        $from = $m5[$i][0] - 20 * 86400;
        $ck = 'med' . count($m5) . ':' . $m5[count($m5) - 1][0] . ':' . $i;
        if (array_key_exists($ck, self::$M)) return self::$M[$ck];
        $vals = [];
        for ($j = $i; $j >= 0 && $m5[$j][0] >= $from; $j--) if ($atr[$j] !== null) $vals[] = $atr[$j];
        $r = count($vals) > 500 ? self::median($vals) : null;
        if (count(self::$M) > 200) self::$M = [];
        self::$M[$ck] = $r;
        return $r;
    }

    /** Average range of impulse candles: the last up to 6 candles before the current one moving in trend direction. */
    private static function avgImpulseRange(array $m5, int $i, int $dir): float
    {
        $s = 0.0; $n = 0;
        for ($j = $i - 1; $j >= max(0, $i - 12) && $n < 6; $j--) {
            $s += $m5[$j][2] - $m5[$j][3]; $n++;
        }
        return $n ? $s / $n : ($m5[$i][2] - $m5[$i][3]);
    }

    // ------------------------------------------------------------------ asian backup

    private static function asiaSignals(array &$st, string $pair, int $t, bool $dry): void
    {
        $end = $t + 300;
        $key = $pair . ':asia';
        $c5 = self::cachedSeries($st, $pair, 'm5');
        $m5 = $c5['bars'];
        $i = $c5['idx'][$t] ?? -1;
        $n = $i + 1;
        $base = ['bar' => gmdate('c', $t)];
        if ($n < 300 || $i < 0) { $st['status'][$pair]['asia'] = $base + ['status' => 'очікування', 'reason' => 'мало історії M5']; return; }
        $closes = array_column($m5, 4);
        $atr = $c5['atr'];
        $rsi = $c5['rsi'];
        $bb = self::bb($closes, $i); $bbp = self::bb($closes, $i - 1);
        // last completed M15 ADX
        $c15 = self::cachedSeries($st, $pair, 'm15');
        $k15 = self::lastIdx($c15, $end - 900);
        $adx15 = $k15 >= 0 ? ($c15['adx'][$k15] ?? null) : null;
        // last completed clock hour range
        $hEnd = intdiv($end, 3600) * 3600; $hStart = $hEnd - 3600;
        $hh = null; $ll = null;
        for ($j = $i; $j >= 0 && $m5[$j][0] >= $hStart; $j--) if ($m5[$j][0] < $hEnd) { $hh = $hh === null ? $m5[$j][2] : max($hh, $m5[$j][2]); $ll = $ll === null ? $m5[$j][3] : min($ll, $m5[$j][3]); }
        $pip = self::pip($pair);
        $hr = ($hh !== null) ? ($hh - $ll) / $pip : null;
        // Asian session range so far (02:00 Kyiv)
        $day = ForexBasketV1::kyiv($end - 1)->format('Y-m-d');
        $aStart = (new DateTimeImmutable($day . ' 02:00', new DateTimeZone('Europe/Kyiv')))->getTimestamp();
        if (!is_array($st['setups'][$key] ?? null)) $st['setups'][$key] = [];
        $su = &$st['setups'][$key];
        if (($su['day'] ?? null) !== $day) $su = ['day' => $day, 'hi' => null, 'lo' => null, 'broken' => false];
        $prevHi = $su['hi']; $prevLo = $su['lo'];
        if ($m5[$i][0] >= $aStart) {
            if (!$su['broken'] && $prevHi !== null && $atr[$i] !== null && ($closes[$i] > $prevHi + self::ASIA_BREAK_ATR * $atr[$i] || $closes[$i] < $prevLo - self::ASIA_BREAK_ATR * $atr[$i])) {
                $su['broken'] = true;
                self::event($st, 'regime', sprintf('%s: свічка закрилась за межами азійського діапазону більш ніж на 0.25×ATR — фейди припинено до кінця сесії', $pair), $end);
            }
            $su['hi'] = $prevHi === null ? $m5[$i][2] : max($prevHi, $m5[$i][2]);
            $su['lo'] = $prevLo === null ? $m5[$i][3] : min($prevLo, $m5[$i][3]);
        }
        $ind = ['close' => $closes[$i], 'bb_mid' => $bb[0] ?? null, 'bb_up' => $bb[1] ?? null, 'bb_low' => $bb[2] ?? null, 'rsi' => $rsi[$i], 'adx_m15' => $adx15, 'hour_range' => $hr, 'atr' => $atr[$i], 'range_broken' => $su['broken']];
        unset($su);
        if ($dry) { $st['status'][$pair]['asia'] = $base + ['status' => 'очікування', 'reason' => 'стратегію щойно запущено; оцінка з наступної свічки M5'] + $ind; return; }
        if (self::busy($st, $pair)) { $st['status'][$pair]['asia'] = $base + ['status' => 'в угоді', 'reason' => 'угода або ордер по парі'] + $ind; return; }
        $skipWhy = self::commonBlock($end);
        if (!$skipWhy && !self::asiaSession($end)) $skipWhy = 'поза азійською сесією 02:00–09:00';
        if ($skipWhy) { $st['status'][$pair]['asia'] = $base + ['status' => 'очікування', 'reason' => $skipWhy] + $ind; return; }
        if ($st['setups'][$key]['broken']) { $st['status'][$pair]['asia'] = $base + ['status' => 'пропуск', 'reason' => 'прорив азійського діапазону — фейди вимкнено'] + $ind; return; }
        if ($adx15 === null || $adx15 >= self::ASIA_ADX_MAX) { $st['status'][$pair]['asia'] = $base + ['status' => 'немає сигналу', 'reason' => sprintf('ADX(14) M15 %s ≥ 20', $adx15 === null ? '—' : number_format($adx15, 1))] + $ind; return; }
        if ($hr === null || $hr >= (float)self::p('range_max')) { $st['status'][$pair]['asia'] = $base + ['status' => 'немає сигналу', 'reason' => sprintf('годинний діапазон %s п. ≥ %s', $hr === null ? '—' : number_format($hr, 1), number_format((float)self::p('range_max'), 0))] + $ind; return; }
        if (!$bb || !$bbp) return;
        [$op, $h, $l, $c] = array_slice($m5[$i], 1);
        [$po, $ph, $pl, $pc] = array_slice($m5[$i - 1], 1);
        $dir = 0; $ext = null;
        // fade upper band: previous or current candle pierced upper band with RSI > 70, current closes back inside and bearish
        if (($ph > $bbp[1] || $h > $bb[1]) && max((float)$rsi[$i], (float)$rsi[$i - 1]) > 70 && $c < $bb[1] && $c < $op) { $dir = -1; $ext = max($h, $ph); }
        elseif (($pl < $bbp[2] || $l < $bb[2]) && min((float)$rsi[$i], (float)$rsi[$i - 1]) < 30 && $c > $bb[2] && $c > $op) { $dir = 1; $ext = min($l, $pl); }
        if ($dir === 0) { $st['status'][$pair]['asia'] = $base + ['status' => 'немає сигналу', 'reason' => 'немає розвороту від зовнішньої смуги'] + $ind; return; }
        $dt = $dir === 1 ? 'купівля' : 'продаж';
        $skip = null;
        if (!ForexStrat2V1::newsUsable($st['news'], $end) && !ForexStrat2V1::newsUsable($st['news'], time())) $skip = 'календар новин недоступний';
        elseif ($nb = self::newsBlock($st['news'], $pair, $end)) $skip = 'червоні новини: ' . $nb['ccy'] . ' ' . $nb['title'];
        elseif ($lim = self::limitBlock($st, $end)) $skip = $lim;
        elseif (class_exists('ForexLearnV1') && ForexLearnV1::blocked(ForexLearnV1::stateDir(), 'scalp_asia', $pair, $end)) $skip = 'блок «пара + години» вимкнено навчанням';
        $entry = $c;
        $sl = $dir === 1 ? $ext - (float)self::p('sl_atr') * (float)$atr[$i] : $ext + (float)self::p('sl_atr') * (float)$atr[$i];
        $tp = (float)$bb[0];
        if (!$skip && $dir * ($tp - $entry) <= 0) $skip = 'середня лінія не в бік угоди';
        if ($skip) { $st['status'][$pair]['asia'] = $base + ['status' => 'пропуск', 'reason' => $dt . ': ' . $skip] + $ind; self::event($st, 'skip', sprintf('%s (Азія): сигнал на %s, пропуск — %s', $pair, $dt, $skip), $end); return; }
        $st['trade_seq']++;
        $st['open'][] = ['id' => $st['trade_seq'], 'pair' => $pair, 'dir' => $dir, 'setup' => 'asia', 'attempt' => 1, 'entry' => $entry, 'opened_at' => gmdate('c', $end),
            'sl' => $sl, 'tp' => $tp, 'lots' => self::LOT, 'units' => self::UNITS, 'bars' => 0, 'mfe' => 0.0, 'fill_bar' => $t, 'adx' => $adx15,
            'sl_pips' => round(abs($entry - $sl) / $pip, 1), 'tp_pips' => round(abs($tp - $entry) / $pip, 1)];
        $st['status'][$pair]['asia'] = $base + ['status' => 'в угоді', 'reason' => $dt . ': вхід на закритті свічки розвороту'] + $ind;
        self::event($st, 'open', sprintf('Відкрито %s %s #%d (азійський діапазон) по %.5f, SL %.5f, TP %.5f (середня лінія), 0.01 лота', $pair, $dt, $st['trade_seq'], $entry, $sl, $tp), $end);
    }

    // ------------------------------------------------------------------ replay

    public static function processBar(array $st, int $t, bool $dry = false): array
    {
        self::manageBar($st, $t);
        foreach (self::MAIN_PAIRS as $p) self::mainSignals($st, $p, $t, $dry);
        foreach (self::ASIA_PAIRS as $p) self::asiaSignals($st, $p, $t, $dry);
        return $st;
    }

    public static function replay(array $st, int $now): array
    {
        $bars = [];
        foreach (self::SYMBOLS as $p) foreach (array_keys($st['data'][$p]['m5'] ?? []) as $t) { $t = (int)$t; if ($t % 300 === 0 && $t + 300 <= $now) $bars[$t] = true; }
        $last = $st['last_processed_bar'];
        $todo = [];
        foreach (array_keys($bars) as $t) if ($last === null || $t > (int)$last) $todo[] = $t;
        sort($todo);
        $c0 = count($st['closed']); $o0 = (int)$st['trade_seq'];
        if ($last === null && $todo) {
            // first run: do not trade history; evaluate the latest bar dry for status only
            $t = end($todo);
            $st = self::processBar($st, $t, true);
            $st['started_at'] = gmdate('c', $now);
            $st['last_processed_bar'] = $t;
            self::event($st, 'start', 'Скальпінг запущено; історія до цього моменту не торгується. Святкової паузи немає: нові входи дозволені щодня.', $now);
            $todo = [];
        }
        foreach ($todo as $t) { $st = self::processBar($st, $t); $st['last_processed_bar'] = $t; }
        $st['replay'] = ['at' => gmdate('c', $now), 'bars' => count($todo), 'closed' => count($st['closed']) - $c0, 'opened' => (int)$st['trade_seq'] - $o0];
        return $st;
    }

    private static function loadParams(): void
    {
        self::$P = self::DEFAULTS;
        if (!class_exists('ForexLearnV1')) return;
        $dir = ForexLearnV1::stateDir();
        foreach (['scalp', 'scalp_asia'] as $s) foreach (ForexLearnV1::params($dir, $s) as $k => $v) self::$P[$k] = $v;
    }

    /** One-time switch to RoboForex: replace stored Yahoo candles; trades, balances and markers stay. Null if unavailable. */
    public static function rebuildRobo(array $st, int $now): ?array
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $new = [];
        foreach (self::SYMBOLS as $s) {
            foreach (['m5' => ['M5', 300, self::MAX_M5], 'm15' => ['M15', 900, self::MAX_M15]] as $kind => $spec) {
                $q = ForexRoboV1::series($s, $spec[0], 75 * 86400, $now);
                if ($q === null) return null;
                $new[$s][$kind] = [$q, $spec];
            }
        }
        foreach ($new as $s => $kinds) {
            foreach ($kinds as $kind => [$q, $spec]) {
                $st['data'][$s][$kind] = [];
                foreach ($q['bars'] as $t => $b) if (((int)$t) % $spec[1] === 0) $st['data'][$s][$kind][(string)$t] = array_map('floatval', array_slice($b, 0, 4));
                ksort($st['data'][$s][$kind], SORT_NUMERIC);
                if (count($st['data'][$s][$kind]) > $spec[2]) $st['data'][$s][$kind] = array_slice($st['data'][$s][$kind], -$spec[2], null, true);
                if ($kind === 'm5') { $st['data'][$s]['price'] = $q['price']; $st['data'][$s]['price_time'] = $q['time']; }
            }
        }
        $st['candle_source'] = ForexRoboV1::SOURCE;
        $st['candle_rebuilt_at'] = gmdate('c', $now);
        return $st;
    }

    public static function tick(string $file, string $basketFile, ?int $now = null, string $source = 'page'): array
    {
        $now = $now ?? time();
        $dir = dirname($file);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $lock = fopen($dir . '/.scalp.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            self::loadParams();
            $st = self::loadState($file);
            if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
            $roboForce = false;
            if (!ForexRoboV1::switched($st)) {
                $rb = self::rebuildRobo($st, $now);
                if ($rb === null) return $st;   // keep saved state; retry on the next tick
                $st = $rb;
                $roboForce = true;
            }
            $basket = null;
            if (is_file($basketFile)) { $bj = json_decode((string)@file_get_contents($basketFile), true); if (is_array($bj)) $basket = $bj; }
            if ($basket && !empty($basket['news']['ok']) && !empty($basket['news']['fetched_at'])) {
                $mine = $st['news']['fetched_at'] ?? null;
                if (!$mine || strtotime((string)$basket['news']['fetched_at']) >= strtotime((string)$mine)) $st['news'] = $basket['news'];
            }
            if (!ForexStrat2V1::newsUsable($st['news'], $now)) {
                $lt = $st['news']['last_try'] ?? null;
                if (!$lt || $now - strtotime((string)$lt) >= 1800) {
                    $pn = null;
                    try { $body = ForexBasketV1::httpGet(ForexBasketV1::NEWS_URL, 12); $pn = is_string($body) ? ForexBasketV1::parseNews($body) : null; } catch (Throwable $e) { $pn = null; }
                    $st['news']['last_try'] = gmdate('c', $now);
                    if ($pn !== null) $st['news'] = ['fetched_at' => gmdate('c', $now), 'ok' => true, 'events' => $pn['events'], 'week_end' => $pn['week_end'], 'error' => null];
                }
            }
            $last = $st['quotes']['fetched_at'] ?? null;
            if ($roboForce || !$last || $now - strtotime((string)$last) >= self::MIN_FETCH_GAP) {
                $ok = []; $bad = [];
                foreach (self::SYMBOLS as $s) {
                    $got = false;
                    foreach (['m5' => 'M5', 'm15' => 'M15'] as $kind => $tf) {
                        $q = ForexRoboV1::series($s, $tf, 70 * 86400, $now);
                        if (empty($q['bars'])) continue;
                        $got = true;
                        $step = $kind === 'm5' ? 300 : 900;
                        foreach ($q['bars'] as $t => $b) if (((int)$t) % $step === 0) $st['data'][$s][$kind][(string)$t] = array_map('floatval', array_slice($b, 0, 4));
                        ksort($st['data'][$s][$kind], SORT_NUMERIC);
                        $max = $kind === 'm5' ? self::MAX_M5 : self::MAX_M15;
                        if (count($st['data'][$s][$kind]) > $max) $st['data'][$s][$kind] = array_slice($st['data'][$s][$kind], -$max, null, true);
                        if ($kind === 'm5') { $st['data'][$s]['price'] = $q['price']; $st['data'][$s]['price_time'] = $q['time']; }
                    }
                    if ($got) $ok[] = $s; else $bad[] = $s;
                }
                $st['quotes'] = ['fetched_at' => gmdate('c', $now), 'ok_pairs' => $ok, 'failed_pairs' => $bad];
                $st = self::replay($st, $now);
            }
            $st['last_tick'] = ['at' => gmdate('c', $now), 'source' => $source];
            if ($source === 'cron') $st['last_cron_tick'] = ['at' => gmdate('c', $now)] + ($st['replay'] ?? []);
            self::saveState($file, $st);
            return $st;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /** Learning replay on stored history. */
    public static function simulate(array $s, array $params, string $setup, array $disabled, string $strategy): array
    {
        self::$P = $params + self::DEFAULTS;
        ForexLearnV1::$simBuckets = ['strategy' => $strategy, 'disabled' => $disabled];
        $st = self::emptyState();
        $st['data'] = $s['data'] + $st['data'];
        $st['news'] = $s['news'] ?? $st['news'];
        $bars = [];
        foreach (self::SYMBOLS as $p) foreach (array_keys($st['data'][$p]['m5'] ?? []) as $t) { $t = (int)$t; if ($t % 300 === 0) $bars[$t] = true; }
        $bars = array_keys($bars); sort($bars);
        $start = $bars[min(count($bars) - 1, 6000)] ?? null;   // warm-up for the 20-day ATR median
        $trades = []; $period = null;
        if ($start !== null) {
            $last = $bars[count($bars) - 1];
            for ($t = $start; $t <= $last; $t += 300) {
                $e = $t + 300;
                $d = self::kyivDay($e);
                $st = self::processBar($st, $t);
            }
            foreach ($st['closed'] as $c) if (($c['setup'] ?? '') === $setup) $trades[] = ['bucket' => ForexLearnV1::bucketOf($c['pair'], strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd']];
            $period = gmdate('Y-m-d', $start) . '…' . gmdate('Y-m-d', $last);
        }
        ForexLearnV1::$simBuckets = null;
        return ['trades' => $trades, 'period' => $period];
    }

    // ------------------------------------------------------------------ monitor

    public static function monitorFile(string $file): array
    {
        $s = json_decode((string)@file_get_contents($file), true);
        if (!is_array($s)) return ['ok' => false];
        return self::monitor($s + self::emptyState());
    }

    public static function monitor(array $st): array
    {
        $now = time();
        self::loadParams();
        $open = [];
        foreach ($st['open'] as $o) {
            $px = $st['data'][$o['pair']]['price'] ?? null;
            $o['price'] = $px;
            $o['pnl_usd'] = $px === null ? null : $o['dir'] * self::UNITS * ((float)$px - $o['entry']) * self::quoteUsd($st, $o['pair'], (float)$px) - self::spreadUsd($st, $o['pair'], (float)$px);
            $o['pips_now'] = $px === null ? null : $o['dir'] * ((float)$px - $o['entry']) / self::pip($o['pair']);
            $open[] = $o;
        }
        $rows = [];
        foreach (self::MAIN_PAIRS as $p) $rows[] = ['pair' => $p, 'setup' => 'main', 'price' => $st['data'][$p]['price'] ?? null] + ($st['status'][$p]['main'] ?? ['status' => '—', 'reason' => 'ще не оцінено']);
        $asia = [];
        foreach (self::ASIA_PAIRS as $p) $asia[] = ['pair' => $p, 'setup' => 'asia', 'price' => $st['data'][$p]['price'] ?? null] + ($st['status'][$p]['asia'] ?? ['status' => '—', 'reason' => 'ще не оцінено']);
        $day = self::kyivDay($now);
        $fl = 0.0; foreach ($open as $o) if ($o['pnl_usd'] !== null) $fl += $o['pnl_usd'];
        $tot = function (string $setup) use ($st) {
            $n = 0; $w = 0; $net = 0.0;
            foreach ($st['closed'] as $c) if (($c['setup'] ?? '') === $setup) { $n++; $net += (float)$c['pnl_usd']; if ($c['pnl_usd'] > 0) $w++; }
            return ['trades' => $n, 'wins' => $w, 'net' => $net];
        };
        return ['ok' => true, 'name' => self::NAME, 'balance' => self::DEPOSIT, 'lot' => self::LOT,
            'equity' => self::DEPOSIT + (float)$st['totals']['realized_usd'], 'floating' => $fl, 'totals' => $st['totals'],
            'main_totals' => $tot('main'), 'asia_totals' => $tot('asia'),
            'day_realized' => self::realized($st, static fn($x) => self::kyivDay($x) === $day), 'trades_today' => self::entriesOnDay($st, $day),
            'holiday_pause' => false, 'holiday_to' => null, 'params' => self::$P,
            'open' => $open, 'pending' => $st['pending'], 'closed' => array_slice(array_reverse($st['closed']), 0, 30),
            'main' => $rows, 'asia' => $asia, 'events' => array_slice(array_reverse($st['events']), 0, 20),
            'quotes' => $st['quotes'], 'last_bar' => $st['last_processed_bar'] ? gmdate('c', (int)$st['last_processed_bar']) : null,
            'last_cron_tick' => $st['last_cron_tick'] ?? null, 'started_at' => $st['started_at']];
    }
}
