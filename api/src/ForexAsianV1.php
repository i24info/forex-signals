<?php
declare(strict_types=1);
/**
 * ForexAsianV1 — paper strategy «Asian Breakout» (MQL5 article 17239, asian_breakout_ea.mq5), added 25.12.2026.
 * Symbols: XAUUSD and GBPUSD only. Fixed deposit 100 USD and fixed 0.01 lot on each symbol.
 *   XAUUSD: 0.01 lot = 1 oz, 1 USD of price = 1 USD. Spread 0.25 (25 points) + commission 0.07 USD per trade.
 *   GBPUSD: 0.01 lot = 1000 units, 1 pip = 0.10 USD. Spread 0.6 pip.
 *
 * Rules, as in the historical test (freq3/asian.py):
 *   Box on M15 from 23:00 UTC previous day through the bar that opens at 03:00 UTC (that bar closes at 03:15).
 *   From 03:15 UTC, while no order has been placed and time is before 13:00 UTC:
 *     SMA50 of the forming M15 bar = (previous 49 closed M15 closes + current bid) / 50, bid = bar open.
 *     bid > SMA50: buy stop at box high + 10 points, SL at box low − 10 points.
 *     bid < SMA50: sell stop at box low − 10 points, SL at box high + 10 points.
 *     A buy stop must be above the ask, a sell stop below the bid; otherwise placement is retried on a later bar.
 *     10 points = 0.10 on XAUUSD and 0.00010 on GBPUSD.
 *   TP = 1.3 × risk. Trailing off. One order per session per symbol.
 *   At 13:00 UTC open positions are closed and pending orders are cancelled.
 * Paper only. Own state: storage/private/forex/asian.json.
 * Quotes: GBPUSD M15 from Yahoo Finance (same source as the other Forex strategies);
 *         XAUUSD M15 from fx.co (spot gold; Yahoo has no XAUUSD=X).
 * History stored before the first live run is kept for learning replay and is not traded live.
 */
final class ForexAsianV1
{
    public const VERSION = '1.0';
    public const NAME = 'Asian Breakout';
    public const SYMBOLS = ['XAUUSD', 'GBPUSD'];
    public const DEPOSIT = 100.0;
    public const LOT = 0.01;
    public const RR = 1.3;
    public const SMA_N = 50;
    public const OFFSET_POINTS = 10;
    public const MIN_BOX_BARS = 8;
    public const MIN_FETCH_GAP = 20;
    public const MAX_BARS = 8000;
    public const CLOSED_KEEP = 2000;
    public const BACKFILL_PAGES = 16;

    public const SPEC = [
        'XAUUSD' => ['point' => 0.01, 'mult' => 1.0, 'spread' => 0.25, 'comm' => 0.07, 'digits' => 2],
        'GBPUSD' => ['point' => 0.00001, 'mult' => 1000.0, 'spread' => 0.00006, 'comm' => 0.0, 'digits' => 5],
    ];

    public const YAHOO_GBP = 'https://query2.finance.yahoo.com/v8/finance/chart/GBPUSD=X?interval=15m&range=60d';
    public const FXCO = 'https://www.fx.co/ajax/get-quotes-hloc';

    public static function emptyBook(): array
    {
        return [
            'last_bar' => null,
            'session' => null,
            'closed' => [],
            'trade_seq' => 0,
            'balance' => self::DEPOSIT,
            'events' => [],
            'totals' => ['trades' => 0, 'wins' => 0, 'losses' => 0, 'realized_usd' => 0.0],
        ];
    }

