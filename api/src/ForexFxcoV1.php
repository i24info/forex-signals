<?php
declare(strict_types=1);
/**
 * ForexFxcoV1 — paper strategy «Сигнали FX.co, фіксовані правила», added 27.12.2026.
 * Source: https://www.fx.co/ru/signals (FX, Bitcoin, Litecoin; metals, stocks, #Ripple, Ethereum and BCH excluded), H1 prices from fx.co.
 *
 * Fixed rules (historical test fxsignals537, «Fixed recommended»), with the broker minimum applied:
 *   - Pending Buy Stop / Sell Stop stays until triggered (main rule of the test).
 *   - Exact repeats (instrument, TF, order, P, TP, SL) are ignored after the first publication.
 *   - GOLD and XAUUSD with the same publication time, same order and entry within 1.0 are one signal:
 *     XAUUSD is kept, the GOLD copy is skipped.
 *   - Risk = (|P − SL| + spread) × size, in USD at publication. Skip if risk > 10% of that book's balance.
 *   - Separate 100 USD book per traded class (FX, crypto: Bitcoin and Litecoin) plus one combined 100 USD account.
 *   - Metals GOLD, XAUUSD and SILVER are excluded from the metals book and from the combined account.
 *   - Stocks are excluded, including #Ripple, which the earlier test put in the stock class. They are not opened on a class book or on the combined account.
 *   - Sizes are RoboForex MT4 Pro (Standard) and ECN minimum, 0.01 lot:
 *     FX 1000 units; gold 1 oz; silver 50 oz; BTC 0.01 coin; ETH 0.1 coin;
 *     LTC and BCH 1 coin; XRP (#Ripple, kept in the stock book as in the test) 1000 coins;
 *     listed stock CFDs 1 share.
 *     The tested metal size /10 (gold 0.1 oz, silver 5 oz) is below that minimum, so metals use 0.01 lot.
 *     Some FX.co stock tickers are not listed on those RoboForex accounts; they are still paper-traded
 *     at 1 share, the same 0.01-lot size as the listed stock CFDs, and that size is not a confirmed broker minimum.
 *   - Spread as in the test; swap and commission are not included.
 * Learning: once per Kyiv day it evaluates stored signals and writes a report. It never changes
 * the fixed rules, sizes or the 10% threshold.
 * Signals published before the first run are not traded. Paper only. State: storage/private/forex/fxco.json.
 */
final class ForexFxcoV1
{
    public const VERSION = '1.0';
    public const NAME = 'Сигнали FX.co, фіксовані правила';
    public const START = 100.0;
    public const RISK_THR = 0.10;
    public const BOOKS = ['fx', 'crypto', 'combined'];
    public const BOOK_NAMES = ['fx' => 'Валютні пари', 'crypto' => 'Крипта', 'combined' => 'Спільний рахунок'];
    public const SIGNAL_GAP = 240;
    public const QUOTE_GAP = 240;
    public const QUOTES_PER_TICK = 80;
    public const MAX_BARS = 2500;
    public const KEEP_CLOSED = 3000;
    public const SIGNALS_URL = 'https://www.fx.co/ru/signals';
    public const FXCO = 'https://www.fx.co/ajax/get-quotes-hloc';
    public const CRYPTO = ['#Bitcoin', '#Ethereum', '#Litecoin', 'BCHUSD'];
    public const METALS = ['GOLD', 'XAUUSD', 'SILVER'];
    public const PIPS = ['EURUSD'=>0.3,'GBPUSD'=>0.6,'AUDUSD'=>0.8,'NZDUSD'=>0.9,'USDJPY'=>0.4,'USDCAD'=>1.15,'USDCHF'=>0.8,
        'EURGBP'=>0.7,'EURCHF'=>0.9,'EURJPY'=>0.9,'AUDJPY'=>0.5,'AUDCHF'=>1.2,'AUDCAD'=>1.8,'AUDNZD'=>1.8,
        'GBPJPY'=>1.5,'CHFJPY'=>1.8,'CADJPY'=>1.6,'NZDJPY'=>1.8,'EURAUD'=>2.0,'EURCAD'=>2.0,'EURNZD'=>2.5,
        'GBPAUD'=>2.5,'GBPCAD'=>2.5,'GBPCHF'=>2.2,'GBPNZD'=>3.0,'CADCHF'=>2.0,'NZDCAD'=>2.5,'NZDCHF'=>2.2,
        'USDDKK'=>3.0,'USDSEK'=>30.0,'USDNOK'=>30.0,'USDINR'=>3.0,'USDRUR'=>30.0,'EURRUR'=>30.0];

    public static function excluded(string $ins): bool
    {
        return self::cls($ins) === 'stock' || self::cls($ins) === 'metal' || $ins === '#Ethereum' || $ins === 'BCHUSD';
    }

    public static function cls(string $ins): string
    {
        if (in_array($ins, self::CRYPTO, true)) return 'crypto';
        if (in_array($ins, self::METALS, true)) return 'metal';
        if (str_starts_with($ins, '#')) return 'stock';
        return 'fx';
    }

    public static function units(string $ins): float
    {
        $c = self::cls($ins);
        if ($c === 'fx') return 1000.0;
        if ($ins === 'GOLD' || $ins === 'XAUUSD') return 1.0;
        if ($ins === 'SILVER') return 50.0;
        if ($ins === '#Bitcoin') return 0.01;
        if ($ins === '#Ethereum') return 0.1;
        if ($ins === '#Litecoin' || $ins === 'BCHUSD') return 1.0;
        if ($ins === '#Ripple') return 1000.0;
        if ($c === 'crypto') return 0.01;
        return 1.0; // stock CFD: 0.01 lot = 1 share on RoboForex MT4 Standard/ECN
    }

