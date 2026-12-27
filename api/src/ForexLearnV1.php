<?php
declare(strict_types=1);
/**
 * ForexLearnV1 — periodic self-learning for every paper Forex strategy on /admin/forex.php (added 24.12.2026).
 *
 * Runs on the hosting from ForexBasketV1::tick() (called by forecasts/cron.php and /admin/forex_monitor.php), once per Kyiv day
 * per strategy. No separate cron. Paper only.
 *
 * Rules of learning (deterministic):
 *  - A strategy is evaluated on its own closed paper trades plus a replay of the recent history stored on the hosting,
 *    simulated with the strategy's own code and the parameters currently in force.
 *  - Parameters may only move inside the range written in the strategy's own rules, and only to a stricter value
 *    (a filter is never loosened to get more trades). A change is adopted only if the replay net result improves by at
 *    least 0.50 USD, the candidate keeps at least 50% of the trades and at least 10 trades, and the paper trades of the
 *    strategy (if 5 or more) are not worse under the candidate. At most one parameter changes per run.
 *  - Once per calendar month: journal by pair + hour block (Kyiv, 3-hour blocks); the bottom 20% of blocks (at least 5
 *    trades in the block, negative net) are switched off for new entries until the next monthly review. Blocks that are
 *    no longer in the bottom 20% are switched back on.
 *  - Fewer than 20 evaluated trades: the run is logged as "too few trades" and nothing changes.
 *  - Core entry/exit logic is never changed; no new strategy is invented.
 *  - Any failure is logged and swallowed; trading continues with the last valid parameters.
 * State: storage/private/forex/learn.json (parameters in force, disabled blocks, learning log).
 */
final class ForexLearnV1
{
    public const MIN_TRADES = 20;
    public const MIN_IMPROVE_USD = 0.50;
    public const MIN_KEEP_SHARE = 0.5;
    public const MIN_CANDIDATE_TRADES = 10;
    public const BUCKET_MIN_TRADES = 5;
    public const LOG_MAX = 400;

    public const STRATEGIES = [
        'meanrev' => 'Повернення до середнього на кросах',
        's2a' => 'Стратегія №2 · А «Коридор»',
        's2b' => 'Стратегія №2 · Б «Парний арбітраж Z-score»',
        'scalp' => 'Скальпінг · «Трендовий відкат M5»',
        'scalp_asia' => 'Скальпінг · запасна «Азійський діапазон»',
        'sma' => '«Ціна − SMA», фільтр увімкнено',
        'dbb' => 'Double Bollinger, як у коді',
        'asian' => 'Asian Breakout',
    ];

