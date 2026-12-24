<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/ForexSignalsV1.php';
$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $info = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name $info\n"; }
}
function near(float $a, float $b, float $eps = 1e-9): bool { return abs($a - $b) <= $eps; }

// --- ECB parsing (real 90-day file if present, else a fixture)
$xml = is_file(__DIR__ . '/../h90.xml') ? file_get_contents(__DIR__ . '/../h90.xml')
    : "<Cube><Cube time='2026-12-23'><Cube currency='USD' rate='1.0678'/><Cube currency='JPY' rate='172.73'/><Cube currency='GBP' rate='0.83120'/></Cube><Cube time='2026-12-22'><Cube currency='USD' rate='1.069'/><Cube currency='JPY' rate='172.84'/><Cube currency='GBP' rate='0.83050'/></Cube></Cube>";
$h = ForexSignalsV1::parseEcb($xml);
check('ecb parse returns days', count($h) >= 2);
$ds = array_keys($h);
check('ecb parse sorted ascending', $ds === (function ($d) { sort($d); return $d; })($ds));
$last = $h[end($ds)];
check('EURUSD = USD per EUR', near(ForexSignalsV1::pairClose('EURUSD', $last), $last['USD']));
check('USDJPY = JPY/USD', near(ForexSignalsV1::pairClose('USDJPY', $last), $last['JPY'] / $last['USD']));
check('GBPUSD = USD/GBP', near(ForexSignalsV1::pairClose('GBPUSD', $last), $last['USD'] / $last['GBP']));
check('missing currency -> null', ForexSignalsV1::pairClose('EURUSD', ['EUR' => 1.0]) === null);
check('bad xml -> empty', ForexSignalsV1::parseEcb('<html>nope</html>') === []);

// --- features: no look-ahead
$c = []; $x = 1.1;
for ($i = 0; $i < 120; $i++) { $x *= 1 + 0.003 * sin($i / 4) + 0.001 * cos($i / 7); $c[] = $x; }
$f80 = ForexSignalsV1::features($c, 80);
$c2 = $c; for ($i = 81; $i < 120; $i++) $c2[$i] *= 1.5;   // change the future only
check('features ignore future closes', $f80 === ForexSignalsV1::features($c2, 80));
foreach ($f80 as $k => $v) check("feature $k in [-1,1]", $v >= -1 && $v <= 1, (string)$v);
$up = []; for ($i = 0; $i < 80; $i++) $up[] = 1.0 + 0.001 * $i;
$fu = ForexSignalsV1::features($up, 79);
check('uptrend -> positive trend', $fu['trend'] > 0.5, (string)$fu['trend']);
check('uptrend -> positive momentum', $fu['momentum'] > 0.5);
check('new high -> breakout +1', $fu['breakout'] === 1.0);

// --- score / direction
$w = ForexSignalsV1::initialWeights();
check('initial weights sum to 1', near(array_sum($w), 1.0));
check('direction buy', ForexSignalsV1::direction(0.2, 0.15) === 1);
check('direction sell', ForexSignalsV1::direction(-0.2, 0.15) === -1);
check('direction flat', ForexSignalsV1::direction(0.1, 0.15) === 0);
check('score weighted sum', near(ForexSignalsV1::score(['trend'=>0.5,'momentum'=>0.5,'breakout'=>0,'reversion'=>0,'rsi'=>0], ['trend'=>0.4,'momentum'=>-0.2,'breakout'=>1,'reversion'=>1,'rsi'=>1]), 0.1));

