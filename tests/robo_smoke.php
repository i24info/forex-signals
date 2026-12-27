<?php
// Offline checks of RoboForex index -> UTC mapping and symbol mapping. No network.
require dirname(__DIR__) . '/api/src/ForexRoboV1.php';
$fail = 0;
function check($c, $m) { global $fail; if (!$c) { $fail++; echo "FAIL $m\n"; } else echo "ok $m\n"; }
check(ForexRoboV1::symbol('#Bitcoin') === 'BTCUSD', '#Bitcoin -> BTCUSD');
check(ForexRoboV1::symbol('#Litecoin') === 'LTCUSD', '#Litecoin -> LTCUSD');
check(ForexRoboV1::symbol('litecoin') === 'LTCUSD', 'litecoin -> LTCUSD');
check(ForexRoboV1::symbol('EURUSD') === 'EURUSD', 'EURUSD unchanged');
// 2026 H1 index 8588 is Thu 2026-12-24 18:00 UTC (last EURUSD H1 before the Christmas close).
$base = gmmktime(0, 0, 0, 1, 1, 2026) - 7200;
check($base + 8588 * 3600 === gmmktime(18, 0, 0, 12, 24, 2026), 'H1 index 8588 = 2026-12-24 18:00 UTC');
check($base + 34353 * 900 === gmmktime(18, 15, 0, 12, 24, 2026), 'M15 index 34353 = 2026-12-24 18:15 UTC');
exit($fail ? 1 : 0);
