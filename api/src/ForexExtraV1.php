<?php
declare(strict_types=1);
/**
 * ForexExtraV1 — two paper strategies added 25.12.2026 on /admin/forex.php:
 *   sma  «Ціна − SMA», EA SMA2, filter ON, author mode: a new 0.01 position on every new H1 bar while the open signal holds.
 *   dbb  Double Bollinger, DBB.mq5 code direction, EURUSD D1, one position, SL/TP = 2 × Wilder ATR(14).
 * Fixed deposit 100 USD and fixed 0.01 lot (1000 units) each. Paper only.
 * Own state: storage/private/forex/extra.json. Quotes: Yahoo Finance EURUSD H1 (730d) and M5 (60d).
 * History before the first run builds the SMA histogram and indicator warm-up, but is not traded.
 */
final class ForexExtraV1
{
    public const VERSION = '1.0';
    public const SMA_ID = 'sma2_price_minus_sma_filter_on';
    public const DBB_ID = 'dbb_code_d1';
    public const SMA_NAME = '«Ціна − SMA», фільтр увімкнено';
    public const DBB_NAME = 'Double Bollinger, як у коді';

    public const DEPOSIT = 100.0;
    public const LOT = 0.01;
    public const UNITS = 1000.0;
    public const SPREAD = 0.00003;          // EURUSD 0.3 pip, same as the historical test
    public const POINT = 0.00001;

    public const PM = 10;
    public const PN = 180;                  // PeriodM + PeriodN = 10 + 170
    public const LVL_OPEN = 7;
    public const LVL_CLOSE = 40;

    public const BB_PERIOD = 20;
    public const ATR_PERIOD = 14;
    public const ATR_PADDING = 2.0;

    public const YAHOO_H1 = 'https://query2.finance.yahoo.com/v8/finance/chart/EURUSD=X?interval=60m&range=730d';
    public const YAHOO_M5 = 'https://query2.finance.yahoo.com/v8/finance/chart/EURUSD=X?interval=5m&range=60d';
    public const MAX_H1 = 20000;
    public const MAX_M5 = 20000;
    public const MIN_FETCH_GAP = 20;
    public const CLOSED_KEEP = 5000;

    public static function emptyState(): array
    {
        return [
            'version' => self::VERSION,
            'created_at' => gmdate('c'),
            'started_at' => null,
            'data' => ['h1' => [], 'm5' => [], 'price' => null, 'price_time' => null],
            'quotes' => ['fetched_at' => null, 'ok' => false, 'error' => null],
            'sma' => [
                'last_bar' => null, 'open' => [], 'closed' => [], 'trade_seq' => 0,
                'balance' => self::DEPOSIT, 'max_concurrent' => 0,
                'signal' => null, 'events' => [], 'totals' => ['trades' => 0, 'wins' => 0, 'losses' => 0, 'realized_usd' => 0.0],
            ],
            'dbb' => [
                'last_day' => null, 'managed_until' => null, 'open' => null, 'closed' => [], 'trade_seq' => 0,
                'balance' => self::DEPOSIT, 'signal' => null, 'events' => [],
                'totals' => ['trades' => 0, 'wins' => 0, 'losses' => 0, 'realized_usd' => 0.0],
            ],
            'last_tick' => null,
            'last_cron_tick' => null,
        ];
    }

    public static function loadState(string $file): array
    {
        $e = self::emptyState();
        if (!is_file($file)) return $e;
        $j = json_decode((string)@file_get_contents($file), true);
        if (!is_array($j)) return $e;
        $j += $e;
        $j['data'] = ($j['data'] ?? []) + $e['data'];
        $j['quotes'] = ($j['quotes'] ?? []) + $e['quotes'];
        $j['sma'] = ($j['sma'] ?? []) + $e['sma'];
        $j['dbb'] = ($j['dbb'] ?? []) + $e['dbb'];
        $j['sma']['totals'] = ($j['sma']['totals'] ?? []) + $e['sma']['totals'];
        $j['dbb']['totals'] = ($j['dbb']['totals'] ?? []) + $e['dbb']['totals'];
        return $j;
    }

    public static function saveState(string $file, array $state): void
    {
        $state['updated_at'] = gmdate('c');
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        rename($tmp, $file);
    }