// --- paper trade accounting
$r = ForexSignalsV1::tradeResult('EURUSD', 1, 1.1000, 1.1050);
check('buy win gross pips 50', near($r['gross_pips'], 50, 1e-6));
check('buy win net pips 49 after spread', near($r['net_pips'], 49, 1e-6));
check('buy win usd', near($r['usd'], 1000 * (1.1050 / 1.1000 - 1) - 1000 * 0.0001 / 1.1, 1e-9));
$r = ForexSignalsV1::tradeResult('EURUSD', -1, 1.1000, 1.1050);
check('sell loss net pips -51', near($r['net_pips'], -51, 1e-6));
$r = ForexSignalsV1::tradeResult('USDJPY', 1, 150.00, 150.50);
check('JPY pip = 0.01', near($r['gross_pips'], 50, 1e-6));
$r = ForexSignalsV1::tradeResult('EURUSD', 1, 1.1000, 1.1000);
check('flat move loses the spread', near($r['net_pips'], -1, 1e-9) && $r['usd'] < 0);

// --- learning
$feat = ['trend' => 0.8, 'momentum' => 0.6, 'breakout' => 0.0, 'reversion' => -0.5, 'rsi' => 0.3];
$wWin = ForexSignalsV1::learnWeights($w, $feat, 1, 0.01);   // bought and price rose
check('win: agreeing feature gains weight', $wWin['trend'] > $w['trend']);
check('win: opposing feature loses weight', $wWin['reversion'] < $w['reversion']);
$wLoss = ForexSignalsV1::learnWeights($w, $feat, 1, -0.01);  // bought and price fell
check('loss: agreeing feature loses weight', $wLoss['trend'] < $w['trend']);
check('loss: opposing feature gains weight', $wLoss['reversion'] > $w['reversion']);
check('weights stay normalised', near(array_sum($wWin), 1.0, 1e-9) && near(array_sum($wLoss), 1.0, 1e-9));
$wb = $w; for ($k = 0; $k < 300; $k++) $wb = ForexSignalsV1::learnWeights($wb, $feat, 1, 0.02);
check('weights bounded after 300 updates', min($wb) >= ForexSignalsV1::W_MIN - 1e-9 && max($wb) <= ForexSignalsV1::W_MAX + 1e-9, json_encode($wb));
check('flat move leaves weights unchanged', ForexSignalsV1::learnWeights($w, $feat, 1, 0.0) == $w);
check('threshold unchanged with <10 trades', near(ForexSignalsV1::learnThreshold(0.15, [1, -1]), 0.15));
check('threshold rises when losing', ForexSignalsV1::learnThreshold(0.15, array_fill(0, 10, -5)) > 0.15);
check('threshold falls when winning', ForexSignalsV1::learnThreshold(0.15, array_fill(0, 10, 5)) < 0.15);
$t = 0.15; for ($k = 0; $k < 100; $k++) $t = ForexSignalsV1::learnThreshold($t, array_fill(0, 10, -5));
check('threshold capped at max', near($t, ForexSignalsV1::THR_MAX));

