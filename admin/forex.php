<?php
declare(strict_types=1);
require __DIR__.'/_auth.php';
adminRequire();
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
require_once dirname(__DIR__).'/api/src/ForexSignalsV1.php';
/**
 * Forex: paper-trading simulation of daily Forex signals with online learning (ADMIN ONLY, read-only).
 * State is written only by api/cron/forex_signals.php (CLI). No broker connection, no real orders.
 */
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$num = static fn($v, int $d = 1): string => number_format((float)$v, $d, '.', ' ');
$signed = static function ($v, int $d = 1) use ($num): string { $v = (float)$v; return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . $num(abs($v), $d); };
$kyiv = static function (?string $iso): string {
    if (!$iso) return '—';
    try { return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Europe/Kyiv'))->format('d.m.Y H:i'); } catch (Throwable $e) { return '—'; }
};
$dm = static fn(?string $d): string => $d ? date('d.m.Y', strtotime($d)) : '—';
$featNames = ['trend' => 'Тренд', 'momentum' => 'Моментум', 'breakout' => 'Пробій', 'reversion' => 'Повернення', 'rsi' => 'RSI'];
$sigNames = ['BUY' => 'Купівля', 'SELL' => 'Продаж', 'FLAT' => 'Без сигналу'];

$file = dirname(__DIR__).'/storage/private/forex/state.json';
$state = null; $err = '';
try { if (is_file($file)) $state = ForexSignalsV1::loadState($file); } catch (Throwable $e) { $err = 'Файл стану пошкоджено.'; }

$b = '';
if ($state === null) {
    $b .= '<p class="fx-note">'.($err !== '' ? $h($err) : 'Симуляцію ще не запущено: немає даних стану.').'</p>';
} else {
    $sum = ForexSignalsV1::summary($state);
    $lastDate = $state['pairs']['EURUSD']['last_date'] ?? null;
    $run = $state['last_run'] ?? null;
    $runErr = $state['last_run_error'] ?? null;
    $stale = $run && !empty($run['finished_at']) && (time() - strtotime((string)$run['finished_at'])) > 4 * 86400;

    $b .= '<div class="fx-strip">';
    $b .= '<span><b>Останній курс ЄЦБ:</b> '.$h($dm($lastDate)).'</span>';
    $b .= '<span><b>Останній запуск:</b> '.$h($kyiv($run['finished_at'] ?? null)).' (Київ)'.($run && empty($run['ok']) ? ' — помилка' : '').'</span>';
    $b .= '<span><b>Форвард з:</b> '.$h($dm($state['forward_from'] ?? null)).'</span>';
    $b .= '<span><b>Джерело:</b> ЄЦБ, денні довідкові курси (безкоштовно)</span>';
    $b .= '</div>';
    if ($runErr && (!$run || ($runErr['finished_at'] ?? '') > ($run['finished_at'] ?? ''))) {
        $b .= '<p class="fx-note fx-warn">Останній запуск завершився помилкою: '.$h($runErr['error'] ?? '').'</p>';
    }
    if ($stale) $b .= '<p class="fx-note fx-warn">Дані не оновлювалися понад 4 дні — перевірте розклад запуску.</p>';

    $cards = '';
    foreach (['forward' => 'Форвард (паперові угоди після запуску)', 'backfill' => 'Бектест-прогін історії 1999–'.substr((string)$lastDate, 0, 4)] as $ph => $label) {
        $t = $sum['total'][$ph];
        $wr = $t['trades'] ? $t['wins'] / $t['trades'] * 100 : null;
        $cards .= '<div class="fx-card"><h3>'.$h($label).'</h3><dl class="fx-kpis">'
            .'<div><dt>Угод</dt><dd>'.$h($t['trades']).'</dd></div>'
            .'<div><dt>Прибуткових</dt><dd>'.($wr === null ? '—' : $h($num($wr, 1)).'%').'</dd></div>'
            .'<div><dt>Пункти, нетто</dt><dd class="'.($t['net_pips'] > 0 ? 'fx-pos' : ($t['net_pips'] < 0 ? 'fx-neg' : '')).'">'.$h($signed($t['net_pips'])).'</dd></div>'
            .'<div><dt>USD (1000 на угоду)</dt><dd class="'.($t['usd'] > 0 ? 'fx-pos' : ($t['usd'] < 0 ? 'fx-neg' : '')).'">'.$h($signed($t['usd'], 2)).'</dd></div>'
            .'</dl></div>';
    }
    $b .= '<div class="fx-cards">'.$cards.'</div>';

    $latest = [];
    foreach (ForexSignalsV1::PAIRS as $p) if (!empty($state['pairs'][$p]['last_signal'])) $latest[$p] = $state['pairs'][$p]['last_signal'];
    $b .= '<section class="fx-sec"><h2>Поточний стан пар</h2><div class="fx-scroll"><table class="fx-table"><thead><tr>'
        .'<th>Пара</th><th>Курс</th><th>Сигнал</th><th>Оцінка</th><th>Поріг</th><th>Відкрита угода</th>'
        .'<th>Форвард: угод</th><th>Форвард: пункти</th><th>Бектест: угод</th><th>Бектест: влучність</th><th>Бектест: пункти</th>'
        .'</tr></thead><tbody>';
    foreach (ForexSignalsV1::PAIRS as $p) {
        $ps = $state['pairs'][$p];
        $sg = $latest[$p] ?? null;
        $sig = $sg['signal'] ?? 'FLAT';
        $open = $ps['open'];
        $pd = str_ends_with($p, 'JPY') ? 3 : 5;
        $openTxt = $open ? (($open['dir'] === 1 ? 'Купівля' : 'Продаж').' від '.$dm($open['date']).' @ '.$num($open['entry'], $pd).', ще '.$open['bars_left'].' дн.') : '—';
        $fw = $sum['pairs'][$p]['forward']; $bf = $sum['pairs'][$p]['backfill'];
        $b .= '<tr><td><b>'.$h($p).'</b></td>'
            .'<td>'.($sg ? $h($num($sg['close'], $pd)) : '—').'</td>'
            .'<td><span class="fx-sig fx-'.strtolower($sig).'">'.$h($sigNames[$sig] ?? $sig).'</span></td>'
            .'<td>'.($sg ? $h($signed($sg['score'], 3)) : '—').'</td>'
            .'<td>'.$h($num($ps['threshold'], 3)).'</td>'
            .'<td>'.$h($openTxt).'</td>'
            .'<td>'.$h($fw['trades']).'</td>'
            .'<td class="'.($fw['net_pips'] > 0 ? 'fx-pos' : ($fw['net_pips'] < 0 ? 'fx-neg' : '')).'">'.($fw['trades'] ? $h($signed($fw['net_pips'])) : '—').'</td>'
            .'<td>'.$h($bf['trades']).'</td>'
            .'<td>'.($bf['trades'] ? $h($num($bf['wins'] / $bf['trades'] * 100, 1)).'%' : '—').'</td>'
            .'<td class="'.($bf['net_pips'] > 0 ? 'fx-pos' : ($bf['net_pips'] < 0 ? 'fx-neg' : '')).'">'.$h($signed($bf['net_pips'])).'</td>'
            .'</tr>';
    }
    $b .= '</tbody></table></div></section>';

    $b .= '<section class="fx-sec"><h2>Навчені ваги ознак</h2><div class="fx-scroll"><table class="fx-table"><thead><tr><th>Пара</th>';
    foreach (ForexSignalsV1::FEATURES as $f) $b .= '<th>'.$h($featNames[$f]).'</th>';
    $b .= '<th>Поріг</th><th>Оновлень</th></tr></thead><tbody><tr><td>Старт</td>';
    foreach (ForexSignalsV1::initialWeights() as $w) $b .= '<td>'.$h($num($w, 3)).'</td>';
    $b .= '<td>'.$h($num(ForexSignalsV1::THR_INIT, 3)).'</td><td>0</td></tr>';
    foreach (ForexSignalsV1::PAIRS as $p) {
        $ps = $state['pairs'][$p];
        $b .= '<tr><td><b>'.$h($p).'</b></td>';
        foreach (ForexSignalsV1::FEATURES as $f) $b .= '<td>'.$h($num($ps['weights'][$f] ?? 0, 3)).'</td>';
        $b .= '<td>'.$h($num($ps['threshold'], 3)).'</td><td>'.$h($ps['learn_events']).'</td></tr>';
    }
    $b .= '</tbody></table></div></section>';

    $openRows = '';
    foreach (ForexSignalsV1::PAIRS as $p) {
        $o = $state['pairs'][$p]['open'];
        if (!$o) continue;
        $d = str_ends_with($p, 'JPY') ? 3 : 5;
        $last = $state['pairs'][$p]['closes'][$state['pairs'][$p]['last_date']] ?? null;
        $unreal = $last ? $o['dir'] * ($last - $o['entry']) / ForexSignalsV1::pip($p) : null;
        $openRows .= '<tr><td><b>'.$h($p).'</b></td><td>'.$h($o['dir'] === 1 ? 'Купівля' : 'Продаж').'</td><td>'.$h($dm($o['date'])).'</td><td>'.$h($num($o['entry'], $d)).'</td>'
            .'<td>'.($last ? $h($num($last, $d)) : '—').'</td><td>'.($unreal === null ? '—' : $h($signed($unreal))).'</td><td>'.$h($o['bars_left']).'</td><td>'.$h($o['phase'] === 'forward' ? 'форвард' : 'бектест').'</td></tr>';
    }
    $b .= '<section class="fx-sec"><h2>Відкриті паперові угоди</h2>';
    $b .= $openRows === '' ? '<p class="fx-muted">Немає відкритих угод.</p>' : '<div class="fx-scroll"><table class="fx-table"><thead><tr><th>Пара</th><th>Напрям</th><th>Вхід</th><th>Ціна входу</th><th>Останній курс</th><th>Пункти зараз</th><th>Днів до виходу</th><th>Фаза</th></tr></thead><tbody>'.$openRows.'</tbody></table></div>';
    $b .= '</section>';

    $trades = $state['trades']; usort($trades, static fn($a, $b) => [$b['exit_date'], $a['pair']] <=> [$a['exit_date'], $b['pair']]);
    $b .= '<details class="fx-sec fx-det"><summary>Закриті угоди — останні '.$h(min(100, count($trades))).'</summary><div class="fx-scroll"><table class="fx-table"><thead><tr><th>Пара</th><th>Напрям</th><th>Вхід</th><th>Ціна</th><th>Вихід</th><th>Ціна</th><th>Пункти, нетто</th><th>USD</th><th>Фаза</th></tr></thead><tbody>';
    foreach (array_slice($trades, 0, 100) as $t) {
        $d = str_ends_with($t['pair'], 'JPY') ? 3 : 5;
        $b .= '<tr><td>'.$h($t['pair']).'</td><td>'.$h($t['dir'] === 1 ? 'Купівля' : 'Продаж').'</td><td>'.$h($dm($t['entry_date'])).'</td><td>'.$h($num($t['entry'], $d)).'</td>'
            .'<td>'.$h($dm($t['exit_date'])).'</td><td>'.$h($num($t['exit'], $d)).'</td><td class="'.($t['net_pips'] > 0 ? 'fx-pos' : 'fx-neg').'">'.$h($signed($t['net_pips'])).'</td>'
            .'<td class="'.($t['usd'] > 0 ? 'fx-pos' : 'fx-neg').'">'.$h($signed($t['usd'], 2)).'</td><td>'.$h($t['phase'] === 'forward' ? 'форвард' : 'бектест').'</td></tr>';
    }
    $b .= '</tbody></table></div></details>';

    $signals = array_reverse($state['signals']);
    $b .= '<details class="fx-sec fx-det"><summary>Журнал сигналів — останні '.$h(min(140, count($signals))).'</summary><div class="fx-scroll"><table class="fx-table"><thead><tr><th>Дата</th><th>Пара</th><th>Курс</th><th>Оцінка</th><th>Поріг</th><th>Сигнал</th><th>Дія</th></tr></thead><tbody>';
    $act = ['open' => 'відкрито угоду', 'busy' => 'угода вже відкрита', 'none' => '—'];
    foreach (array_slice($signals, 0, 140) as $s) {
        $b .= '<tr><td>'.$h($dm($s['date'])).'</td><td>'.$h($s['pair']).'</td><td>'.$h($num($s['close'], str_ends_with($s['pair'], 'JPY') ? 3 : 5)).'</td><td>'.$h($signed($s['score'], 3)).'</td><td>'.$h($num($s['threshold'], 3)).'</td>'
            .'<td><span class="fx-sig fx-'.strtolower($s['signal']).'">'.$h($sigNames[$s['signal']] ?? $s['signal']).'</span></td><td>'.$h($act[$s['action']] ?? $s['action']).'</td></tr>';
    }
    $b .= '</tbody></table></div></details>';

    $learn = array_reverse($state['learning_log']); usort($learn, static fn($a, $b) => [$b['date'], $a['pair']] <=> [$a['date'], $b['pair']]);
    $b .= '<details class="fx-sec fx-det"><summary>Журнал навчання — останні '.$h(min(100, count($learn))).' оновлень</summary><div class="fx-scroll"><table class="fx-table"><thead><tr><th>Дата</th><th>Пара</th><th>Пункти</th>';
    foreach (ForexSignalsV1::FEATURES as $f) $b .= '<th>'.$h($featNames[$f]).'</th>';
    $b .= '<th>Поріг</th></tr></thead><tbody>';
    foreach (array_slice($learn, 0, 100) as $l) {
        $b .= '<tr><td>'.$h($dm($l['date'])).'</td><td>'.$h($l['pair']).'</td><td class="'.($l['net_pips'] > 0 ? 'fx-pos' : 'fx-neg').'">'.$h($signed($l['net_pips'])).'</td>';
        foreach (ForexSignalsV1::FEATURES as $f) {
            $bef = (float)($l['w_before'][$f] ?? 0); $aft = (float)($l['w_after'][$f] ?? 0);
            $b .= '<td>'.$h($num($aft, 3)).($aft > $bef + 0.0005 ? ' ↑' : ($aft < $bef - 0.0005 ? ' ↓' : '')).'</td>';
        }
        $b .= '<td>'.$h($num($l['thr_after'], 3)).($l['thr_after'] > $l['thr_before'] ? ' ↑' : ($l['thr_after'] < $l['thr_before'] ? ' ↓' : '')).'</td></tr>';
    }
    $b .= '</tbody></table></div></details>';

    $runs = array_reverse($state['runs'] ?? []);
    $b .= '<details class="fx-sec fx-det"><summary>Запуски — останні '.$h(min(30, count($runs))).'</summary><ul class="fx-runs">';
    foreach (array_slice($runs, 0, 30) as $r) {
        $b .= '<li>'.$h($kyiv($r['finished_at'] ?? null)).' · '.$h(($r['mode'] ?? '') === 'init' ? 'ініціалізація' : 'оновлення').' · '
            .(empty($r['ok']) ? 'помилка: '.$h($r['error'] ?? '') : 'курс до '.$h($dm($r['last_rate_date'] ?? null)).', нових угод: '.$h($r['new_trades'] ?? 0)).'</li>';
    }
    $b .= '</ul></details>';
}
$b .= '<details class="fx-sec fx-det"><summary>Як це працює</summary><div class="fx-help">'
    .'<p>Щодня після публікації довідкових курсів ЄЦБ (близько 17:00 за Києвом) для кожної пари рахуються пʼять ознак від −1 до +1: тренд (середні за 10 і 50 днів), моментум (10 днів), пробій 20-денного діапазону, повернення до середнього (20 днів) і RSI (14 днів). Оцінка = сума вага × ознака. Якщо оцінка ≥ порогу — «Купівля», якщо ≤ −порогу — «Продаж», інакше угоди немає.</p>'
    .'<p>Паперова угода відкривається за курсом дня сигналу і закривається через '.ForexSignalsV1::HOLD_DAYS.' торгових днів; з результату віднімається спред '.ForexSignalsV1::SPREAD_PIPS.' пункт. На пару — не більше однієї відкритої угоди. Обсяг — 1000 USD на угоду.</p>'
    .'<p>Самонавчання: після кожної закритої угоди ваги ознак, що вказували в бік фактичного руху, зростають, а ті, що помилилися, зменшуються (у межах від '.ForexSignalsV1::W_MIN.' до '.ForexSignalsV1::W_MAX.', сума = 1). Поріг зростає, якщо серед останніх 20 угод пари менше 45% прибуткових, і знижується, якщо більше 55%.</p>'
    .'<p>Бектест — прогін тієї самої логіки на історії з 1999 року під час ініціалізації; форвард — угоди, відкриті вже після запуску. Це лише симуляція, реальні ордери не виставляються. Минулі результати не гарантують майбутніх.</p>'
    .'</div></details>';

$v = static fn(string $f): string => (string)(@filemtime(__DIR__.'/'.$f) ?: '1');
?><!doctype html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title>Time4Bets · Forex</title><link rel="stylesheet" href="/assets/styles.css"><link rel="stylesheet" href="/admin/styles.css"><link rel="stylesheet" href="/admin/modern-shell.css?v=<?=$h($v('modern-shell.css'))?>"><link rel="stylesheet" href="/admin/operations.css?v=<?=$h($v('operations.css'))?>"><link rel="stylesheet" href="/admin/forex.css?v=<?=$h($v('forex.css'))?>"><script src="/admin/modern-shell.js?v=<?=$h($v('modern-shell.js'))?>" defer></script></head><body data-admin-page="/admin/forex.php"><header class="topbar"><a class="brand" href="/">BETS</a><form method="post" action="/admin/logout.php" class="exit"><input type="hidden" name="csrf" value="<?=$h(csrf())?>"><button type="submit">Вийти</button></form></header><main class="ei-page ov-page pa-page fx-page" aria-labelledby="pa-page-title"><h1 class="pa-page-title" id="pa-page-title">Forex · симуляція сигналів</h1><?=$b?></main></body></html>