    private static function event(array &$book, string $type, string $text, int $ts): void
    {
        $book['events'][] = ['at' => gmdate('c', $ts), 'type' => $type, 'text' => $text];
        if (count($book['events']) > 80) $book['events'] = array_slice($book['events'], -80);
    }

    /** numpy-style half-to-even rounding, used for the SMA difference in points. */
    public static function roundEven(float $x): int
    {
        $f = floor($x);
        $d = $x - $f;
        if (abs($d - 0.5) < 1e-7) {
            $fi = (int)$f;
            return ($fi % 2 === 0) ? $fi : $fi + 1;
        }
        return (int)round($x);
    }

    /** @return list<array{t:int,o:float,h:float,l:float,c:float}> */
    public static function bars(array $state, string $kind, int $step, ?int $now = null): array
    {
        $out = [];
        foreach (($state['data'][$kind] ?? []) as $t => $b) {
            $t = (int)$t;
            if ($t % $step !== 0) continue;
            if ($now !== null && $t > $now) continue;
            $out[] = ['t' => $t, 'o' => (float)$b[0], 'h' => (float)$b[1], 'l' => (float)$b[2], 'c' => (float)$b[3]];
        }
        usort($out, static fn($a, $b) => $a['t'] <=> $b['t']);
        return $out;
    }

    private static function blocked(string $strategy, int $ts): bool
    {
        if (!class_exists('ForexLearnV1')) return false;
        try { return ForexLearnV1::blocked(ForexLearnV1::stateDir(), $strategy, 'EURUSD', $ts); }
        catch (Throwable $e) { return false; }
    }

    // ------------------------------------------------------------------ SMA

    /** Difference «price − SMA» in points at bar index $b, using opens of bars b, b-1, … */
    public static function smaDiff(array $opens, int $b): int
    {
        $sum = 0.0;
        for ($j = 0; $j < self::PN; $j++) {
            $coef = $j < self::PM ? (self::PN - self::PM) : -self::PM;
            $sum += $coef * $opens[$b - $j];
        }
        return self::roundEven($sum / self::POINT);
    }

    /**
     * Walk H1 bars in order. Histogram grows with every computable bar, including bars before trading starts.
     * $tradeFrom: first bar timestamp that may open or close paper positions. Null = build histogram only.
     */
    public static function walkSma(array $st, array $h1, ?int $tradeFrom, ?int $tradeUntil, bool $dry): array
    {
        $n = count($h1);
        $opens = [];
        foreach ($h1 as $b) $opens[] = $b['o'];
        $counts = [];
        $vals = [];
        $cnt = 0;
        $last = $st['sma']['last_bar'];
        for ($b = self::PN; $b < $n; $b++) {
            $d = self::smaDiff($opens, $b);
            if (isset($counts[$d])) $counts[$d]++;
            else {
                $counts[$d] = 1;
                $lo = 0; $hi = count($vals);
                while ($lo < $hi) { $mid = intdiv($lo + $hi, 2); if ($vals[$mid] < $d) $lo = $mid + 1; else $hi = $mid; }
                array_splice($vals, $lo, 0, [$d]);
            }
            $cnt++;
            $t = $h1[$b]['t'];
            $sig = self::smaSignal($d, $vals, $counts, $cnt, $opens, $b);
            $st['sma']['signal'] = $sig + ['bar' => gmdate('c', $t), 'diff' => $d, 'samples' => $cnt];
            $isNew = $last === null || $t > (int)$last;
            $canTrade = !$dry && $tradeFrom !== null && $t >= $tradeFrom && ($tradeUntil === null || $t <= $tradeUntil) && $isNew;
            if ($canTrade) {
                self::smaExecute($st, $sig, $opens[$b], $t);
                $st['sma']['last_bar'] = $t;
                $last = $t;
            } elseif ($dry && $isNew && ($tradeUntil === null || $t <= $tradeUntil)) {
                $st['sma']['last_bar'] = $t;
                $last = $t;
            }
        }
        return $st;
    }