    public static function emptyState(): array
    {
        $books = [];
        foreach (self::SYMBOLS as $s) $books[$s] = self::emptyBook();
        return [
            'version' => self::VERSION,
            'created_at' => gmdate('c'),
            'started_at' => null,
            'data' => [
                'XAUUSD' => ['m15' => [], 'price' => null, 'price_time' => null],
                'GBPUSD' => ['m15' => [], 'price' => null, 'price_time' => null],
            ],
            'quotes' => [
                'fetched_at' => null,
                'XAUUSD' => ['ok' => false, 'error' => null, 'source' => 'RoboForex M15'],
                'GBPUSD' => ['ok' => false, 'error' => null, 'source' => 'RoboForex M15'],
            ],
            'books' => $books,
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
        $j['books'] = ($j['books'] ?? []) + $e['books'];
        foreach (self::SYMBOLS as $s) {
            $j['data'][$s] = ($j['data'][$s] ?? []) + $e['data'][$s];
            $j['quotes'][$s] = ($j['quotes'][$s] ?? []) + $e['quotes'][$s];
            $j['books'][$s] = ($j['books'][$s] ?? []) + $e['books'][$s];
            $j['books'][$s]['totals'] = ($j['books'][$s]['totals'] ?? []) + $e['books'][$s]['totals'];
        }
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

    private static function offset(string $sym): float
    {
        return self::OFFSET_POINTS * self::SPEC[$sym]['point'];
    }

    /** Completed M15 bars, oldest first. */
    public static function bars(array $state, string $sym, ?int $now = null): array
    {
        $out = [];
        foreach (($state['data'][$sym]['m15'] ?? []) as $t => $b) {
            $t = (int)$t;
            if ($t % 900 !== 0) continue;
            if ($now !== null && $t + 900 > $now) continue;
            $out[] = ['t' => $t, 'o' => (float)$b[0], 'h' => (float)$b[1], 'l' => (float)$b[2], 'c' => (float)$b[3]];
        }
        usort($out, static fn($a, $b) => $a['t'] <=> $b['t']);
        return $out;
    }

    private static function httpPost(string $url, string $body, int $timeout = 15): ?string
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nX-Requested-With: XMLHttpRequest\r\nUser-Agent: Mozilla/5.0 (BETS paper simulation)\r\n",
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ], 'https' => ['timeout' => $timeout]]);
        $res = @file_get_contents($url, false, $ctx);
        return is_string($res) && $res !== '' ? $res : null;
    }

    private static function parseFxco(?string $json): array
    {
        if ($json === null) return [];
        $j = json_decode($json, true);
        if (!is_array($j) || !$j) return [];
        $k = array_key_first($j);
        $ticks = $j[$k]['ticks'] ?? null;
        if (!is_array($ticks)) return [];
        $bars = [];
        foreach ($ticks as $b) {
            if (!isset($b['Date'], $b['Close']) || !is_numeric($b['Close']) || (float)$b['Close'] <= 0) continue;
            $t = (int)$b['Date'];
            $c = (float)$b['Close'];
            $o = isset($b['Open']) && is_numeric($b['Open']) ? (float)$b['Open'] : $c;
            $h = isset($b['High']) && is_numeric($b['High']) ? (float)$b['High'] : $c;
            $l = isset($b['Low']) && is_numeric($b['Low']) ? (float)$b['Low'] : $c;
            $bars[$t] = [$o, $h, $l, $c];
        }
        ksort($bars, SORT_NUMERIC);
        return $bars;
    }

    private static function storeBars(array &$state, string $sym, array $bars, int $now): void
    {
        foreach ($bars as $t => $b) {
            $t = (int)$t;
            if ($t % 900 !== 0) continue;
            if ($t + 900 > $now) continue; // forming bar
            $state['data'][$sym]['m15'][(string)$t] = [(float)$b[0], (float)$b[1], (float)$b[2], (float)$b[3]];
        }
        ksort($state['data'][$sym]['m15'], SORT_NUMERIC);
        if (count($state['data'][$sym]['m15']) > self::MAX_BARS) {
            $state['data'][$sym]['m15'] = array_slice($state['data'][$sym]['m15'], -self::MAX_BARS, null, true);
        }
    }

    /** XAUUSD M15 from RoboForex since 27.12.2026 (was fx.co). */
    private static function fetchGold(array &$state, int $now, bool $backfill): bool
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $q = ForexRoboV1::series('XAUUSD', 'M15', ($backfill ? 90 : 10) * 86400, $now);
        if ($q === null) return false;
        self::storeBars($state, 'XAUUSD', $q['bars'], $now);
        $state['data']['XAUUSD']['price'] = (float)$q['price'];
        $state['data']['XAUUSD']['price_time'] = (int)$q['time'];
        $state['quotes']['XAUUSD']['source'] = 'RoboForex M15';
        return true;
    }

    /** GBPUSD M15 from RoboForex since 27.12.2026 (was Yahoo Finance). */
    private static function fetchGbp(array &$state, int $now): bool
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $q = ForexRoboV1::series('GBPUSD', 'M15', 70 * 86400, $now);
        if ($q === null) return false;
        self::storeBars($state, 'GBPUSD', $q['bars'], $now);
        $state['data']['GBPUSD']['price'] = $q['price'];
        $state['data']['GBPUSD']['price_time'] = $q['time'];
        $state['quotes']['GBPUSD']['source'] = 'RoboForex M15';
        return true;
    }

    private static function utcParts(int $ts): array
    {
        $d = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('UTC'));
        return [(int)$d->format('G'), (int)$d->format('i'), $d->format('Y-m-d'), (int)$d->format('w')];
    }

    private static function dayStart(string $ymd): int
    {
        return (new DateTimeImmutable($ymd . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
    }

    /** Box of session day D: M15 bars from D-1 23:00 UTC through the bar opening at D 03:00 UTC. */
    private static function box(array $bars, string $day): ?array
    {
        $end = self::dayStart($day) + 3 * 3600;
        $start = $end - 4 * 3600;
        $hi = null; $lo = null; $n = 0;
        foreach ($bars as $b) {
            if ($b['t'] < $start) continue;
            if ($b['t'] > $end) break;
            $n++;
            $hi = $hi === null ? $b['h'] : max($hi, $b['h']);
            $lo = $lo === null ? $b['l'] : min($lo, $b['l']);
        }
        if ($n < self::MIN_BOX_BARS || $hi === null || $lo === null) return null;
        return ['high' => $hi, 'low' => $lo, 'bars' => $n];
    }

    private static function smaAt(array $closesBefore, float $open): ?float
    {
        if (count($closesBefore) < self::SMA_N - 1) return null;
        $prev = array_slice($closesBefore, -(self::SMA_N - 1));
        return (array_sum($prev) + $open) / self::SMA_N;
    }

    private static function blocked(string $sym, int $ts): bool
    {
        if (!class_exists('ForexLearnV1')) return false;
        try {
            return ForexLearnV1::blocked(ForexLearnV1::stateDir(), 'asian', $sym, $ts);
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function closePos(array &$book, string $sym, float $px, int $ts, string $reason): void
    {
        $s = $book['session'];
        if (!$s || empty($s['filled'])) return;
        $spec = self::SPEC[$sym];
        $side = (int)$s['side'];
        $pnl = ($px - (float)$s['pin']) * $spec['mult'] * $side - $spec['comm'];
        $book['trade_seq'] = (int)$book['trade_seq'] + 1;
        $book['closed'][] = [
            'id' => $book['trade_seq'],
            'pair' => $sym,
            'dir' => $side,
            'lot' => self::LOT,
            'entry' => (float)$s['pin'],
            'exit' => $px,
            'sl' => (float)$s['sl'],
            'tp' => (float)$s['tp'],
            'box_high' => (float)$s['box_high'],
            'box_low' => (float)$s['box_low'],
            'pnl_usd' => $pnl,
            'reason' => $reason,
            'opened_at' => gmdate('c', (int)$s['opened_ts']),
            'exit_at' => gmdate('c', $ts),
            'day' => $s['day'],
        ];
        if (count($book['closed']) > self::CLOSED_KEEP) $book['closed'] = array_slice($book['closed'], -self::CLOSED_KEEP);
        $book['totals']['trades'] = (int)$book['totals']['trades'] + 1;
        if ($pnl > 0) $book['totals']['wins'] = (int)$book['totals']['wins'] + 1;
        elseif ($pnl < 0) $book['totals']['losses'] = (int)$book['totals']['losses'] + 1;
        $book['totals']['realized_usd'] = (float)$book['totals']['realized_usd'] + $pnl;
        $book['balance'] = self::DEPOSIT + (float)$book['totals']['realized_usd'];
        self::event($book, 'close', $sym . ' закрито: ' . $reason . ' · нетто ' . number_format($pnl, 2, '.', '') . ' USD', $ts);
        $book['session']['filled'] = false;
        $book['session']['done'] = true;
        $book['session']['pending'] = false;
    }

    private static function finishSession(array &$book, string $sym, array $bar, bool $atOpen): void
    {
        $s = $book['session'];
        if (!$s || !empty($s['done'])) return;
        if (!empty($s['filled'])) {
            $spec = self::SPEC[$sym];
            $side = (int)$s['side'];
            $px = $atOpen ? (float)$bar['o'] : (float)$bar['c'];
            if ($side === -1) $px += $spec['spread'];
            self::closePos($book, $sym, $px, (int)$bar['t'], 'час 13:00 UTC');
            return;
        }
        if (!empty($s['pending'])) {
            self::event($book, 'cancel', $sym . ' відкладений ордер скасовано о 13:00 UTC', (int)$bar['t']);
        }
        $book['session']['pending'] = false;
        $book['session']['done'] = true;
    }

    private static function manageBar(array &$book, string $sym, array $bar, bool $fillBar): void
    {
        $s = $book['session'];
        if (!$s || empty($s['filled']) || !empty($s['done'])) return;
        $spec = self::SPEC[$sym];
        $side = (int)$s['side'];
        $sl = (float)$s['sl'];
        $tp = (float)$s['tp'];
        $o = (float)$bar['o']; $h = (float)$bar['h']; $l = (float)$bar['l'];
        if ($side === 1) {
            if (!$fillBar && $o <= $sl) { self::closePos($book, $sym, $o, (int)$bar['t'], 'SL'); return; }
            if (!$fillBar && $o >= $tp) { self::closePos($book, $sym, $o, (int)$bar['t'], 'TP'); return; }
            if ($l <= $sl) { self::closePos($book, $sym, $sl, (int)$bar['t'], 'SL'); return; }
            if ($h >= $tp) { self::closePos($book, $sym, $tp, (int)$bar['t'], 'TP'); return; }
        } else {
            $ao = $o + $spec['spread']; $ah = $h + $spec['spread']; $al = $l + $spec['spread'];
            if (!$fillBar && $ao >= $sl) { self::closePos($book, $sym, $ao, (int)$bar['t'], 'SL'); return; }
            if (!$fillBar && $ao <= $tp) { self::closePos($book, $sym, $ao, (int)$bar['t'], 'TP'); return; }
            if ($ah >= $sl) { self::closePos($book, $sym, $sl, (int)$bar['t'], 'SL'); return; }
            if ($al <= $tp) { self::closePos($book, $sym, $tp, (int)$bar['t'], 'TP'); return; }
        }
    }

    private static function tryFill(array &$book, string $sym, array $bar): bool
    {
        $s = $book['session'];
        if (!$s || empty($s['pending']) || !empty($s['filled'])) return false;
        $spec = self::SPEC[$sym];
        $side = (int)$s['side'];
        $entry = (float)$s['entry'];
        if ($side === 1) {
            if ((float)$bar['h'] + $spec['spread'] < $entry) return false;
            $pin = max($entry, (float)$bar['o'] + $spec['spread']);
        } else {
            if ((float)$bar['l'] > $entry) return false;
            $pin = min($entry, (float)$bar['o']);
        }
        $book['session']['filled'] = true;
        $book['session']['pending'] = false;
        $book['session']['pin'] = $pin;
        $book['session']['opened_ts'] = (int)$bar['t'];
        self::event($book, 'open', $sym . ' ' . ($side === 1 ? 'купівля' : 'продаж') . ' за ' . number_format($pin, $spec['digits'], '.', ''), (int)$bar['t']);
        return true;
    }

    private static function tryPlace(array &$book, string $sym, array $bar, array $closesBefore): void
    {
        $s = $book['session'];
        if (!$s || !empty($s['placed']) || !empty($s['done']) || empty($s['box_ok'])) return;
        if (self::blocked($sym, (int)$bar['t'])) {
            $book['session']['status'] = 'блок «пара + години» вимкнено навчанням';
            return;
        }
        $ma = self::smaAt($closesBefore, (float)$bar['o']);
        if ($ma === null) return;
        $spec = self::SPEC[$sym];
        $bid = (float)$bar['o'];
        $ask = $bid + $spec['spread'];
        $off = self::offset($sym);
        $side = 0; $entry = 0.0; $sl = 0.0;
        if ($bid > $ma) {
            $entry = (float)$s['box_high'] + $off;
            if ($entry > $ask) { $side = 1; $sl = (float)$s['box_low'] - $off; }
        } elseif ($bid < $ma) {
            $entry = (float)$s['box_low'] - $off;
            if ($entry < $bid) { $side = -1; $sl = (float)$s['box_high'] + $off; }
        }
        $book['session']['sma'] = $ma;
        $book['session']['bid'] = $bid;
        if ($side === 0) {
            $book['session']['status'] = 'ордер ще не виставлено';
            return;
        }
        $risk = abs($entry - $sl);
        $tp = $side === 1 ? $entry + $risk * self::RR : $entry - $risk * self::RR;
        $book['session']['placed'] = true;
        $book['session']['pending'] = true;
        $book['session']['side'] = $side;
        $book['session']['entry'] = $entry;
        $book['session']['sl'] = $sl;
        $book['session']['tp'] = $tp;
        $book['session']['placed_ts'] = (int)$bar['t'];
        $book['session']['status'] = $side === 1 ? 'buy stop' : 'sell stop';
        self::event($book, 'order', $sym . ' ' . ($side === 1 ? 'buy stop' : 'sell stop') . ' ' . number_format($entry, $spec['digits'], '.', '') . ' · SL ' . number_format($sl, $spec['digits'], '.', '') . ' · TP ' . number_format($tp, $spec['digits'], '.', ''), (int)$bar['t']);
    }

    private static function startSession(array &$book, string $sym, string $day, array $bars): void
    {
        $box = self::box($bars, $day);
        $book['session'] = [
            'day' => $day,
            'box_ok' => $box !== null,
            'box_high' => $box['high'] ?? null,
            'box_low' => $box['low'] ?? null,
            'box_bars' => $box['bars'] ?? 0,
            'placed' => false,
            'pending' => false,
            'filled' => false,
            'done' => $box === null,
            'side' => 0,
            'entry' => null,
            'sl' => null,
            'tp' => null,
            'pin' => null,
            'opened_ts' => null,
            'placed_ts' => null,
            'sma' => null,
            'bid' => null,
            'status' => $box === null ? 'немає азійського боксу' : 'бокс побудовано',
        ];
        if ($box === null) self::event($book, 'skip', $sym . ' ' . $day . ': недостатньо барів азійського боксу', self::dayStart($day) + 3 * 3600 + 900);
    }

    /**
     * Advance one symbol over completed M15 bars.
     * $fromTs: process bars with t > fromTs. Null means from the beginning (learning).
     */
    public static function walk(array $book, string $sym, array $bars, ?int $fromTs): array
    {
        $closes = [];
        foreach ($bars as $bar) {
            $t = (int)$bar['t'];
            if ($fromTs !== null && $t <= $fromTs) {
                $closes[] = (float)$bar['c'];
                continue;
            }
            [$hh, $mm, $ymd] = self::utcParts($t);
            $mins = $hh * 60 + $mm;
            $sess = $book['session'];

            // Time exit: first bar at or after 13:00 UTC, before the next box starts at 23:00.
            if ($sess && empty($sess['done']) && ($mins >= 13 * 60 && $mins < 23 * 60) && $ymd === $sess['day']) {
                $exitTs = self::dayStart($sess['day']) + 13 * 3600;
                self::finishSession($book, $sym, $bar, $t < $exitTs + 3600);
                $sess = $book['session'];
            } elseif ($sess && empty($sess['done']) && ($ymd > $sess['day'] || ($ymd === $sess['day'] && $mins >= 23 * 60))) {
                // Missed the 13:00 bar: close on this later bar open.
                self::finishSession($book, $sym, $bar, true);
                $sess = $book['session'];
            }

            // Trading window: from 03:15 UTC (box bar that opened at 03:00 has closed) until 13:00 UTC.
            if ($mins >= 3 * 60 + 15 && $mins < 13 * 60) {
                if (!$sess || ($sess['day'] ?? '') !== $ymd) {
                    self::startSession($book, $sym, $ymd, $bars);
                    $sess = $book['session'];
                }
                if ($sess && empty($sess['done'])) {
                    if (empty($sess['placed'])) self::tryPlace($book, $sym, $bar, $closes);
                    $filledNow = false;
                    if (!empty($book['session']['pending'])) $filledNow = self::tryFill($book, $sym, $bar);
                    if (!empty($book['session']['filled']) && empty($book['session']['done'])) {
                        self::manageBar($book, $sym, $bar, $filledNow);
                    }
                }
            }

            $closes[] = (float)$bar['c'];
            $book['last_bar'] = $t;
        }
        return $book;
    }

    public static function advance(array $st, int $now, bool $learn = false): array
    {
        foreach (self::SYMBOLS as $sym) {
            $bars = self::bars($st, $sym, $now);
            if (!$bars) continue;
            if ($learn) {
                $book = self::emptyBook();
                $st['books'][$sym] = self::walk($book, $sym, $bars, null);
                continue;
            }
            if ($st['started_at'] === null) {
                $st['books'][$sym]['last_bar'] = $bars[count($bars) - 1]['t'];
                continue;
            }
            $from = $st['books'][$sym]['last_bar'];
            if ($from === null) {
                // Symbol had no bars at the first live run: do not trade the stored history.
                $st['books'][$sym]['last_bar'] = $bars[count($bars) - 1]['t'];
                continue;
            }
            $st['books'][$sym] = self::walk($st['books'][$sym], $sym, $bars, (int)$from);
        }
        if (!$learn && $st['started_at'] === null) {
            $st['started_at'] = gmdate('c', $now);
            foreach (self::SYMBOLS as $sym) {
                self::event($st['books'][$sym], 'start', 'Asian Breakout запущено для ' . $sym . '. Історія до цього моменту не торгується. Депозит 100 USD, лот 0.01 фіксовано.', $now);
            }
        }
        return $st;
    }

    /** One-time switch to RoboForex: replace stored M15 candles of both symbols; books, balances and last_bar stay. Null if unavailable. */
    public static function rebuildRobo(array $st, int $now): ?array
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $new = [];
        foreach (self::SYMBOLS as $sym) {
            $q = ForexRoboV1::series($sym, 'M15', 100 * 86400, $now);
            if ($q === null) return null;
            $new[$sym] = $q;
        }
        foreach ($new as $sym => $q) {
            $st['data'][$sym]['m15'] = [];
            self::storeBars($st, $sym, $q['bars'], $now);
            $st['data'][$sym]['price'] = (float)$q['price'];
            $st['data'][$sym]['price_time'] = (int)$q['time'];
            $st['quotes'][$sym]['source'] = 'RoboForex M15';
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
        $lock = fopen($dir . '/.asian.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $st = self::loadState($file);
            if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
            if (!ForexRoboV1::switched($st)) {
                $rb = self::rebuildRobo($st, $now);
                if ($rb === null) return $st;   // keep saved state; retry on the next tick
                $st = $rb;
            }
            $last = $st['quotes']['fetched_at'] ?? null;
            if (!$last || $now - strtotime((string)$last) >= self::MIN_FETCH_GAP) {
                $backfill = count($st['data']['XAUUSD']['m15'] ?? []) < 400;
                $gold = false; $gbp = false;
                try { $gold = self::fetchGold($st, $now, $backfill); } catch (Throwable $e) { $gold = false; }
                try { $gbp = self::fetchGbp($st, $now); } catch (Throwable $e) { $gbp = false; }
                $st['quotes']['fetched_at'] = gmdate('c', $now);
                $st['quotes']['XAUUSD']['ok'] = $gold;
                $st['quotes']['XAUUSD']['error'] = $gold ? null : 'Немає котирувань XAUUSD';
                $st['quotes']['GBPUSD']['ok'] = $gbp;
                $st['quotes']['GBPUSD']['error'] = $gbp ? null : 'Немає котирувань GBPUSD';
                if ($gold || $gbp) $st = self::advance($st, $now, false);
            }
            $st['last_tick'] = ['at' => gmdate('c', $now), 'source' => $source];
            if ($source === 'cron') $st['last_cron_tick'] = ['at' => gmdate('c', $now)];
            self::saveState($file, $st);
            return $st;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    public static function simulate(array $s, array $disabled): array
    {
        $prev = class_exists('ForexLearnV1') ? ForexLearnV1::$simBuckets : null;
        if (class_exists('ForexLearnV1')) ForexLearnV1::$simBuckets = ['strategy' => 'asian', 'disabled' => $disabled];
        $st = self::emptyState();
        $st['data'] = ($s['data'] ?? []) + $st['data'];
        $st = self::advance($st, time(), true);
        if (class_exists('ForexLearnV1')) ForexLearnV1::$simBuckets = $prev;
        $trades = [];
        $from = null; $to = null;
        foreach (self::SYMBOLS as $sym) {
            foreach ($st['books'][$sym]['closed'] as $c) {
                $trades[] = [
                    'bucket' => class_exists('ForexLearnV1') ? ForexLearnV1::bucketOf($sym, strtotime($c['opened_at'])) : $sym,
                    'pnl' => (float)$c['pnl_usd'],
                ];
            }
            $bars = self::bars($st, $sym);
            if ($bars) {
                $a = $bars[0]['t']; $b = $bars[count($bars) - 1]['t'];
                $from = $from === null ? $a : min($from, $a);
                $to = $to === null ? $b : max($to, $b);
            }
        }
        $period = $from !== null ? (gmdate('Y-m-d', $from) . '…' . gmdate('Y-m-d', $to)) : null;
        return ['trades' => $trades, 'period' => $period];
    }

    public static function monitorFile(string $file): array
    {
        if (!is_file($file)) return ['ok' => false];
        $s = json_decode((string)@file_get_contents($file), true);
        if (!is_array($s)) return ['ok' => false];
        return self::monitor(self::loadState($file));
    }

    private static function floating(array $st, string $sym): ?float
    {
        $s = $st['books'][$sym]['session'] ?? null;
        $px = $st['data'][$sym]['price'] ?? null;
        if (!$s || empty($s['filled']) || !empty($s['done']) || $px === null) return null;
        $spec = self::SPEC[$sym];
        $side = (int)$s['side'];
        $exit = $side === 1 ? (float)$px : (float)$px + $spec['spread'];
        return ($exit - (float)$s['pin']) * $spec['mult'] * $side - $spec['comm'];
    }

    public static function monitor(array $st): array
    {
        $symbols = [];
        foreach (self::SYMBOLS as $sym) {
            $b = $st['books'][$sym];
            $sess = $b['session'];
            $open = null;
            if ($sess && !empty($sess['filled']) && empty($sess['done'])) {
                $open = [
                    'id' => (int)$b['trade_seq'] + 1,
                    'pair' => $sym,
                    'dir' => (int)$sess['side'],
                    'entry' => (float)$sess['pin'],
                    'sl' => (float)$sess['sl'],
                    'tp' => (float)$sess['tp'],
                    'price' => $st['data'][$sym]['price'] ?? null,
                    'pnl_usd' => self::floating($st, $sym),
                    'opened_at' => isset($sess['opened_ts']) ? gmdate('c', (int)$sess['opened_ts']) : null,
                ];
            }
            $pending = null;
            if ($sess && !empty($sess['pending']) && empty($sess['filled']) && empty($sess['done'])) {
                $pending = [
                    'pair' => $sym,
                    'dir' => (int)$sess['side'],
                    'entry' => (float)$sess['entry'],
                    'sl' => (float)$sess['sl'],
                    'tp' => (float)$sess['tp'],
                    'placed_at' => isset($sess['placed_ts']) ? gmdate('c', (int)$sess['placed_ts']) : null,
                ];
            }
            $status = 'очікує сесії';
            if ($open) $status = 'в угоді';
            elseif ($pending) $status = $pending['dir'] === 1 ? 'buy stop' : 'sell stop';
            elseif ($sess) $status = (string)($sess['status'] ?? 'очікує');
            $symbols[] = [
                'pair' => $sym,
                'price' => $st['data'][$sym]['price'] ?? null,
                'digits' => self::SPEC[$sym]['digits'],
                'balance' => self::DEPOSIT + (float)$b['totals']['realized_usd'],
                'lot' => self::LOT,
                'equity' => self::DEPOSIT + (float)$b['totals']['realized_usd'],
                'floating' => self::floating($st, $sym),
                'status' => $status,
                'box_high' => $sess['box_high'] ?? null,
                'box_low' => $sess['box_low'] ?? null,
                'sma' => $sess['sma'] ?? null,
                'session_day' => $sess['day'] ?? null,
                'totals' => $b['totals'],
                'open' => $open,
                'pending' => $pending,
                'closed' => array_slice(array_reverse($b['closed']), 0, 20),
                'events' => array_slice(array_reverse($b['events']), 0, 12),
                'last_bar' => $b['last_bar'] ? gmdate('c', (int)$b['last_bar']) : null,
                'bars' => count($st['data'][$sym]['m15'] ?? []),
                'quote' => $st['quotes'][$sym] ?? null,
            ];
        }
        return [
            'ok' => true,
            'name' => self::NAME,
            'started_at' => $st['started_at'] ?? null,
            'last_cron_tick' => $st['last_cron_tick'] ?? null,
            'last_tick' => $st['last_tick'] ?? null,
            'symbols' => $symbols,
        ];
    }
}