    public static function sizeLabel(string $ins): string
    {
        $c = self::cls($ins);
        if ($c === 'fx') return '0.01 лота';
        if ($ins === 'GOLD' || $ins === 'XAUUSD') return '0.01 лота (1 oz)';
        if ($ins === 'SILVER') return '0.01 лота (50 oz)';
        if ($ins === '#Bitcoin') return '0.01 лота (0.01 BTC)';
        if ($ins === '#Ethereum') return '0.01 лота (0.1 ETH)';
        if ($ins === '#Litecoin') return '0.01 лота (1 LTC)';
        if ($ins === 'BCHUSD') return '0.01 лота (1 BCH)';
        if ($ins === '#Ripple') return '0.01 лота (1000 XRP)';
        if ($c === 'crypto') return '0.01 лота';
        return '0.01 лота (1 акція)';
    }

    public static function spread(string $ins, float $px): float
    {
        $c = self::cls($ins);
        if ($c === 'fx') {
            $pip = (str_ends_with($ins, 'JPY') || in_array($ins, ['USDINR', 'USDRUR', 'EURRUR'], true)) ? 0.01 : 0.0001;
            return (self::PIPS[$ins] ?? 2.0) * $pip;
        }
        if ($ins === 'GOLD' || $ins === 'XAUUSD') return 0.30;
        if ($ins === 'SILVER') return 0.03;
        if ($c === 'crypto') return $px * 0.0010;
        if ($c === 'stock') return max(0.02, $px * 0.0005);
        return 0.0;
    }

    public static function quoteKey(string $ins): string
    {
        return strtolower(ltrim($ins, '#'));
    }

    private static function kyivDay(int $ts): string
    {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Kyiv'))->format('Y-m-d');
    }

    public static function emptyState(): array
    {
        $books = [];
        foreach (self::BOOKS as $b) $books[$b] = ['orders' => [], 'closed' => [], 'min_balance' => self::START, 'min_at' => null];
        return [
            'version' => 1, 'started_at' => null, 'started_ts' => null,
            'signals' => [], 'seen_keys' => [], 'data' => [], 'conv' => [],
            'books' => $books,
            'fetch' => ['signals_at' => null, 'signals_ok' => null, 'signals_error' => null, 'signals_pages' => 0,
                'quotes_at' => null, 'quote_errors' => [], 'last_added' => null],
            'learn' => ['last_day' => null, 'runs' => 0, 'last_run' => null, 'log' => []],
            'events' => [], 'last_tick' => null, 'last_cron_tick' => null, 'updated_at' => null,
        ];
    }

    public static function loadState(string $file): array
    {
        $e = self::emptyState();
        if (!is_file($file)) return $e;
        $j = json_decode((string)@file_get_contents($file), true);
        if (!is_array($j)) return $e;
        $j += $e;
        $j['fetch'] = ($j['fetch'] ?? []) + $e['fetch'];
        $j['learn'] = ($j['learn'] ?? []) + $e['learn'];
        foreach (self::BOOKS as $b) $j['books'][$b] = ($j['books'][$b] ?? []) + $e['books'][$b];
        return $j;
    }

    public static function saveState(string $file, array $state): void
    {
        $state['updated_at'] = gmdate('c');
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        rename($tmp, $file);
    }

    private static function event(array &$st, string $text, int $ts): void
    {
        $st['events'][] = ['at' => gmdate('c', $ts), 'text' => $text];
        if (count($st['events']) > 300) $st['events'] = array_slice($st['events'], -300);
    }