    private static function smaSignal(int $d, array $vals, array $counts, int $cnt, array $opens, int $b): array
    {
        $openbuy = 0; $closebuy = 0; $opensell = 0; $closesell = 0;
        $res = 0;
        foreach ($vals as $v) {
            $res += $counts[$v];
            if (100 * $res <= $cnt * self::LVL_OPEN) $openbuy = $v;
            if (100 * $res <= $cnt * self::LVL_CLOSE) $closebuy = $v;
            else break;
        }
        $res = 0;
        for ($i = count($vals) - 1; $i >= 0; $i--) {
            $v = $vals[$i];
            $res += $counts[$v];
            if (100 * $res <= $cnt * self::LVL_OPEN) $opensell = $v;
            if (100 * $res <= $cnt * self::LVL_CLOSE) $closesell = $v;
            else break;
        }
        $buy = 0; $sell = 0;
        if ($d < $openbuy) $buy = 1;
        if ($d > $opensell) $sell = 1;
        if ($d >= $closebuy) $buy = -1;
        if ($d <= $closesell) $sell = -1;
        $filtered = false;
        if ($buy > 0 && $opens[$b] <= $opens[$b - self::PM]) { $buy = 0; $filtered = true; }
        if ($sell > 0 && $opens[$b] >= $opens[$b - self::PM]) { $sell = 0; $filtered = true; }
        return ['buy' => $buy, 'sell' => $sell, 'filtered' => $filtered,
            'openbuy' => $openbuy, 'closebuy' => $closebuy, 'opensell' => $opensell, 'closesell' => $closesell];
    }

    private static function smaExecute(array &$st, array $sig, float $px, int $t): void
    {
        $buy = (int)$sig['buy']; $sell = (int)$sig['sell'];
        if ($buy > 0 && !self::blocked('sma', $t)) self::smaOpen($st, 1, $px, $t);
        if ($sell > 0 && !self::blocked('sma', $t)) self::smaOpen($st, -1, $px, $t);
        if ($buy < 0 || $sell < 0) {
            $typ = $buy < 0 ? 1 : -1;
            self::smaCloseType($st, $typ, $px, $t);
        }
        $n = count($st['sma']['open']);
        if ($n > (int)$st['sma']['max_concurrent']) $st['sma']['max_concurrent'] = $n;
    }

    private static function smaOpen(array &$st, int $dir, float $px, int $t): void
    {
        $st['sma']['trade_seq'] = (int)$st['sma']['trade_seq'] + 1;
        $st['sma']['open'][] = [
            'id' => (int)$st['sma']['trade_seq'], 'dir' => $dir, 'entry' => $px,
            'opened_at' => gmdate('c', $t), 'opened_ts' => $t, 'lot' => self::LOT, 'units' => self::UNITS,
        ];
        self::event($st['sma'], 'open', ($dir === 1 ? 'Купівля' : 'Продаж') . ' 0.01 EURUSD за ' . number_format($px, 5, '.', '') . ' · відкрито позицій: ' . count($st['sma']['open']), $t);
    }

    private static function smaPnl(int $dir, float $entry, float $exit): float
    {
        if ($dir === 1) return ($exit - ($entry + self::SPREAD)) * self::UNITS;
        return ($entry - ($exit + self::SPREAD)) * self::UNITS;
    }

    private static function smaCloseType(array &$st, int $typ, float $px, int $t): void
    {
        $keep = [];
        $closed = 0; $sum = 0.0;
        foreach ($st['sma']['open'] as $p) {
            if ((int)$p['dir'] !== $typ) { $keep[] = $p; continue; }
            $pnl = self::smaPnl($typ, (float)$p['entry'], $px);
            $st['sma']['closed'][] = [
                'id' => $p['id'], 'dir' => $typ, 'entry' => (float)$p['entry'], 'exit' => $px,
                'opened_at' => $p['opened_at'], 'exit_at' => gmdate('c', $t), 'pnl_usd' => $pnl,
                'lot' => self::LOT, 'reason' => $typ === 1 ? 'сигнал закриття купівель' : 'сигнал закриття продажів',
            ];
            $closed++; $sum += $pnl;
            $st['sma']['totals']['trades']++;
            if ($pnl > 0) $st['sma']['totals']['wins']++; else $st['sma']['totals']['losses']++;
            $st['sma']['totals']['realized_usd'] += $pnl;
        }
        $st['sma']['open'] = $keep;
        $st['sma']['balance'] = self::DEPOSIT + (float)$st['sma']['totals']['realized_usd'];
        if (count($st['sma']['closed']) > self::CLOSED_KEEP) $st['sma']['closed'] = array_slice($st['sma']['closed'], -self::CLOSED_KEEP);
        if ($closed) self::event($st['sma'], 'close', 'Закрито ' . $closed . ' ' . ($typ === 1 ? 'купівель' : 'продажів') . ' за ' . number_format($px, 5, '.', '') . ' · нетто ' . number_format($sum, 2, '.', '') . ' USD', $t);
    }