    /**
     * Tunable parameters: only ranges written in the strategy's own rules. stricter = direction that tightens the filter
     * or shortens the holding; learning never moves the other way.
     */
    public const PARAMS = [
        'meanrev' => [],   // written rules give single values only
        's2a' => [
            'adx_max' => ['label' => 'поріг ADX(14) H4 для режиму', 'default' => 25.0, 'values' => [20.0, 21.0, 22.0, 23.0, 24.0, 25.0], 'stricter' => 'lower', 'range' => '20–25'],
            'time_stop' => ['label' => 'часовий стоп, свічок M15', 'default' => 10, 'values' => [8, 9, 10, 11, 12], 'stricter' => 'lower', 'range' => '8–12'],
        ],
        's2b' => [
            'stop_z' => ['label' => 'аварійний стоп |Z|', 'default' => 3.5, 'values' => [3.5, 3.75, 4.0], 'stricter' => 'lower', 'range' => '3,5–4'],
            'time_stop_h' => ['label' => 'часовий стоп, годин', 'default' => 36, 'values' => [24, 30, 36, 42, 48], 'stricter' => 'lower', 'range' => '24–48'],
            'corr_break' => ['label' => 'вихід при |ρ| нижче', 'default' => 0.6, 'values' => [0.5, 0.55, 0.6], 'stricter' => 'higher', 'range' => '0,5–0,6'],
        ],
        'scalp' => [
            'adx_min' => ['label' => 'поріг ADX(14) M5 для імпульсу', 'default' => 25.0, 'values' => [25.0, 26.0, 27.0, 28.0, 29.0, 30.0], 'stricter' => 'higher', 'range' => '25–30'],
            'stop_offset' => ['label' => 'buy/sell-stop за тригерною свічкою, пунктів', 'default' => 1.0, 'values' => [1.0, 2.0], 'stricter' => 'higher', 'range' => '1–2'],
            'time_stop' => ['label' => 'часовий стоп, свічок M5', 'default' => 7, 'values' => [6, 7, 8], 'stricter' => 'lower', 'range' => '6–8'],
            'news_pad_min' => ['label' => 'пауза навколо червоних новин, хв', 'default' => 15, 'values' => [15, 20, 25, 30], 'stricter' => 'higher', 'range' => '15–30'],
            'max_day' => ['label' => 'максимум угод на день (разом із запасною)', 'default' => 6, 'values' => [5, 6, 7, 8], 'stricter' => 'lower', 'range' => '5–8'],
        ],
        'scalp_asia' => [
            'range_max' => ['label' => 'максимальний годинний діапазон, пунктів', 'default' => 15.0, 'values' => [12.0, 13.0, 14.0, 15.0, 16.0, 17.0, 18.0], 'stricter' => 'lower', 'range' => '12–18'],
            'sl_atr' => ['label' => 'стоп за екстремум, ×ATR', 'default' => 1.25, 'values' => [1.0, 1.25, 1.5], 'stricter' => 'lower', 'range' => '1–1,5'],
        ],
        'sma' => [],   // EA SMA2 gives single values: PeriodM 10, PeriodN 170, LvlOpen 7, LvlClose 40, Filter on
        'dbb' => [],   // DBB.mq5 gives single values: BB 20, 2σ and 1σ, ATR 14, padding 2
        'asian' => [], // Asian Breakout gives single values: box 23:00–03:00, SMA 50, offset 10 points, TP 1.3R, exit 13:00
    ];

    private static ?array $cache = null;
    private static ?string $cacheFile = null;

    public static function file(string $dir): string { return rtrim($dir, '/') . '/learn.json'; }

    public static function emptyState(): array
    {
        $s = [];
        foreach (self::STRATEGIES as $k => $n) $s[$k] = ['params' => [], 'disabled' => [], 'last_day' => null, 'last_run' => null, 'last_month' => null, 'runs' => 0];
        return ['version' => 1, 'created_at' => gmdate('c'), 'strategies' => $s, 'log' => []];
    }

    public static function load(string $file): array
    {
        if (self::$cache !== null && self::$cacheFile === $file) return self::$cache;
        $j = null;
        if (is_file($file)) $j = json_decode((string)@file_get_contents($file), true);
        $e = self::emptyState();
        if (!is_array($j)) $j = $e;
        $j += $e;
        foreach ($e['strategies'] as $k => $v) $j['strategies'][$k] = ($j['strategies'][$k] ?? []) + $v;
        self::$cache = $j; self::$cacheFile = $file;
        return $j;
    }

    public static function resetCache(): void { self::$cache = null; self::$cacheFile = null; }

    private static function save(string $file, array $st): void
    {
        if (count($st['log']) > self::LOG_MAX) $st['log'] = array_slice($st['log'], -self::LOG_MAX);
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        rename($tmp, $file);
        self::$cache = $st; self::$cacheFile = $file;
    }

    /** Parameter in force for a strategy (validated against the written range), else the default. Never throws. */
    public static function param(string $dir, string $strategy, string $name)
    {
        $def = self::PARAMS[$strategy][$name]['default'] ?? null;
        try {
            $st = self::load(self::file($dir));
            $v = $st['strategies'][$strategy]['params'][$name] ?? null;
            if ($v === null) return $def;
            foreach (self::PARAMS[$strategy][$name]['values'] as $ok) if (abs((float)$ok - (float)$v) < 1e-9) return is_int($def) ? (int)$v : (float)$v;
            return $def;
        } catch (Throwable $e) {
            return $def;
        }
    }