    // ---------------- HTTP ----------------
    private static function httpGet(string $url, int $timeout = 15): ?string
    {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'Mozilla/5.0 (BETS paper simulation)', 'ignore_errors' => true],
            'https' => ['timeout' => $timeout]]);
        $body = @file_get_contents($url, false, $ctx);
        return is_string($body) && $body !== '' ? $body : null;
    }

    private static function httpPost(string $url, string $body, int $timeout = 15): ?string
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nX-Requested-With: XMLHttpRequest\r\nUser-Agent: Mozilla/5.0 (BETS paper simulation)\r\n",
            'content' => $body, 'timeout' => $timeout, 'ignore_errors' => true,
        ], 'https' => ['timeout' => $timeout]]);
        $res = @file_get_contents($url, false, $ctx);
        return is_string($res) && $res !== '' ? $res : null;
    }

    // ---------------- signals ----------------
    public static function parseSignals(?string $html): array
    {
        if ($html === null || $html === '') return [];
        $parts = preg_split('/<div class="block-signals__item">/', $html);
        array_shift($parts);
        $out = [];
        foreach ($parts as $b) {
            if (!preg_match('/data-timestamp="(\d+)"/', $b, $m)) continue;
            $g = static function (string $pat) use ($b): ?string {
                return preg_match($pat, $b, $mm) ? trim(html_entity_decode($mm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : null;
            };
            $out[] = [
                'ts' => (int)$m[1],
                'instr' => $g('/block-signals__info_id">([^<]+)/'),
                'tf' => $g('/block-signals__info_period">([^<]+)/'),
                'tp' => $g('/block-signals__info_tp">([^<]+)/'),
                'sl' => $g('/block-signals__info_sl">([^<]+)/'),
                'p' => $g('/block-signals__info_price">([^<]+)/'),
                'order' => $g('/<div>(Buy Stop|Sell Stop|Buy Limit|Sell Limit|Buy|Sell)<\/div>/'),
                'method' => $g('/<div class="block-signals__comment-link">\s*([^<]*?)\s*<a/'),
            ];
        }
        return $out;
    }

    /** Fetch the signals list, paging back until $untilTs is covered. Returns [signals, pages, error]. */
    public static function fetchSignals(int $untilTs, ?callable $getter = null): array
    {
        $getter = $getter ?? static fn(string $u) => self::httpGet($u);
        $html = null;
        try { $html = $getter(self::SIGNALS_URL); } catch (Throwable $e) { $html = null; }
        $sigs = self::parseSignals($html);
        if (!$sigs) return [[], 0, $html === null ? 'сторінка сигналів FX.co не завантажилась' : 'на сторінці сигналів FX.co не знайдено карток'];
        $all = $sigs; $pages = 1;
        for ($i = 0; $i < 80; $i++) {
            $mn = min(array_map(static fn($s) => $s['ts'], $sigs));
            if ($mn <= $untilTs) break;
            $h = null;
            try { $h = $getter(self::SIGNALS_URL . '?ajax&from=' . ($mn - 1)); } catch (Throwable $e) { $h = null; }
            $sigs = self::parseSignals($h);
            $pages++;
            if (!$sigs) break;
            foreach ($sigs as $s) $all[] = $s;
        }
        return [$all, $pages, null];
    }

    private static function ingest(array &$st, array $sigs, int $now): int
    {
        $start = (int)$st['started_ts'];
        usort($sigs, static fn($a, $b) => $a['ts'] <=> $b['ts']);
        $added = 0;
        foreach ($sigs as $s) {
            if ($s['ts'] < $start) continue;
            if ($s['ts'] > $now) continue; // not published yet
            if (!$s['instr'] || $s['p'] === null || $s['tp'] === null || $s['sl'] === null) continue;
            if (!is_numeric($s['p']) || !is_numeric($s['tp']) || !is_numeric($s['sl'])) continue;
            $key = implode('|', [$s['instr'], $s['tf'], $s['order'], $s['p'], $s['tp'], $s['sl']]);
            $id = $s['ts'] . '|' . $key;
            if (isset($st['signals'][$id])) continue;
            $repeat = isset($st['seen_keys'][$key]);
            $st['seen_keys'][$key] = $s['ts'];
            $st['signals'][$id] = [
                'id' => $id, 'ts' => $s['ts'], 'instr' => $s['instr'], 'cls' => self::cls($s['instr']), 'tf' => $s['tf'],
                'order' => $s['order'], 'p' => (float)$s['p'], 'tp' => (float)$s['tp'], 'sl' => (float)$s['sl'],
                'method' => (string)($s['method'] ?? ''), 'repeat' => $repeat, 'gold_dup' => false,
                'risk_usd' => null, 'decisions' => [], 'seen_at' => gmdate('c', $now),
            ];
            $added++;
        }
        return $added;
    }

    // ---------------- quotes ----------------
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
            $c = (float)$b['Close'];
            $bars[(int)$b['Date']] = [
                isset($b['Open']) && is_numeric($b['Open']) ? (float)$b['Open'] : $c,
                isset($b['High']) && is_numeric($b['High']) ? (float)$b['High'] : $c,
                isset($b['Low']) && is_numeric($b['Low']) ? (float)$b['Low'] : $c,
                $c,
            ];
        }
        ksort($bars, SORT_NUMERIC);
        return $bars;
    }

    private static function fetchQuote(string $q, int $now): array
    {
        $body = http_build_query(['period' => 'h1', 'limit' => 300, 'from' => 0, 'to' => $now]);
        return self::parseFxco(self::httpPost(self::FXCO, $body . '&quote=' . rawurlencode($q)));
    }

    private static function storeBars(array &$st, string $ins, array $bars): void
    {
        $d = $st['data'][$ins]['h1'] ?? [];
        foreach ($bars as $t => $b) $d[(string)$t] = $b;
        ksort($d, SORT_NUMERIC);
        if (count($d) > self::MAX_BARS) $d = array_slice($d, -self::MAX_BARS, null, true);
        $st['data'][$ins]['h1'] = $d;
        if ($d) {
            $lk = (string)array_key_last($d);
            $st['data'][$ins]['price'] = (float)$d[$lk][3];
            $st['data'][$ins]['price_time'] = (int)$lk;
        }
    }

    /** USD value of one unit of currency $q at time $t. Null if unknown. */
    public static function usdPerQuote(array $st, string $q, int $t): ?float
    {
        if ($q === 'USD') return 1.0;
        $direct = ['EUR' => 'EURUSD', 'GBP' => 'GBPUSD', 'AUD' => 'AUDUSD', 'NZD' => 'NZDUSD'];
        $inv = ['JPY' => 'USDJPY', 'CAD' => 'USDCAD', 'CHF' => 'USDCHF', 'DKK' => 'USDDKK', 'SEK' => 'USDSEK', 'NOK' => 'USDNOK', 'INR' => 'USDINR'];
        if (isset($direct[$q])) { $p = self::closeAt($st, $direct[$q], $t); return $p; }
        if (isset($inv[$q])) { $p = self::closeAt($st, $inv[$q], $t); return $p ? 1.0 / $p : null; }
        if ($q === 'RUR') { $p = self::closeAt($st, 'USDRUB', $t); return $p ? 1.0 / $p : null; }
        return null;
    }

    private static function closeAt(array $st, string $ins, int $t): ?float
    {
        $d = $st['data'][$ins]['h1'] ?? [];
        if (!$d) return null;
        $best = null;
        foreach ($d as $k => $b) { if ((int)$k <= $t) $best = (float)$b[3]; else break; }
        if ($best === null) { $first = reset($d); $best = (float)$first[3]; }
        return $best > 0 ? $best : null;
    }

    private static function convSymbol(string $ins): ?string
    {
        if (self::cls($ins) !== 'fx') return null;
        $q = substr($ins, 3);
        if ($q === 'USD') return null;
        $direct = ['EUR' => 'EURUSD', 'GBP' => 'GBPUSD', 'AUD' => 'AUDUSD', 'NZD' => 'NZDUSD'];
        $inv = ['JPY' => 'USDJPY', 'CAD' => 'USDCAD', 'CHF' => 'USDCHF', 'DKK' => 'USDDKK', 'SEK' => 'USDSEK', 'NOK' => 'USDNOK', 'INR' => 'USDINR'];
        return $direct[$q] ?? $inv[$q] ?? ($q === 'RUR' ? 'USDRUB' : null);
    }

    // ---------------- decisions ----------------
    private static function markGoldDups(array &$st): void
    {
        $xau = [];
        foreach ($st['signals'] as $s) if ($s['instr'] === 'XAUUSD') $xau[] = $s;
        foreach ($st['signals'] as $id => $s) {
            if ($s['instr'] !== 'GOLD' || $s['gold_dup']) continue;
            foreach ($xau as $x) {
                if ($x['ts'] === $s['ts'] && $x['order'] === $s['order'] && abs($x['p'] - $s['p']) <= 1.0) { $st['signals'][$id]['gold_dup'] = true; break; }
            }
        }
    }

    /** True if every still-open order of this book has already been checked through time $ts. */
    private static function bookReadyThrough(array $st, string $bk, int $ts, int $now): bool
    {
        foreach ($st['books'][$bk]['orders'] as $o) {
            if (($o['status'] ?? '') === 'closed') continue;
            $bars = self::barsOf($st, $o['instr']);
            if (!$bars) return false;
            $next = $o['next_t'] ?? null;
            if ($next === null) return false;
            foreach ($bars as $b) {
                if ($b['t'] < $next) continue;
                if ($b['t'] + 3600 > $now) break;
                if ($b['t'] <= $ts) return false;
                break;
            }
        }
        return true;
    }

    private static function balanceBefore(array $book, int $t): float
    {
        $bal = self::START;
        foreach ($book['closed'] as $c) if ((int)$c['exit_bar'] + 3600 <= $t) $bal += (float)$c['net'];
        return $bal;
    }

    private static function decide(array &$st, int $now): void
    {
        self::markGoldDups($st);
        $ids = array_keys($st['signals']);
        usort($ids, static fn($a, $b) => $st['signals'][$a]['ts'] <=> $st['signals'][$b]['ts']);
        $blocked = [];
        foreach ($ids as $id) {
            $s = $st['signals'][$id];
            if (self::excluded($s['instr'])) {
                $why = $s['cls'] === 'stock' ? 'excluded_stock' : ($s['cls'] === 'metal' ? 'excluded_metal' : 'excluded_crypto');
                if (!isset($s['decisions']['combined'])) {
                    $st['signals'][$id]['decisions']['combined'] = ['decision' => $why, 'risk_usd' => null, 'balance_before' => null];
                }
                if ($s['cls'] === 'crypto' && !isset($s['decisions']['crypto'])) {
                    $sdec = ['decision' => $why, 'risk_usd' => null, 'balance_before' => null];
                    $st['signals'][$id]['decisions']['crypto'] = $sdec;
                }
                continue;
            }
            $books = [$s['cls'], 'combined'];
            foreach ($books as $bk) {
                if (isset($s['decisions'][$bk])) continue;
                // An earlier signal of this book is still undecided, or an earlier order is not
                // simulated through this publication time: wait, otherwise the balance is stale.
                if (!empty($blocked[$bk]) || !self::bookReadyThrough($st, $bk, (int)$s['ts'], $now)) {
                    $blocked[$bk] = true;
                    continue;
                }
                $dec = null; $risk = null; $bal = null;
                if (!in_array($s['order'], ['Buy Stop', 'Sell Stop'], true)) {
                    $dec = 'unsupported';
                } elseif ($s['repeat']) {
                    $dec = 'repeat';
                } elseif ($s['gold_dup']) {
                    $dec = 'gold_duplicate';
                } else {
                    $k = self::cls($s['instr']) === 'fx' ? self::usdPerQuote($st, substr($s['instr'], 3), (int)$s['ts']) : 1.0;
                    if ($k === null) {
                        // conversion not loaded yet: decide on a later tick
                        if ($now - (int)$s['ts'] < 6 * 3600) { $blocked[$bk] = true; continue; }
                        $dec = 'no_conversion';
                    } else {
                        $risk = (abs($s['p'] - $s['sl']) + self::spread($s['instr'], $s['p'])) * self::units($s['instr']) * $k;
                        $bal = self::balanceBefore($st['books'][$bk], (int)$s['ts']);
                        $dec = $risk > self::RISK_THR * $bal ? 'risk' : 'taken';
                    }
                }
                $st['signals'][$id]['decisions'][$bk] = ['decision' => $dec, 'risk_usd' => $risk, 'balance_before' => $bal];
                if ($risk !== null) $st['signals'][$id]['risk_usd'] = $risk;
                if ($dec === 'taken') {
                    $st['books'][$bk]['orders'][$id] = [
                        'id' => $id, 'instr' => $s['instr'], 'status' => 'pending', 'pub_bar' => null, 'last_bar' => null,
                        'entry' => null, 'entry_bar' => null, 'exit' => null, 'exit_bar' => null, 'reason' => null, 'net' => null,
                    ];
                    // Advance the new order now, otherwise next_t stays empty and later signals wait until the next tick.
                    self::advanceOrders($st, $now);
                }
            }
        }
    }

    // ---------------- execution ----------------
    private static function barsOf(array $st, string $ins): array
    {
        $d = $st['data'][$ins]['h1'] ?? [];
        $out = [];
        foreach ($d as $k => $b) $out[] = ['t' => (int)$k, 'o' => (float)$b[0], 'h' => (float)$b[1], 'l' => (float)$b[2], 'c' => (float)$b[3]];
        return $out;
    }

    private static function advanceOrders(array &$st, int $now): void
    {
        foreach (self::BOOKS as $bk) {
            foreach ($st['books'][$bk]['orders'] as $id => $o) {
                if ($o['status'] === 'closed') continue;
                $s = $st['signals'][$id] ?? null;
                if (!$s) continue;
                $bars = self::barsOf($st, $o['instr']);
                if (!$bars) continue;
                $n = count($bars);
                $buy = $s['order'] === 'Buy Stop';
                $P = $s['p']; $TP = $s['tp']; $SL = $s['sl'];
                if ($o['pub_bar'] === null) {
                    $i = -1;
                    foreach ($bars as $j => $b) { if ($b['t'] <= $s['ts']) $i = $j; else break; }
                    if ($i < 0) $i = 0;
                    $o['pub_bar'] = $i >= 0 ? $bars[$i]['t'] : null;
                    $o['next_t'] = $bars[$i]['t'];
                    $o['pub_index_t'] = $bars[$i]['t'];
                }
                for ($j = 0; $j < $n; $j++) {
                    $b = $bars[$j];
                    if ($b['t'] < $o['next_t']) continue;
                    if ($b['t'] + 3600 > $now) break; // forming bar
                    $isPub = $b['t'] === $o['pub_index_t'];
                    if ($o['status'] === 'pending') {
                        $filled = false;
                        if ($buy && $b['h'] >= $P) { $o['entry'] = ($b['o'] > $P && !$isPub) ? max($P, $b['o']) : $P; $filled = true; }
                        if (!$buy && $b['l'] <= $P) { $o['entry'] = ($b['o'] < $P && !$isPub) ? min($P, $b['o']) : $P; $filled = true; }
                        if ($filled) { $o['status'] = 'open'; $o['entry_bar'] = $b['t']; $o['entry_is_bar'] = true; }
                    }
                    if ($o['status'] === 'open') {
                        $j0 = $o['entry_bar'] === $b['t'];
                        $res = null;
                        if ($buy) {
                            if (!$j0 && $b['o'] <= $SL) $res = [$b['o'], 'SL_gap'];
                            elseif (!$j0 && $b['o'] >= $TP) $res = [$b['o'], 'TP_gap'];
                            else {
                                $hs = $b['l'] <= $SL; $ht = $b['h'] >= $TP;
                                if ($hs && $ht) $res = [$SL, 'SL_both'];
                                elseif ($hs) $res = [$SL, 'SL'];
                                elseif ($ht) $res = [$TP, 'TP'];
                            }
                        } else {
                            if (!$j0 && $b['o'] >= $SL) $res = [$b['o'], 'SL_gap'];
                            elseif (!$j0 && $b['o'] <= $TP) $res = [$b['o'], 'TP_gap'];
                            else {
                                $hs = $b['h'] >= $SL; $ht = $b['l'] <= $TP;
                                if ($hs && $ht) $res = [$SL, 'SL_both'];
                                elseif ($hs) $res = [$SL, 'SL'];
                                elseif ($ht) $res = [$TP, 'TP'];
                            }
                        }
                        if ($res !== null) {
                            $o['status'] = 'closed'; $o['exit'] = $res[0]; $o['exit_bar'] = $b['t']; $o['reason'] = $res[1];
                            $o['net'] = self::pnl($st, $s, (float)$o['entry'], (float)$res[0], $b['t']);
                            $st['books'][$bk]['closed'][] = ['id' => $id, 'exit_bar' => $b['t'], 'net' => $o['net']];
                            $o['next_t'] = $b['t'] + 3600;
                            break;
                        }
                    }
                    $o['next_t'] = $b['t'] + 3600;
                }
                $st['books'][$bk]['orders'][$id] = $o;
            }
            // minimum balance on closed equity, in exit order
            $closed = $st['books'][$bk]['closed'];
            usort($closed, static fn($a, $b) => $a['exit_bar'] <=> $b['exit_bar']);
            $st['books'][$bk]['closed'] = $closed;
            $eq = self::START; $mn = self::START; $mnAt = null;
            foreach ($closed as $c) { $eq += (float)$c['net']; if ($eq < $mn) { $mn = $eq; $mnAt = (int)$c['exit_bar'] + 3600; } }
            $st['books'][$bk]['min_balance'] = $mn;
            $st['books'][$bk]['min_at'] = $mnAt ? gmdate('c', $mnAt) : null;
            $st['books'][$bk]['balance'] = $eq;
        }
    }

    private static function pnl(array $st, array $s, float $entry, float $exit, int $t): ?float
    {
        $ins = $s['instr'];
        $d = $s['order'] === 'Buy Stop' ? 1 : -1;
        $u = self::units($ins);
        $k = self::cls($ins) === 'fx' ? self::usdPerQuote($st, substr($ins, 3), $t) : 1.0;
        if ($k === null) return null;
        $sp = self::spread($ins, $entry);
        return ($d * ($exit - $entry) - $sp) * $u * $k;
    }

    private static function mtm(array $st, array $o): ?float
    {
        $s = $st['signals'][$o['id']] ?? null;
        if (!$s || $o['status'] !== 'open') return null;
        $px = $st['data'][$o['instr']]['price'] ?? null;
        if ($px === null) return null;
        return self::pnl($st, $s, (float)$o['entry'], (float)$px, (int)($st['data'][$o['instr']]['price_time'] ?? time()));
    }

    // ---------------- tick ----------------

    /** Drop excluded stocks, #Ripple, Ethereum and BCH from paper books and rebuild closed balance. */
    private static function dropExcludedStocks(array &$st): void
    {
        unset($st['books']['stock'], $st['books']['metal']);
        foreach (['combined', 'crypto'] as $bk) {
            if (!isset($st['books'][$bk]['orders']) || !is_array($st['books'][$bk]['orders'])) continue;
            $changed = false;
            foreach ($st['books'][$bk]['orders'] as $id => $o) {
                $ins = (string)($o['instr'] ?? ($st['signals'][$id]['instr'] ?? ''));
                if (self::excluded($ins)) {
                    unset($st['books'][$bk]['orders'][$id]);
                    $changed = true;
                }
            }
            if (!$changed) continue;
            $closed = [];
            foreach ($st['books'][$bk]['orders'] as $id => $o) {
                if (($o['status'] ?? '') === 'closed') $closed[] = ['id' => $id, 'exit_bar' => $o['exit_bar'], 'net' => $o['net']];
            }
            usort($closed, static fn($a, $b) => $a['exit_bar'] <=> $b['exit_bar']);
            $st['books'][$bk]['closed'] = $closed;
            $eq = self::START; $mn = self::START; $mnAt = null;
            foreach ($closed as $c) { $eq += (float)$c['net']; if ($eq < $mn) { $mn = $eq; $mnAt = (int)$c['exit_bar'] + 3600; } }
            $st['books'][$bk]['balance'] = $eq;
            $st['books'][$bk]['min_balance'] = $mn;
            $st['books'][$bk]['min_at'] = $mnAt ? gmdate('c', $mnAt) : null;
        }
    }

    /**
     * One-time switch of H1 price history to RoboForex. Instruments the feed does not provide keep their saved bars
     * and are marked unsupported, so old-source candles are never extended. Orders keep next_t, so nothing is replayed.
     */
    public static function rebuildRobo(array $st, int $now): ?array
    {
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        $probe = ForexRoboV1::candles('LTCUSD', 'H1', $now - 3 * 86400, $now);
        if ($probe === null) return null;   // feed unreachable
        foreach ($st['data'] as $ins => $d) {
            if (!is_array($d) || empty($d['h1'])) continue;
            $keys = array_map('intval', array_keys($d['h1']));
            $from = min($keys) - 3600;
            $bars = ForexRoboV1::candles((string)$ins, 'H1', $from, $now);
            if ($bars === null || !$bars) {
                $st['data'][$ins]['robo_unsupported'] = true;
                continue;
            }
            $out = [];
            foreach ($bars as $t => $b) if (((int)$t) % 3600 === 0) $out[(string)$t] = $b;
            if (count($out) > self::MAX_BARS) $out = array_slice($out, -self::MAX_BARS, null, true);
            $st['data'][$ins]['h1'] = $out;
            $lk = (string)array_key_last($out);
            $st['data'][$ins]['price'] = (float)$out[$lk][3];
            $st['data'][$ins]['price_time'] = (int)$lk;
            unset($st['data'][$ins]['robo_unsupported']);
        }
        $st['candle_source'] = ForexRoboV1::SOURCE;
        $st['candle_rebuilt_at'] = gmdate('c', $now);
        return $st;
    }

    public static function tick(string $file, ?int $now = null, string $source = 'page', ?callable $sigGetter = null, ?callable $quoteFetcher = null): array
    {
        $now = $now ?? time();
        $dir = dirname($file);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $lock = fopen($dir . '/.fxco.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $st = self::loadState($file);
            self::dropExcludedStocks($st);
            if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
            if (!ForexRoboV1::switched($st)) {
                $rb = self::rebuildRobo($st, $now);
                if ($rb !== null) $st = $rb;
                // if RoboForex is unavailable the saved fx.co candles stay, but no new fx.co/Yahoo candles are appended (see refreshQuotes)
            }
            if ($st['started_at'] === null) {
                $st['started_at'] = gmdate('c', $now);
                $st['started_ts'] = $now;
                self::event($st, 'Стратегію «' . self::NAME . '» запущено. Сигнали, опубліковані раніше, не торгуються. Баланс 100 USD на кожному рахунку.', $now);
            }
            $sf = $st['fetch']['signals_at'];
            if (!$sf || $now - strtotime((string)$sf) >= self::SIGNAL_GAP) {
                // Page back to the strategy start, so signals missed during an outage are still picked up.
                $until = (int)$st['started_ts'];
                [$sigs, $pages, $err] = self::fetchSignals($until, $sigGetter);
                $st['fetch']['signals_at'] = gmdate('c', $now);
                $st['fetch']['signals_pages'] = $pages;
                if ($err !== null) {
                    $st['fetch']['signals_ok'] = false;
                    $st['fetch']['signals_error'] = $err . ' (' . gmdate('c', $now) . ')';
                } else {
                    $st['fetch']['signals_ok'] = true;
                    $st['fetch']['signals_error'] = null;
                    $added = self::ingest($st, $sigs, $now);
                    $mx = (int)($st['fetch']['last_added'] ?? 0);
                    foreach ($sigs as $s) $mx = max($mx, (int)$s['ts']);
                    $st['fetch']['last_added'] = $mx;
                    if ($added) self::event($st, 'Нових сигналів FX.co: ' . $added, $now);
                }
            }
            self::refreshQuotes($st, $now, $quoteFetcher);
            self::advanceOrders($st, $now);
            self::decide($st, $now);
            self::advanceOrders($st, $now);
            self::learn($st, $now);
            $st['last_tick'] = ['at' => gmdate('c', $now), 'source' => $source];
            if ($source === 'cron') $st['last_cron_tick'] = ['at' => gmdate('c', $now)];
            self::saveState($file, $st);
            return $st;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    private static function refreshQuotes(array &$st, int $now, ?callable $fetcher): void
    {
        $qa = $st['fetch']['quotes_at'];
        if ($qa && $now - strtotime((string)$qa) < self::QUOTE_GAP) return;
        $need = [];
        foreach (self::BOOKS as $bk) {
            foreach ($st['books'][$bk]['orders'] as $o) {
                if ($o['status'] === 'closed') continue;
                $need[$o['instr']] = true;
                $cs = self::convSymbol($o['instr']);
                if ($cs) $need[$cs] = true;
            }
        }
        // instruments of signals whose decision is still pending, and their conversion quotes
        foreach ($st['signals'] as $s) {
            foreach ([$s['cls'], 'combined'] as $bk) if (!isset($s['decisions'][$bk])) {
                $need[$s['instr']] = true;
                $cs = self::convSymbol($s['instr']);
                if ($cs) $need[$cs] = true;
            }
        }
        if (!$need) { $st['fetch']['quotes_at'] = gmdate('c', $now); return; }
        if (!class_exists('ForexRoboV1')) require_once __DIR__ . '/ForexRoboV1.php';
        if (!ForexRoboV1::switched($st)) return;   // not switched yet: do not append old-source candles
        // H1 candles from RoboForex (27.12.2026). Signals themselves still come from fx.co.
        $fetcher = $fetcher ?? static function (string $q, int $t) {
            $bars = ForexRoboV1::candles($q, 'H1', $t - 20 * 86400, $t);
            return $bars ?? [];
        };
        $list = array_keys($need);
        usort($list, static fn($a, $b) => (int)($st['data'][$a]['fetched_ts'] ?? 0) <=> (int)($st['data'][$b]['fetched_ts'] ?? 0));
        $done = 0; $errors = [];
        foreach ($list as $ins) {
            if ($done >= self::QUOTES_PER_TICK) break;
            $done++;
            $bars = [];
            try {
                // USDRUB is requested by its RoboForex symbol; the public feed currently has no live USDRUB candles,
                // so the last saved bars are kept and the instrument is reported as missing quotes.
                $bars = $fetcher($ins === 'USDRUB' ? 'USDRUB' : self::quoteKey($ins), $now);
            } catch (Throwable $e) { $bars = []; }
            $st['data'][$ins]['fetched_ts'] = $now;
            if (!empty($st['data'][$ins]['robo_unsupported'])) {
                $chk = ForexRoboV1::candles($ins === 'USDRUB' ? 'USDRUB' : self::quoteKey($ins), 'H1', $now - 3 * 86400, $now);
                if ($chk === null || !$chk) { $st['data'][$ins]['error'] = 'немає котирувань RoboForex'; $errors[] = $ins; continue; }
                unset($st['data'][$ins]['robo_unsupported']);
                $st['data'][$ins]['h1'] = [];
            }
            if ($bars) { self::storeBars($st, $ins, $bars); $st['data'][$ins]['error'] = null; }
            else { $st['data'][$ins]['error'] = 'немає котирувань'; $errors[] = $ins; }
        }
        $st['fetch']['quote_errors'] = $errors;
        // One batch per QUOTE_GAP; symbols not reached are first in the next batch (oldest fetch first).
        $st['fetch']['quotes_at'] = gmdate('c', $now);
    }

    private static function parseYahoo(?string $json): array
    {
        if ($json === null) return [];
        $j = json_decode($json, true);
        $r = $j['chart']['result'][0] ?? null;
        if (!$r || empty($r['timestamp'])) return [];
        $q = $r['indicators']['quote'][0] ?? [];
        $out = [];
        foreach ($r['timestamp'] as $i => $t) {
            $o = $q['open'][$i] ?? null; $h = $q['high'][$i] ?? null; $l = $q['low'][$i] ?? null; $c = $q['close'][$i] ?? null;
            if ($o === null || $h === null || $l === null || $c === null) continue;
            $out[intdiv((int)$t, 3600) * 3600] = [(float)$o, (float)$h, (float)$l, (float)$c];
        }
        ksort($out, SORT_NUMERIC);
        return $out;
    }

    // ---------------- learning ----------------
    /** Daily learning: evaluates stored signals. Report only; fixed rules, sizes and the 10% threshold are never changed. */
    private static function learn(array &$st, int $now): void
    {
        $today = self::kyivDay($now);
        if (($st['learn']['last_day'] ?? null) === $today) return;
        $stats = [];
        foreach (self::BOOKS as $bk) {
            $closed = $st['books'][$bk]['closed'];
            $net = 0.0; $wins = 0;
            foreach ($closed as $c) { $net += (float)$c['net']; if ($c['net'] > 0) $wins++; }
            $skip = ['risk' => 0, 'gold_duplicate' => 0, 'repeat' => 0];
            foreach ($st['signals'] as $s) {
                $d = $s['decisions'][$bk]['decision'] ?? null;
                if ($d !== null && isset($skip[$d])) $skip[$d]++;
            }
            $stats[$bk] = ['closed' => count($closed), 'wins' => $wins, 'net' => round($net, 2), 'balance' => round(self::START + $net, 2),
                'min_balance' => round((float)$st['books'][$bk]['min_balance'], 2), 'skipped' => $skip];
        }
        // what-if on the signals already stored: full metal size is not evaluated as a change, only reported as locked
        $entry = [
            'at' => gmdate('c', $now), 'day' => $today, 'signals' => count($st['signals']), 'stats' => $stats,
            'changes' => [],
            'reason' => 'Фіксовані правила не змінюються: дублі GOLD/XAUUSD прибираються, ризик понад 10% балансу пропускається, розмір лишається мінімальним лотом 0.01 RoboForex MT4 Standard/ECN, акції, #Ripple, Ethereum, BCH і метали не торгуються. Навчання лише оцінює результат.',
        ];
        $st['learn']['last_day'] = $today;
        $st['learn']['runs'] = (int)($st['learn']['runs'] ?? 0) + 1;
        $st['learn']['last_run'] = $entry;
        $st['learn']['log'][] = $entry;
        if (count($st['learn']['log']) > 60) $st['learn']['log'] = array_slice($st['learn']['log'], -60);
    }

    // ---------------- monitor ----------------
    public static function monitorFile(string $file): array
    {
        return self::monitor(self::loadState($file));
    }

    public static function monitor(array $st): array
    {
        $books = [];
        foreach (self::BOOKS as $bk) {
            $b = $st['books'][$bk];
            $closed = $b['closed'];
            $net = 0.0; $wins = 0;
            foreach ($closed as $c) { $net += (float)$c['net']; if ($c['net'] > 0) $wins++; }
            $open = []; $pending = []; $closedRows = []; $mtm = 0.0;
            foreach ($b['orders'] as $id => $o) {
                $s = $st['signals'][$id] ?? null;
                if (!$s) continue;
                $base = ['instr' => $s['instr'], 'order' => $s['order'], 'p' => $s['p'], 'sl' => $s['sl'], 'tp' => $s['tp'],
                    'published_at' => gmdate('c', (int)$s['ts']), 'size' => self::sizeLabel($s['instr']),
                    'risk_usd' => $s['decisions'][$bk]['risk_usd'] ?? null, 'price' => $st['data'][$s['instr']]['price'] ?? null];
                if ($o['status'] === 'pending') $pending[] = $base;
                elseif ($o['status'] === 'open') {
                    $m = self::mtm($st, $o);
                    if ($m !== null) $mtm += $m;
                    $open[] = $base + ['entry' => $o['entry'], 'opened_at' => gmdate('c', (int)$o['entry_bar']), 'mtm' => $m];
                } else {
                    $closedRows[] = $base + ['entry' => $o['entry'], 'exit' => $o['exit'], 'reason' => $o['reason'], 'net' => $o['net'],
                        'opened_at' => gmdate('c', (int)$o['entry_bar']), 'closed_at' => gmdate('c', (int)$o['exit_bar'] + 3600)];
                }
            }
            usort($closedRows, static fn($a, $c) => strcmp($c['closed_at'], $a['closed_at']));
            $skip = ['risk' => 0, 'gold_duplicate' => 0, 'repeat' => 0, 'unsupported' => 0, 'no_conversion' => 0];
            $count = 0;
            foreach ($st['signals'] as $s) {
                $d = $s['decisions'][$bk]['decision'] ?? null;
                if ($d === null) continue;
                $count++;
                if (isset($skip[$d])) $skip[$d]++;
            }
            $books[$bk] = [
                'name' => self::BOOK_NAMES[$bk], 'signals' => $count, 'closed' => count($closed), 'wins' => $wins,
                'net' => round($net, 2), 'balance' => round(self::START + $net, 2),
                'min_balance' => round((float)$b['min_balance'], 2), 'min_at' => $b['min_at'],
                'open_count' => count($open), 'pending_count' => count($pending), 'open_mtm' => round($mtm, 2),
                'skipped' => $skip, 'open' => $open, 'pending' => array_slice($pending, -60), 'closed_rows' => array_slice($closedRows, 0, 30),
            ];
        }
        $skipped = [];
        foreach ($st['signals'] as $s) {
            $dc = $s['decisions']['combined']['decision'] ?? null;
            if ($dc !== null && $dc !== 'taken') $skipped[] = ['instr' => $s['instr'], 'order' => $s['order'], 'published_at' => gmdate('c', (int)$s['ts']),
                'decision' => $dc, 'risk_usd' => $s['decisions']['combined']['risk_usd'] ?? null, 'balance_before' => $s['decisions']['combined']['balance_before'] ?? null];
        }
        usort($skipped, static fn($a, $b) => strcmp($b['published_at'], $a['published_at']));
        $recent = [];
        foreach ($st['signals'] as $s) $recent[] = ['instr' => $s['instr'], 'cls' => $s['cls'], 'order' => $s['order'], 'p' => $s['p'], 'published_at' => gmdate('c', (int)$s['ts']),
            'class_decision' => $s['decisions'][$s['cls']]['decision'] ?? null, 'combined_decision' => $s['decisions']['combined']['decision'] ?? null, 'risk_usd' => $s['risk_usd']];
        usort($recent, static fn($a, $b) => strcmp($b['published_at'], $a['published_at']));
        $learn = $st['learn'];
        $today = self::kyivDay(time());
        $next = ($learn['last_day'] ?? null) === $today
            ? (new DateTimeImmutable($today . ' 00:00', new DateTimeZone('Europe/Kyiv')))->modify('+1 day')->format('c')
            : gmdate('c');
        return [
            'ok' => true, 'name' => self::NAME, 'started_at' => $st['started_at'], 'signals_total' => count($st['signals']),
            'fetch' => $st['fetch'], 'books' => $books, 'skipped' => array_slice($skipped, 0, 30), 'recent' => array_slice($recent, 0, 30),
            'learn' => ['last_run' => $learn['last_run'] ?? null, 'next_run' => $next, 'runs' => (int)($learn['runs'] ?? 0), 'log' => array_slice(array_reverse($learn['log'] ?? []), 0, 7)],
            'events' => array_slice(array_reverse($st['events'] ?? []), 0, 20), 'last_tick' => $st['last_tick'], 'last_cron_tick' => $st['last_cron_tick'],
            'updated_at' => $st['updated_at'],
        ];
    }
}