// --- simulation: deterministic, idempotent, hold period, accounting consistency
$hist = []; $d = new DateTimeImmutable('2024-01-01');
for ($i = 0; $i < 400; $i++) {
    while ((int)$d->format('N') >= 6) $d = $d->modify('+1 day');
    $usd = 1.08 + 0.05 * sin($i / 15) + 0.01 * sin($i / 3);
    $hist[$d->format('Y-m-d')] = ['EUR' => 1.0, 'USD' => $usd, 'GBP' => 0.85 + 0.02 * cos($i / 11), 'JPY' => 160 + 5 * sin($i / 20),
        'CHF' => 0.94 + 0.02 * cos($i / 9), 'AUD' => 1.65 + 0.04 * sin($i / 13), 'CAD' => 1.47 + 0.03 * cos($i / 17), 'NZD' => 1.8 + 0.04 * sin($i / 19)];
    $d = $d->modify('+1 day');
}
$s1 = ForexSignalsV1::advance(ForexSignalsV1::emptyState(), $hist, 'init');
check('simulation closes trades', ForexSignalsV1::closedCount($s1) > 20, (string)ForexSignalsV1::closedCount($s1));
$s2 = ForexSignalsV1::advance($s1, $hist, 'forward');
check('rerun on same data is idempotent', json_encode($s2['trades']) === json_encode($s1['trades']) && $s2['stats'] === $s1['stats']);
$s3 = ForexSignalsV1::advance(ForexSignalsV1::emptyState(), $hist, 'init');
unset($s3['created_at'], $s1['created_at']);
check('simulation deterministic', json_encode($s3) === json_encode($s1));
$dates = array_keys($hist);
$badHold = 0; $badPnl = 0; $overlap = [];
foreach ($s1['trades'] as $t) {
    $gap = array_search($t['exit_date'], $dates, true) - array_search($t['entry_date'], $dates, true);
    if ($gap !== ForexSignalsV1::HOLD_DAYS) $badHold++;
    $exp = ForexSignalsV1::tradeResult($t['pair'], $t['dir'], $t['entry'], $t['exit']);
    if (abs($exp['net_pips'] - $t['net_pips']) > 0.051 || abs($exp['usd'] - $t['usd']) > 0.006) $badPnl++;
    $overlap[$t['pair']][] = [$t['entry_date'], $t['exit_date']];
}
check('every trade held exactly HOLD_DAYS closes', $badHold === 0, "bad=$badHold");
check('stored trade results match accounting', $badPnl === 0, "bad=$badPnl");
$ov = 0;
foreach ($overlap as $list) for ($k = 1; $k < count($list); $k++) if ($list[$k][0] < $list[$k - 1][1]) $ov++;
check('no overlapping trades per pair', $ov === 0, "overlaps=$ov");
$sum = ForexSignalsV1::summary($s1);
check('summary totals equal closed count', $sum['total']['backfill']['trades'] === ForexSignalsV1::closedCount($s1));
$wins = 0; foreach ($s1['trades'] as $t) if ($t['net_pips'] > 0) $wins++;
check('summary wins equal trade wins', $sum['total']['backfill']['wins'] === $wins);
check('backfill trades labelled backfill', count(array_filter($s1['trades'], fn($t) => $t['phase'] !== 'backfill')) === 0);
check('learning log recorded per closed trade', count($s1['learning_log']) === min(600, ForexSignalsV1::closedCount($s1)));

// incremental: feed in two halves, result equals one-shot
$half = array_slice($hist, 0, 250, true);
$rest = $hist;
$a = ForexSignalsV1::advance(ForexSignalsV1::emptyState(), $half, 'init');
$a = ForexSignalsV1::advance($a, $rest, 'forward');
$agg = static function (array $st): array { $o = []; foreach ($st as $k => $v) { $p = explode('|', $k)[0]; foreach ($v as $kk => $vv) $o[$p][$kk] = ($o[$p][$kk] ?? 0) + $vv; } foreach ($o as $p => $v) { $o[$p]['net_pips'] = round($v['net_pips'], 6); $o[$p]['usd'] = round($v['usd'], 6); } ksort($o); return $o; };
$key = static function (array $ts): array { $o = array_map(fn($t) => $t['pair'] . ' ' . $t['entry_date'] . ' ' . $t['net_pips'], $ts); sort($o); return $o; };
check('incremental run equals one-shot run', $agg($a['stats']) == $agg($s1['stats']) && $key($a['trades']) === $key($s1['trades']));
check('second half labelled forward', count(array_filter($a['trades'], fn($t) => $t['phase'] === 'forward')) > 0);
foreach (ForexSignalsV1::PAIRS as $p) check("closes bounded for $p", count($a['pairs'][$p]['closes']) <= 400);

// state file round trip
$tmp = sys_get_temp_dir() . '/forex_test_' . getmypid() . '/state.json';
ForexSignalsV1::saveState($tmp, $a);
check('state save/load round trip', ForexSignalsV1::loadState($tmp) == json_decode(json_encode($a), true));
@unlink($tmp); @unlink(dirname($tmp) . '/.run.lock'); @rmdir(dirname($tmp));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