    /** All parameters in force for a strategy. */
    public static function params(string $dir, string $strategy): array
    {
        $out = [];
        foreach (self::PARAMS[$strategy] ?? [] as $n => $d) $out[$n] = self::param($dir, $strategy, $n);
        return $out;
    }

    /** Kyiv 3-hour block label of a timestamp, e.g. "09-12". */
    public static function bucketOf(string $pair, int $ts): string
    {
        $h = (int)ForexBasketV1::kyiv($ts)->format('G');
        $b = intdiv($h, 3) * 3;
        return sprintf('%s %02d-%02d', $pair, $b, $b + 3);
    }

    /** True if learning switched off this pair + hour block. Never throws. */
    public static function bucketDisabled(string $dir, string $strategy, string $pair, int $ts): bool
    {
        try {
            $st = self::load(self::file($dir));
            return in_array(self::bucketOf($pair, $ts), $st['strategies'][$strategy]['disabled'] ?? [], true);
        } catch (Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------ scheduling

    /** Called from ForexBasketV1::tick(). Runs each strategy at most once per Kyiv day. Never throws. */
    public static function maybeRun(string $dir, int $now, string $source = 'cron'): void
    {
        try {
            $file = self::file($dir);
            if ($source !== 'cron') return;   // never inside the page's 30 s monitor request
            $today = ForexBasketV1::kyivDay($now);
            self::resetCache();
            $st = self::load($file);
            $due = [];
            foreach (array_keys(self::STRATEGIES) as $k) if (($st['strategies'][$k]['last_day'] ?? null) !== $today) $due[] = $k;
            if (!$due) return;
            $lock = @fopen($dir . '/.learn.lock', 'c');
            if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return; }
            try {
                self::resetCache();
                $st = self::load($file);
                // one strategy per cron pass, so a pass stays short; the others follow on the next passes
                foreach ($due as $k) {
                    if (($st['strategies'][$k]['last_day'] ?? null) === $today) continue;
                    $st = self::runOne($st, $k, $dir, $now);
                    self::save($file, $st);
                    break;
                }
            } finally {
                if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
            }
        } catch (Throwable $e) {
            error_log('BETS forex learning: ' . get_class($e));
        }
    }

    private static function readJson(string $f): ?array
    {
        if (!is_file($f)) return null;
        $j = json_decode((string)@file_get_contents($f), true);
        return is_array($j) ? $j : null;
    }

    /** One learning run for one strategy. Failures are logged; parameters stay as they were. */
    public static function runOne(array $st, string $k, string $dir, int $now): array
    {
        $today = ForexBasketV1::kyivDay($now);
        $entry = ['at' => gmdate('c', $now), 'day' => $today, 'strategy' => $k, 'name' => self::STRATEGIES[$k]];
        $before = $st['strategies'][$k];
        try {
            $paper = self::paperTrades($k, $dir);
            $cur = self::paramsOf($st, $k);
            $eval = self::replay($k, $dir, $cur, $st['strategies'][$k]['disabled'] ?? []);
            $hist = $eval['trades'];
            $nPaper = count($paper); $nHist = count($hist);
            $entry['evaluated'] = ['paper_closed' => $nPaper, 'history_trades' => $nHist,
                'history_period' => $eval['period'], 'history_net_usd' => round($eval['net'], 2)];
            $entry['params_before'] = $cur;
            $changes = [];
            if ($nPaper + $nHist < self::MIN_TRADES) {
                $entry['result'] = 'too_few';
                $entry['reason'] = sprintf('замало угод для навчання: %d закритих паперових + %d на історії < %d; нічого не змінено', $nPaper, $nHist, self::MIN_TRADES);
            } else {
                // ---- parameter tuning: stricter values only
                $best = null;
                foreach (self::PARAMS[$k] as $name => $d) {
                    foreach ($d['values'] as $v) {
                        $c = $cur[$name];
                        if ($d['stricter'] === 'lower' ? !($v < $c) : !($v > $c)) continue;
                        $cand = $cur; $cand[$name] = is_int($d['default']) ? (int)$v : (float)$v;
                        $r = self::replay($k, $dir, $cand, $st['strategies'][$k]['disabled'] ?? []);
                        $ok = $r['net'] >= $eval['net'] + self::MIN_IMPROVE_USD
                            && count($r['trades']) >= max(self::MIN_CANDIDATE_TRADES, (int)ceil(self::MIN_KEEP_SHARE * $nHist));
                        if ($ok && $nPaper >= 5) {
                            $pp = self::paperUnder($paper, $k, $name, $cand[$name], $c);
                            if ($pp['net'] < $pp['base'] - 1e-9) $ok = false;
                        }
                        if ($ok && ($best === null || $r['net'] > $best['net'])) $best = ['name' => $name, 'value' => $cand[$name], 'net' => $r['net'], 'n' => count($r['trades']), 'from' => $c];
                    }
                }
                if ($best !== null) {
                    $st['strategies'][$k]['params'][$best['name']] = $best['value'];
                    $changes[] = ['param' => $best['name'], 'label' => self::PARAMS[$k][$best['name']]['label'], 'before' => $best['from'], 'after' => $best['value'],
                        'reason' => sprintf('суворіше значення в межах діапазону %s: історія нетто %+.2f → %+.2f USD, угод %d → %d', self::PARAMS[$k][$best['name']]['range'], $eval['net'], $best['net'], $nHist, $best['n'])];
                }
                // ---- monthly bucket review
                $month = substr($today, 0, 7);
                if (($st['strategies'][$k]['last_month'] ?? null) !== $month) {
                    $all = array_merge($hist, $paper);
                    $bk = [];
                    foreach ($all as $t) {
                        $key = $t['bucket'];
                        $bk[$key] = $bk[$key] ?? ['n' => 0, 'net' => 0.0];
                        $bk[$key]['n']++; $bk[$key]['net'] += (float)$t['pnl'];
                    }
                    $elig = array_filter($bk, static fn($x) => $x['n'] >= self::BUCKET_MIN_TRADES);
                    $prev = $st['strategies'][$k]['disabled'] ?? [];
                    $new = [];
                    if (count($elig) >= 3) {
                        uasort($elig, static fn($a, $b) => ($a['net'] / $a['n']) <=> ($b['net'] / $b['n']));
                        $cut = (int)ceil(0.2 * count($elig));
                        $i = 0;
                        foreach ($elig as $key => $x) { if ($i++ >= $cut) break; if ($x['net'] < 0) $new[] = $key; }
                    }
                    sort($new);
                    $st['strategies'][$k]['disabled'] = $new;
                    $st['strategies'][$k]['last_month'] = $month;
                    $off = array_values(array_diff($new, $prev)); $on = array_values(array_diff($prev, $new));
                    $changes[] = ['param' => 'disabled_buckets', 'label' => 'вимкнені блоки «пара + години»', 'before' => $prev, 'after' => $new,
                        'reason' => count($elig) < 3 ? sprintf('місячний перегляд: блоків із ≥ %d угодами лише %d, нічого не вимкнено', self::BUCKET_MIN_TRADES, count($elig))
                            : sprintf('місячний перегляд: нижні 20%% з %d блоків; вимкнено: %s; увімкнено: %s', count($elig), $off ? implode(', ', $off) : '—', $on ? implode(', ', $on) : '—')];
                }
                $entry['result'] = $changes ? 'changed' : 'no_change';
                if (!$changes) $entry['reason'] = self::PARAMS[$k] ? 'жодне суворіше значення в межах діапазонів не покращило результат на історії щонайменше на 0.50 USD; місячний перегляд блоків не сьогодні' : 'у правил стратегії немає параметрів із діапазоном; місячний перегляд блоків не сьогодні';
            }
            $entry['changes'] = $changes;
            $entry['params_after'] = self::paramsOf($st, $k);
            $entry['disabled_after'] = $st['strategies'][$k]['disabled'] ?? [];
        } catch (Throwable $e) {
            $st['strategies'][$k] = $before;
            $entry['result'] = 'error';
            $entry['reason'] = 'помилка навчання (' . get_class($e) . '); параметри не змінено, торгівля триває';
            $entry['changes'] = [];
        }
        $st['strategies'][$k]['last_day'] = $today;
        $st['strategies'][$k]['last_run'] = $entry;
        $st['strategies'][$k]['runs'] = (int)($st['strategies'][$k]['runs'] ?? 0) + 1;
        $st['log'][] = $entry;
        return $st;
    }

    private static function paramsOf(array $st, string $k): array
    {
        $out = [];
        foreach (self::PARAMS[$k] as $n => $d) {
            $v = $st['strategies'][$k]['params'][$n] ?? $d['default'];
            $ok = false;
            foreach ($d['values'] as $x) if (abs((float)$x - (float)$v) < 1e-9) $ok = true;
            $out[$n] = $ok ? (is_int($d['default']) ? (int)$v : (float)$v) : $d['default'];
        }
        return $out;
    }

    /** Paper trades closed by the strategy itself: [bucket, pnl, extra fields]. */
    private static function paperTrades(string $k, string $dir): array
    {
        $out = [];
        if ($k === 'meanrev') {
            $s = self::readJson($dir . '/basket.json');
            foreach (($s['closed'] ?? []) as $c) $out[] = ['bucket' => self::bucketOf($c['pair'], strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd'], 'raw' => $c];
        } elseif ($k === 's2a' || $k === 's2b') {
            $s = self::readJson($dir . '/strat2.json');
            $sub = $k === 's2a' ? 'a' : 'b';
            foreach (($s[$sub]['closed'] ?? []) as $c) {
                $p = $sub === 'a' ? $c['pair'] : $c['sym1'] . '/' . $c['sym2'];
                $out[] = ['bucket' => self::bucketOf($p, strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd'], 'raw' => $c];
            }
        } elseif ($k === 'sma' || $k === 'dbb') {
            $s = self::readJson($dir . '/extra.json');
            foreach (($s[$k]['closed'] ?? []) as $c) $out[] = ['bucket' => self::bucketOf('EURUSD', strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd'], 'raw' => $c];
        } elseif ($k === 'asian') {
            $s = self::readJson($dir . '/asian.json');
            foreach (['XAUUSD', 'GBPUSD'] as $sym) {
                foreach (($s['books'][$sym]['closed'] ?? []) as $c) $out[] = ['bucket' => self::bucketOf($sym, strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd'], 'raw' => $c];
            }
        } else {
            $s = self::readJson($dir . '/scalp.json');
            $want = $k === 'scalp' ? 'main' : 'asia';
            foreach (($s['closed'] ?? []) as $c) if (($c['setup'] ?? 'main') === $want) $out[] = ['bucket' => self::bucketOf($c['pair'], strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd'], 'raw' => $c];
        }
        return $out;
    }

    /** Replay recent stored history with given parameters. Returns trades [bucket, pnl], net, period. */
    private static function replay(string $k, string $dir, array $params, array $disabled): array
    {
        $trades = []; $period = null;
        if ($k === 'meanrev') {
            $s = self::readJson($dir . '/basket.json');
            if (!$s) return ['trades' => [], 'net' => 0.0, 'period' => null];
            $st = ForexBasketV1::emptyState();
            $st['data'] = $s['data']; $st['news'] = $s['news'] ?? $st['news'];
            $bars = [];
            foreach (ForexBasketV1::PAIRS as $p) foreach (array_keys($s['data'][$p]['m15'] ?? []) as $t) $bars[(int)$t] = true;
            $bars = array_keys($bars); sort($bars);
            $warm = min(count($bars) - 1, 300);
            $start = $bars[$warm] ?? null;
            if ($start === null) return ['trades' => [], 'net' => 0.0, 'period' => null];
            $last = $bars[count($bars) - 1];
            for ($t = $start; $t <= $last; $t += 900) {
                if (!isset($s['data']['EURGBP']['m15'][(string)$t]) && !self::anyBar($s, ForexBasketV1::PAIRS, 'm15', $t)) continue;
                ForexLearnV1::$simBuckets = ['strategy' => 'meanrev', 'disabled' => $disabled];
                $st = ForexBasketV1::processBar($st, $t);
            }
            ForexLearnV1::$simBuckets = null;
            foreach ($st['closed'] as $c) $trades[] = ['bucket' => self::bucketOf($c['pair'], strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd']];
            $period = gmdate('Y-m-d', $start) . '…' . gmdate('Y-m-d', $last + 900);
        } elseif ($k === 's2a' || $k === 's2b') {
            $s = self::readJson($dir . '/strat2.json');
            if (!$s) return ['trades' => [], 'net' => 0.0, 'period' => null];
            require_once __DIR__ . '/ForexStrat2V1.php';
            $st = ForexStrat2V1::emptyState();
            $st['data'] = $s['data'] + $st['data']; $st['news'] = $s['news'] ?? $st['news'];
            ForexStrat2V1::$learnOverride = $params;
            ForexLearnV1::$simBuckets = ['strategy' => $k, 'disabled' => $disabled];
            if ($k === 's2a') {
                $bars = [];
                foreach (ForexStrat2V1::A_PAIRS as $p) foreach (array_keys($s['data'][$p]['m15'] ?? []) as $t) $bars[(int)$t] = true;
                $bars = array_keys($bars); sort($bars);
                $start = $bars[min(count($bars) - 1, 200)] ?? null; $last = $bars ? $bars[count($bars) - 1] : null;
                if ($start !== null) {
                    for ($t = $start; $t <= $last; $t += 900) $st = ForexStrat2V1::processA($st, $t);
                    foreach ($st['a']['closed'] as $c) $trades[] = ['bucket' => self::bucketOf($c['pair'], strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd']];
                    $period = gmdate('Y-m-d', $start) . '…' . gmdate('Y-m-d', $last + 900);
                }
            } else {
                $bars = [];
                foreach (['EURUSD', 'AUDUSD'] as $p) foreach (array_keys($s['data'][$p]['h1'] ?? []) as $t) $bars[(int)$t] = true;
                $bars = array_keys($bars); sort($bars);
                // warm-up 120 aligned bars
                $start = $bars[min(count($bars) - 1, 120)] ?? null; $last = $bars ? $bars[count($bars) - 1] : null;
                if ($start !== null) {
                    for ($t = $start; $t <= $last; $t += 3600) $st = ForexStrat2V1::processB($st, $t);
                    foreach ($st['b']['closed'] as $c) $trades[] = ['bucket' => self::bucketOf($c['sym1'] . '/' . $c['sym2'], strtotime($c['opened_at'])), 'pnl' => (float)$c['pnl_usd']];
                    $period = gmdate('Y-m-d', $start) . '…' . gmdate('Y-m-d', $last + 3600);
                }
            }
            ForexStrat2V1::$learnOverride = null;
            ForexLearnV1::$simBuckets = null;
        } elseif ($k === 'sma' || $k === 'dbb') {
            $s = self::readJson($dir . '/extra.json');
            if (!$s) return ['trades' => [], 'net' => 0.0, 'period' => null];
            require_once __DIR__ . '/ForexExtraV1.php';
            $r = ForexExtraV1::simulate($s, $k, $disabled);
            $trades = $r['trades']; $period = $r['period'];
        } elseif ($k === 'asian') {
            $s = self::readJson($dir . '/asian.json');
            if (!$s) return ['trades' => [], 'net' => 0.0, 'period' => null];
            require_once __DIR__ . '/ForexAsianV1.php';
            $r = ForexAsianV1::simulate($s, $disabled);
            $trades = $r['trades']; $period = $r['period'];
        } else {
            $s = self::readJson($dir . '/scalp.json');
            if (!$s) return ['trades' => [], 'net' => 0.0, 'period' => null];
            require_once __DIR__ . '/ForexScalpV1.php';
            $r = ForexScalpV1::simulate($s, $params, $k === 'scalp' ? 'main' : 'asia', $disabled, $k);
            $trades = $r['trades']; $period = $r['period'];
        }
        $net = 0.0; foreach ($trades as $t) $net += $t['pnl'];
        return ['trades' => $trades, 'net' => $net, 'period' => $period];
    }

    private static function anyBar(array $s, array $pairs, string $kind, int $t): bool
    {
        foreach ($pairs as $p) if (isset($s['data'][$p][$kind][(string)$t])) return true;
        return false;
    }

    /**
     * Paper trades re-judged under a stricter candidate, using fields stored at entry.
     * Trades the candidate would not have taken are dropped; exits are unchanged (approximation, reported as such).
     */
    private static function paperUnder(array $paper, string $k, string $name, $cand, $cur): array
    {
        $base = 0.0; $net = 0.0;
        foreach ($paper as $t) {
            $c = $t['raw']; $base += $t['pnl'];
            $keep = true;
            if ($name === 'adx_max' && isset($c['adx_h4'])) $keep = (float)$c['adx_h4'] < (float)$cand;
            elseif ($name === 'adx_min' && isset($c['adx'])) $keep = (float)$c['adx'] > (float)$cand;
            elseif ($name === 'entry_z' && isset($c['entry_z'])) $keep = abs((float)$c['entry_z']) >= (float)$cand;
            elseif ($name === 'time_stop' && isset($c['bars'])) $keep = true;   // exits not re-simulated
            if ($keep) $net += $t['pnl'];
        }
        return ['base' => $base, 'net' => $net];
    }

    /** During a learning replay: ['strategy'=>..., 'disabled'=>[...]]; live trading reads learn.json instead. */
    public static ?array $simBuckets = null;

    /** Bucket check used by strategies: in a learning replay uses the replay's disabled list. */
    public static function blocked(string $dir, string $strategy, string $pair, int $ts): bool
    {
        if (self::$simBuckets !== null) {
            if (self::$simBuckets['strategy'] !== $strategy) return false;
            return in_array(self::bucketOf($pair, $ts), self::$simBuckets['disabled'], true);
        }
        return self::bucketDisabled($dir, $strategy, $pair, $ts);
    }

    public static ?string $dir = null;

    /** Directory of state files, set by ForexBasketV1::tick(). */
    public static function stateDir(): string
    {
        return self::$dir ?? (dirname(__DIR__, 2) . '/storage/private/forex');
    }

    // ------------------------------------------------------------------ page

    public static function monitor(string $dir, int $now): array
    {
        try {
            self::resetCache();
            $st = self::load(self::file($dir));
            $out = ['ok' => true, 'strategies' => []];
            $today = ForexBasketV1::kyivDay($now);
            foreach (self::STRATEGIES as $k => $name) {
                $s = $st['strategies'][$k];
                $lr = $s['last_run'] ?? null;
                $next = ($s['last_day'] ?? null) === $today
                    ? (new DateTimeImmutable($today . ' 00:00', new DateTimeZone('Europe/Kyiv')))->modify('+1 day')->format('c')
                    : gmdate('c', $now);
                $params = self::paramsOf($st, $k);
                $defs = [];
                foreach (self::PARAMS[$k] as $n => $d) $defs[$n] = ['label' => $d['label'], 'default' => $d['default'], 'range' => $d['range']];
                $log = [];
                foreach (array_reverse($st['log']) as $e) if (($e['strategy'] ?? '') === $k) { $log[] = $e; if (count($log) >= 7) break; }
                $out['strategies'][$k] = ['name' => $name, 'last_run' => $lr, 'next_run' => $next, 'runs' => (int)($s['runs'] ?? 0),
                    'params' => $params, 'param_defs' => $defs, 'disabled' => $s['disabled'] ?? [], 'log' => $log];
            }
            return $out;
        } catch (Throwable $e) {
            return ['ok' => false];
        }
    }
}