    // ------------------------------------------------------------------ Double Bollinger

    /** NY 17:00 session start (unix) that contains $ts. */
    public static function d1Start(int $ts): int
    {
        $tz = new DateTimeZone('America/New_York');
        $local = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
        $wall = new DateTimeImmutable($local->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
        $shifted = $wall->modify('+7 hours');
        $day = $shifted->format('Y-m-d');
        $startWall = (new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC')))->modify('-7 hours')->format('Y-m-d H:i:s');
        return (new DateTimeImmutable($startWall, $tz))->getTimestamp();
    }

    /** @return list<array{start:int,o:float,h:float,l:float,c:float}> */
    public static function d1FromH1(array $h1): array
    {
        $days = [];
        foreach ($h1 as $b) {
            $k = self::d1Start($b['t']);
            if (!isset($days[$k])) $days[$k] = ['start' => $k, 'o' => $b['o'], 'h' => $b['h'], 'l' => $b['l'], 'c' => $b['c']];
            else {
                $days[$k]['h'] = max($days[$k]['h'], $b['h']);
                $days[$k]['l'] = min($days[$k]['l'], $b['l']);
                $days[$k]['c'] = $b['c'];
            }
        }
        ksort($days, SORT_NUMERIC);
        return array_values($days);
    }

    private static function bands(array $closesPrev, float $price): ?array
    {
        $p = self::BB_PERIOD;
        if (count($closesPrev) < $p - 1) return null;
        $win = array_slice($closesPrev, -($p - 1));
        $win[] = $price;
        $s = 0.0; $s2 = 0.0;
        foreach ($win as $x) { $s += $x; $s2 += $x * $x; }
        $mean = $s / $p;
        $var = max($s2 / $p - $mean * $mean, 0.0);
        $sd = sqrt($var);
        return ['mean' => $mean, 'sd' => $sd, 'u2' => $mean + 2 * $sd, 'l2' => $mean - 2 * $sd, 'u1' => $mean + $sd, 'l1' => $mean - $sd];
    }

    /** Code direction of DBB.mq5. */
    public static function dbbSignal(float $price, array $bands): int
    {
        $u2 = $bands['u2']; $l2 = $bands['l2']; $u1 = $bands['u1']; $l1 = $bands['l1'];
        if ($price > $u2) return 1;
        if ($price < $l2) return -1;
        if ($l2 < $price && $price < $u2 && $price > $u1) return -1;
        if ($l2 < $price && $price < $u2 && $price < $l1) return 1;
        return 0;
    }

    /** Wilder ATR of completed days, index aligned with $d1. */
    private static function wilder(array $d1): array
    {
        $n = count($d1);
        $tr = [];
        for ($i = 0; $i < $n; $i++) {
            if ($i === 0) $tr[$i] = $d1[$i]['h'] - $d1[$i]['l'];
            else {
                $pc = $d1[$i - 1]['c'];
                $tr[$i] = max($d1[$i]['h'], $pc) - min($d1[$i]['l'], $pc);
            }
        }
        $atr = array_fill(0, $n, null);
        $p = self::ATR_PERIOD;
        if ($n >= $p) {
            $sum = 0.0;
            for ($i = 0; $i < $p; $i++) $sum += $tr[$i];
            $atr[$p - 1] = $sum / $p;
            for ($i = $p; $i < $n; $i++) $atr[$i] = ($atr[$i - 1] * ($p - 1) + $tr[$i]) / $p;
        }
        return $atr;
    }

    private static function dbbPad(array $d1, array $atr, int $k, float $price): ?float
    {
        if ($k < 1 || $atr[$k - 1] === null) return null;
        $pc = $d1[$k - 1]['c'];
        $tr = max($price, $pc) - min($price, $pc);
        $a = ($atr[$k - 1] * 13 + $tr) / 14;
        return self::ATR_PADDING * $a;
    }

    /**
     * Evaluate each new D1 open once. $tradeFrom null means mark days without trading.
     * SL/TP are checked on M5 when the bar is inside stored M5, otherwise on H1.
     */
    public static function walkDbb(array $st, array $h1, array $m5, ?int $tradeFrom, int $now, bool $dry): array
    {
        $d1 = self::d1FromH1($h1);
        $atr = self::wilder($d1);
        $last = $st['dbb']['last_day'];
        foreach ($d1 as $k => $day) {
            $start = (int)$day['start'];
            if ($start > $now) continue;
            $isNew = $last === null || $start > (int)$last;
            if (!$isNew) continue;
            if ($dry || $tradeFrom === null || $start < $tradeFrom) {
                $st['dbb']['last_day'] = $start;
                $last = $start;
                self::dbbStatus($st, $d1, $k, (float)$day['o']);
                continue;
            }
            self::dbbManage($st, $h1, $m5, $start);
            if ($st['dbb']['open'] === null) {
                $price = (float)$day['o'];
                $prevCloses = [];
                for ($i = 0; $i < $k; $i++) $prevCloses[] = $d1[$i]['c'];
                $bands = self::bands($prevCloses, $price);
                $dir = 0;
                if ($bands !== null && $k >= 15) $dir = self::dbbSignal($price, $bands);
                $pad = self::dbbPad($d1, $atr, $k, $price);
                $st['dbb']['signal'] = [
                    'day' => gmdate('c', $start), 'price' => $price, 'dir' => $dir,
                    'bands' => $bands, 'pad' => $pad,
                ];
                if ($dir !== 0 && $pad !== null && $pad > 0 && !self::blocked('dbb', $start)) {
                    self::dbbOpen($st, $dir, $price, $start, $pad);
                }
            } else {
                self::dbbStatus($st, $d1, $k, (float)$day['o']);
            }
            $st['dbb']['last_day'] = $start;
            $last = $start;
        }
        if (!$dry) self::dbbManage($st, $h1, $m5, $now + 1);
        return $st;
    }

    private static function dbbStatus(array &$st, array $d1, int $k, float $price): void
    {
        $prev = [];
        for ($i = 0; $i < $k; $i++) $prev[] = $d1[$i]['c'];
        $bands = self::bands($prev, $price);
        $dir = ($bands !== null && $k >= 15) ? self::dbbSignal($price, $bands) : 0;
        $st['dbb']['signal'] = ['day' => gmdate('c', (int)$d1[$k]['start']), 'price' => $price, 'dir' => $dir, 'bands' => $bands, 'pad' => null];
    }

    private static function dbbOpen(array &$st, int $dir, float $entry, int $ts, float $pad): void
    {
        if ($dir === 1) { $sl = $entry - $pad; $tp = $entry + $pad; }
        else { $sl = $entry + self::SPREAD + $pad; $tp = $entry + self::SPREAD - $pad; }
        $st['dbb']['trade_seq'] = (int)$st['dbb']['trade_seq'] + 1;
        $st['dbb']['open'] = [
            'id' => (int)$st['dbb']['trade_seq'], 'dir' => $dir, 'entry' => $entry,
            'sl' => $sl, 'tp' => $tp, 'pad' => $pad, 'opened_at' => gmdate('c', $ts), 'opened_ts' => $ts,
            'lot' => self::LOT, 'units' => self::UNITS,
        ];
        $st['dbb']['managed_until'] = $ts - 1;
        self::event($st['dbb'], 'open', ($dir === 1 ? 'Купівля' : 'Продаж') . ' 0.01 EURUSD за ' . number_format($entry, 5, '.', '') . ' · SL ' . number_format($sl, 5, '.', '') . ' · TP ' . number_format($tp, 5, '.', ''), $ts);
    }

    private static function dbbManage(array &$st, array $h1, array $m5, int $until): void
    {
        $pos = $st['dbb']['open'];
        if (!$pos) return;
        $from = (int)($st['dbb']['managed_until'] ?? ((int)$pos['opened_ts'] - 1));
        $m5from = $m5 ? $m5[0]['t'] : PHP_INT_MAX;
        $bars = [];
        foreach ($h1 as $b) {
            if ($b['t'] <= $from || $b['t'] >= $until) continue;
            if ($b['t'] >= $m5from) continue;
            $bars[] = $b + ['step' => 3600];
        }
        foreach ($m5 as $b) {
            if ($b['t'] <= $from || $b['t'] >= $until) continue;
            if ($b['t'] < (int)$pos['opened_ts']) continue;
            $bars[] = $b + ['step' => 300];
        }
        usort($bars, static fn($a, $b) => $a['t'] <=> $b['t']);
        $dir = (int)$pos['dir'];
        $sl = (float)$pos['sl']; $tp = (float)$pos['tp'];
        foreach ($bars as $b) {
            $hit = self::hit($dir, $b, $sl, $tp);
            $st['dbb']['managed_until'] = $b['t'];
            if ($hit === null) continue;
            self::dbbClose($st, $hit['price'], $b['t'], $hit['reason']);
            return;
        }
    }

    private static function hit(int $dir, array $b, float $sl, float $tp): ?array
    {
        $o = $b['o']; $h = $b['h']; $l = $b['l'];
        if ($dir === 1) {
            $hs = $l <= $sl; $ht = $h >= $tp;
        } else {
            $hs = $h + self::SPREAD >= $sl; $ht = $l + self::SPREAD <= $tp;
        }
        if (!$hs && !$ht) return null;
        if ($hs) {
            if ($dir === 1) $px = $o < $sl ? $o : $sl;
            else $px = ($o + self::SPREAD > $sl) ? $o : $sl - self::SPREAD;
            return ['price' => $px, 'reason' => 'SL'];
        }
        if ($dir === 1) $px = $o > $tp ? $o : $tp;
        else $px = ($o + self::SPREAD < $tp) ? $o : $tp - self::SPREAD;
        return ['price' => $px, 'reason' => 'TP'];
    }

    private static function dbbClose(array &$st, float $px, int $ts, string $reason): void
    {
        $p = $st['dbb']['open'];
        if (!$p) return;
        $pnl = self::smaPnl((int)$p['dir'], (float)$p['entry'], $px);
        $st['dbb']['closed'][] = [
            'id' => $p['id'], 'dir' => (int)$p['dir'], 'entry' => (float)$p['entry'], 'exit' => $px,
            'sl' => $p['sl'], 'tp' => $p['tp'], 'opened_at' => $p['opened_at'], 'exit_at' => gmdate('c', $ts),
            'pnl_usd' => $pnl, 'lot' => self::LOT, 'reason' => $reason,
        ];
        $st['dbb']['totals']['trades']++;
        if ($pnl > 0) $st['dbb']['totals']['wins']++; else $st['dbb']['totals']['losses']++;
        $st['dbb']['totals']['realized_usd'] += $pnl;
        $st['dbb']['balance'] = self::DEPOSIT + (float)$st['dbb']['totals']['realized_usd'];
        $st['dbb']['open'] = null;
        if (count($st['dbb']['closed']) > self::CLOSED_KEEP) $st['dbb']['closed'] = array_slice($st['dbb']['closed'], -self::CLOSED_KEEP);
        self::event($st['dbb'], 'close', 'Закрито ' . $reason . ' за ' . number_format($px, 5, '.', '') . ' · нетто ' . number_format($pnl, 2, '.', '') . ' USD', $ts);
    }

    // ------------------------------------------------------------------ replay / tick

    public static function advance(array $st, int $now, bool $learn = false): array
    {
        $h1 = self::bars($st, 'h1', 3600, $now);
        $m5 = self::bars($st, 'm5', 300, $now + 300);
        if (!$h1) return $st;
        if (!$learn && $st['sma']['last_bar'] === null && $st['dbb']['last_day'] === null) {
            $st = self::walkSma($st, $h1, null, null, true);
            $st = self::walkDbb($st, $h1, $m5, null, $now, true);
            $st['started_at'] = gmdate('c', $now);
            self::event($st['sma'], 'start', '«Ціна − SMA» запущено з фільтром; історія до цього моменту лише наповнює розподіл і не торгується. Режим автора: нова позиція 0.01 на кожному новому барі H1, поки діє сигнал відкриття.', $now);
            self::event($st['dbb'], 'start', 'Double Bollinger (код) запущено; вхід лише на відкритті наступного денного бару. Історія до цього моменту не торгується.', $now);
            return $st;
        }
        $smaFrom = $learn ? 0 : ((int)$st['sma']['last_bar'] + 1);
        $dbbFrom = $learn ? 0 : ((int)$st['dbb']['last_day'] + 1);
        if ($learn) {
            $st['sma']['last_bar'] = null;
            $st['dbb']['last_day'] = null;
            $st['dbb']['open'] = null;
            $st['sma']['open'] = [];
        }
        $st = self::walkSma($st, $h1, $smaFrom, null, false);
        $st = self::walkDbb($st, $h1, $m5, $dbbFrom, $now, false);
        return $st;
    }

    /** One-time switch to RoboForex: replace stored Yahoo EURUSD candles; trades, balances and markers stay. Null if unavailable. */
    public static function rebuildRobo(array $st, int $now): ?array
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $new = [];
        foreach (['h1' => ['H1', 3600, self::MAX_H1, 330 * 86400], 'm5' => ['M5', 300, self::MAX_M5, 90 * 86400]] as $kind => $spec) {
            $q = ForexRoboV1::series('EURUSD', $spec[0], $spec[3], $now);
            if ($q === null) return null;
            $new[$kind] = [$q, $spec];
        }
        foreach ($new as $kind => [$q, $spec]) {
            $st['data'][$kind] = [];
            foreach ($q['bars'] as $t => $b) if (((int)$t) % $spec[1] === 0) $st['data'][$kind][(string)$t] = array_map('floatval', array_slice($b, 0, 4));
            ksort($st['data'][$kind], SORT_NUMERIC);
            if (count($st['data'][$kind]) > $spec[2]) $st['data'][$kind] = array_slice($st['data'][$kind], -$spec[2], null, true);
            if ($kind === 'm5') { $st['data']['price'] = $q['price']; $st['data']['price_time'] = $q['time']; }
        }
        $st['candle_source'] = ForexRoboV1::SOURCE;
        $st['candle_rebuilt_at'] = gmdate('c', $now);
        return $st;
    }

    public static function tick(string $file, ?int $now = null, string $source = 'page'): array
    {
        $now = $now ?? time();
        $dir = dirname($file);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $lock = fopen($dir . '/.extra.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $st = self::loadState($file);
            if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
            $roboForce = false;
            if (!ForexRoboV1::switched($st)) {
                $rb = self::rebuildRobo($st, $now);
                if ($rb === null) return $st;   // keep saved state; retry on the next tick
                $st = $rb;
                $roboForce = true;
            }
            $last = $st['quotes']['fetched_at'] ?? null;
            if ($roboForce || !$last || $now - strtotime((string)$last) >= self::MIN_FETCH_GAP) {
                $ok = false;
                foreach (['h1' => ['H1', 3600, self::MAX_H1, 330 * 86400], 'm5' => ['M5', 300, self::MAX_M5, 90 * 86400]] as $kind => $spec) {
                    $q = ForexRoboV1::series('EURUSD', $spec[0], $spec[3], $now);
                    if (empty($q['bars'])) continue;
                    $ok = true;
                    foreach ($q['bars'] as $t => $b) {
                        $t = (int)$t;
                        if ($t % $spec[1] !== 0) continue;
                        $st['data'][$kind][(string)$t] = array_map('floatval', array_slice($b, 0, 4));
                    }
                    ksort($st['data'][$kind], SORT_NUMERIC);
                    if (count($st['data'][$kind]) > $spec[2]) $st['data'][$kind] = array_slice($st['data'][$kind], -$spec[2], null, true);
                    if ($kind === 'm5' || $st['data']['price'] === null) {
                        $st['data']['price'] = $q['price'];
                        $st['data']['price_time'] = $q['time'];
                    }
                }
                $st['quotes'] = ['fetched_at' => gmdate('c', $now), 'ok' => $ok, 'error' => $ok ? null : 'Немає котирувань EURUSD'];
                if ($ok) $st = self::advance($st, $now, false);
            }
            $st['last_tick'] = ['at' => gmdate('c', $now), 'source' => $source];
            if ($source === 'cron') $st['last_cron_tick'] = ['at' => gmdate('c', $now)];
            self::saveState($file, $st);
            return $st;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /** Learning replay of stored history with the strategy's own rules. */
    public static function simulate(array $s, string $which, array $disabled): array
    {
        $prev = class_exists('ForexLearnV1') ? ForexLearnV1::$simBuckets : null;
        if (class_exists('ForexLearnV1')) ForexLearnV1::$simBuckets = ['strategy' => $which, 'disabled' => $disabled];
        $st = self::emptyState();
        $st['data'] = ($s['data'] ?? []) + $st['data'];
        $now = time();
        $st = self::advance($st, $now, true);
        if (class_exists('ForexLearnV1')) ForexLearnV1::$simBuckets = $prev;
        $book = $which === 'sma' ? $st['sma'] : $st['dbb'];
        $trades = [];
        foreach ($book['closed'] as $c) {
            $trades[] = ['bucket' => class_exists('ForexLearnV1') ? ForexLearnV1::bucketOf('EURUSD', strtotime($c['opened_at'])) : 'EURUSD', 'pnl' => (float)$c['pnl_usd']];
        }
        $h1 = self::bars($st, 'h1', 3600);
        $period = $h1 ? (gmdate('Y-m-d', $h1[0]['t']) . '…' . gmdate('Y-m-d', $h1[count($h1) - 1]['t'])) : null;
        return ['trades' => $trades, 'period' => $period, 'max_concurrent' => (int)($st['sma']['max_concurrent'] ?? 0)];
    }

    public static function monitorFile(string $file): array
    {
        if (!is_file($file)) return ['ok' => false];
        $s = json_decode((string)@file_get_contents($file), true);
        if (!is_array($s)) return ['ok' => false];
        return self::monitor($s + self::emptyState());
    }

    private static function floatingSma(array $st): float
    {
        $px = $st['data']['price'] ?? null;
        if ($px === null) return 0.0;
        $fl = 0.0;
        foreach ($st['sma']['open'] as $p) $fl += self::smaPnl((int)$p['dir'], (float)$p['entry'], (float)$px);
        return $fl;
    }

    private static function floatingDbb(array $st): ?float
    {
        $p = $st['dbb']['open'];
        $px = $st['data']['price'] ?? null;
        if (!$p || $px === null) return null;
        return self::smaPnl((int)$p['dir'], (float)$p['entry'], (float)$px);
    }

    public static function monitor(array $st): array
    {
        $st['data'] = ($st['data'] ?? []) + ['h1' => [], 'm5' => [], 'price' => null, 'price_time' => null];
        $smaOpen = [];
        $px = $st['data']['price'] ?? null;
        foreach ($st['sma']['open'] as $p) {
            $p['price'] = $px;
            $p['pnl_usd'] = $px === null ? null : self::smaPnl((int)$p['dir'], (float)$p['entry'], (float)$px);
            $smaOpen[] = $p;
        }
        $dbbOpen = $st['dbb']['open'];
        if ($dbbOpen) {
            $dbbOpen['price'] = $px;
            $dbbOpen['pnl_usd'] = self::floatingDbb($st);
        }
        $flS = self::floatingSma($st);
        return [
            'ok' => true,
            'price' => $px,
            'quotes' => $st['quotes'] ?? null,
            'started_at' => $st['started_at'] ?? null,
            'last_cron_tick' => $st['last_cron_tick'] ?? null,
            'last_tick' => $st['last_tick'] ?? null,
            'sma' => [
                'name' => self::SMA_NAME, 'balance' => self::DEPOSIT, 'lot' => self::LOT,
                'equity' => self::DEPOSIT + (float)$st['sma']['totals']['realized_usd'],
                'floating' => $flS,
                'open_count' => count($smaOpen),
                'max_concurrent' => (int)$st['sma']['max_concurrent'],
                'filter' => true,
                'mode' => 'author_stack',
                'signal' => $st['sma']['signal'],
                'last_bar' => $st['sma']['last_bar'] ? gmdate('c', (int)$st['sma']['last_bar']) : null,
                'totals' => $st['sma']['totals'],
                'open' => array_slice(array_reverse($smaOpen), 0, 40),
                'closed' => array_slice(array_reverse($st['sma']['closed']), 0, 30),
                'events' => array_slice(array_reverse($st['sma']['events']), 0, 20),
            ],
            'dbb' => [
                'name' => self::DBB_NAME, 'balance' => self::DEPOSIT, 'lot' => self::LOT,
                'equity' => self::DEPOSIT + (float)$st['dbb']['totals']['realized_usd'],
                'floating' => self::floatingDbb($st),
                'signal' => $st['dbb']['signal'],
                'last_day' => $st['dbb']['last_day'] ? gmdate('c', (int)$st['dbb']['last_day']) : null,
                'totals' => $st['dbb']['totals'],
                'open' => $dbbOpen,
                'closed' => array_slice(array_reverse($st['dbb']['closed']), 0, 30),
                'events' => array_slice(array_reverse($st['dbb']['events']), 0, 20),
            ],
        ];
    }
}
