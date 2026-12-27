<?php
declare(strict_types=1);
require __DIR__.'/_auth.php';
adminRequire();
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
require_once dirname(__DIR__).'/api/src/ForexBasketV1.php';
/**
 * Forex: paper strategy «Повернення до середнього на кросах» (ADMIN ONLY).
 * All blocks are rendered by /admin/forex.js from /admin/forex_monitor.php, which is polled every 30 s without reloading
 * the page; that call also advances the paper simulation. The script is external (CSP script-src 'self').
 * The simulation also runs on the hosting via forecasts/cron.php. No broker connection, no real orders.
 */
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = static fn(string $f): string => (string)(@filemtime(__DIR__.'/'.$f) ?: '1');
?><!doctype html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title>Time4Bets · Forex</title><link rel="stylesheet" href="/assets/styles.css"><link rel="stylesheet" href="/admin/styles.css"><link rel="stylesheet" href="/admin/modern-shell.css?v=<?=$h($v('modern-shell.css'))?>"><link rel="stylesheet" href="/admin/operations.css?v=<?=$h($v('operations.css'))?>"><link rel="stylesheet" href="/admin/forex.css?v=<?=$h($v('forex.css'))?>"><script src="/admin/modern-shell.js?v=<?=$h($v('modern-shell.js'))?>" defer></script></head><body data-admin-page="/admin/forex.php"><header class="topbar"><a class="brand" href="/">BETS</a><form method="post" action="/admin/logout.php" class="exit"><input type="hidden" name="csrf" value="<?=$h(csrf())?>"><button type="submit">Вийти</button></form></header><main class="ei-page ov-page pa-page fx-page" aria-labelledby="pa-page-title">
<div class="fx-head"><div class="fx-brand"><span class="fx-logo" aria-hidden="true">$</span><div><h1 class="pa-page-title" id="pa-page-title">Forex · паперові стратегії</h1><span class="fx-sub-title">поточна стратегія + стратегія №2 (А і Б) + скальпінг (основна і запасна) + «Ціна − SMA» + Double Bollinger + Asian Breakout (XAUUSD, GBPUSD) + сигнали FX.co (фіксовані правила) · моніторинг кожні 30 секунд · натисніть заголовок стратегії, щоб згорнути</span></div></div><span class="fx-live" id="fx-live" title="Моніторинг оновлюється кожні 30 секунд"><i></i><span id="fx-live-txt">моніторинг</span><b id="fx-count"></b></span></div>
<div class="fx-tape" aria-label="Котирування пар"><div class="fx-tape-track" id="fx-tape"></div></div>

<section class="fx-mod fx-strategy" id="fx-strategy" aria-labelledby="fx-strategy-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Поточна стратегія</span><h2 id="fx-strategy-title">Повернення до середнього на кросах</h2></div>
    <span class="fx-status" id="fx-bstatus">—</span>
  </div>
  <p class="fx-rules">EUR/GBP, EUR/CHF, AUD/CAD, AUD/NZD · M15 · смуги Боллінджера (50, 2) · вхід, коли свічка закрилась за смугою, а наступна повернулась усередину, у бік середньої лінії · фільтр ADX(14) H4 &lt; 25 · тейк на середній лінії (зафіксованій на момент входу) · стоп 2×ATR(14) M15 · вихід через 30 свічок · без входів ±15 хв від рішень центробанків та інфляції і 23:30–00:30 за Києвом · ризик 0,5% депозиту на угоду, до 3 угод (1,5%) · AUD/CAD і AUD/NZD разом не відкриваються · без мартингейлу, сіток та усереднення · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-meanrev"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-meanrev-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-meanrev-log"></ul></details></div>

  <div class="fx-stats fx-stats-wide" id="fx-monitor">
    <div class="fx-kpi"><dt>Депозит / еквіті</dt><dd id="fx-equity">—</dd><small id="fx-risk">—</small></div>
    <div class="fx-kpi"><dt>Відкритих угод</dt><dd id="fx-nopen">—</dd><small id="fx-float">—</small></div>
    <div class="fx-kpi"><dt>Закритих угод</dt><dd id="fx-nclosed">—</dd><small id="fx-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="fx-real">—</dd><small id="fx-costs">зі спредом і свопом</small></div>
    <div class="fx-kpi"><dt>Фільтр новин</dt><dd class="fx-kpi-time" id="fx-news">—</dd><small id="fx-news-sub">—</small></div>
    <div class="fx-kpi"><dt>Останній бар M15</dt><dd class="fx-kpi-time" id="fx-updated">—</dd><small id="fx-quotes">—</small></div>
    <div class="fx-kpi"><dt>Хостинг</dt><dd class="fx-kpi-time" id="fx-cron">—</dd><small>cron без відкритої сторінки</small></div>
    <div class="fx-kpi"><dt>Дані</dt><dd class="fx-kpi-time">M15 + H1 · RoboForex</dd><small>4 кроси + 4 курси USD</small></div>
  </div>
  <p class="fx-note fx-warn" id="fx-qerr" hidden></p>

  <div class="fx-sub"><h3>Пари</h3><span class="fx-muted" id="fx-pairs-bar">стан на останньому завершеному барі M15 · оновлюється кожні 30 секунд</span></div>
  <div class="fx-scroll"><table class="fx-table" id="fx-pairs"><thead><tr><th>Пара</th><th>Ціна</th><th>Закриття M15</th><th>BB низ</th><th>BB середня</th><th>BB верх</th><th>ADX(14) H4</th><th>ATR(14) M15, п.</th><th>Стан</th><th>Причина</th></tr></thead><tbody><tr><td colspan="10" class="fx-muted">Завантаження…</td></tr></tbody></table></div>

  <div class="fx-sub"><h3>Відкриті паперові угоди</h3><span class="fx-muted" id="fx-pending"></span></div>
  <div class="fx-scroll"><table class="fx-table" id="fx-orders"><thead><tr><th>#</th><th>Пара</th><th>Напрям</th><th>Обсяг, лот</th><th>Ризик, USD</th><th>Вхід</th><th>SL</th><th>TP</th><th>Ціна зараз</th><th>Пункти</th><th>Результат, USD</th><th>Свічок</th><th>Відкрито (Київ)</th></tr></thead><tbody><tr><td colspan="13" class="fx-muted">Завантаження…</td></tr></tbody></table></div>

  <div class="fx-sub"><h3>Закриті угоди</h3><span class="fx-muted">останні 30 · результат нетто після спреду і свопу</span></div>
  <div class="fx-scroll"><table class="fx-table" id="fx-closed"><thead><tr><th>#</th><th>Пара</th><th>Напрям</th><th>Обсяг, лот</th><th>Вхід</th><th>Вихід</th><th>Причина</th><th>Пункти</th><th>Нетто, USD</th><th>Відкрито (Київ)</th><th>Закрито (Київ)</th></tr></thead><tbody></tbody></table></div>
</section>

<section class="fx-mod fx-strategy fx-s2" id="fx-s2a" aria-labelledby="fx-s2a-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Стратегія №2 · А</span><h2 id="fx-s2a-title">А «Коридор» — повернення до середнього на кросах, M15</h2></div>
    <span class="fx-status" id="s2a-status">—</span>
  </div>
  <p class="fx-rules">EUR/GBP, AUD/NZD, EUR/CHF · M15, режим H4 · Боллінджер (20, 2), RSI(14), ATR(14) · режим: ADX(14) H4 &lt; 25 і пласка EMA 200 H4 · вхід на закритті свічки виснаження (пін-бар або поглинання) після проколу смуги з RSI &gt; 70 / &lt; 30 · стоп 1,5×ATR за екстремум свічки · тейк на середній лінії · часовий стоп 10 свічок · сесії за Києвом: EUR/GBP і EUR/CHF 10:00–19:00, AUD/NZD 01:00–09:00 · без входів ±30 хв від червоних новин валют кросу · депозит 100 USD, лот 0,01 фіксовано · до 2 позицій на різних кросах · денний стоп −2 USD · 3 збитки поспіль — пауза до наступного дня · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-s2a"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-s2a-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-s2a-log"></ul></details></div>
  <div class="fx-kpis2" id="s2a-kpis">
    <div class="fx-kpi"><dt>Баланс / еквіті</dt><dd id="s2a-equity">—</dd><small id="s2a-lot">лот 0.01 фіксовано</small></div>
    <div class="fx-kpi"><dt>Відкрито</dt><dd id="s2a-nopen">—</dd><small id="s2a-float">—</small></div>
    <div class="fx-kpi"><dt>Закрито</dt><dd id="s2a-nclosed">—</dd><small id="s2a-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="s2a-real">—</dd><small id="s2a-day">—</small></div>
  </div>
  <div class="fx-scroll"><table class="fx-table" id="s2a-pairs"><thead><tr><th>Крос</th><th>Ціна</th><th>BB низ</th><th>BB середня</th><th>BB верх</th><th>RSI(14)</th><th>ADX(14) H4</th><th>EMA 200 H4</th><th>Сесія</th><th>Стан</th><th>Причина</th></tr></thead><tbody><tr><td colspan="11" class="fx-muted">Завантаження…</td></tr></tbody></table></div>
  <div class="fx-scroll fx-mt"><table class="fx-table" id="s2a-open"><thead><tr><th>#</th><th>Крос</th><th>Напрям</th><th>Патерн</th><th>Лот</th><th>Вхід</th><th>SL</th><th>TP</th><th>Ціна</th><th>Пункти</th><th>USD</th><th>Свічок</th><th>Відкрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <details class="fx-s2-det"><summary>А: закриті угоди та журнал</summary>
  <div class="fx-scroll"><table class="fx-table" id="s2a-closed"><thead><tr><th>#</th><th>Крос</th><th>Напрям</th><th>Вхід</th><th>Вихід</th><th>Причина</th><th>Пункти</th><th>Нетто, USD</th><th>Відкрито (Київ)</th><th>Закрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <ul class="fx-events" id="s2a-events"></ul></details>
</section>

<section class="fx-mod fx-strategy fx-s2" id="fx-s2b" aria-labelledby="fx-s2b-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Стратегія №2 · Б</span><h2 id="fx-s2b-title">Б «Парний арбітраж Z-score», H1</h2></div>
    <span class="fx-status" id="s2b-status">—</span>
  </div>
  <p class="fx-rules">EUR/USD ÷ GBP/USD та AUD/USD ÷ NZD/USD · H1 · Z-score відношення на 100 барах · вхід при |Z| ≥ 2 і |ρ| ≥ 0,8 · Z &gt; +2: продаж першої пари + купівля другої; Z &lt; −2: навпаки · тейк, коли Z повертається до ≤ 0,5 (або ≥ −0,5) · аварійний стоп |Z| ≥ 3,5 або збиток зв'язки 1 USD · вихід при |ρ| &lt; 0,6 · часовий стоп 36 год · депозит 100 USD, кожна нога 0,01 лота · денний стоп −2 USD · 3 збитки поспіль — пауза до наступного дня · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-s2b"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-s2b-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-s2b-log"></ul></details></div>
  <div class="fx-kpis2">
    <div class="fx-kpi"><dt>Баланс / еквіті</dt><dd id="s2b-equity">—</dd><small id="s2b-lot">0.01 лота на кожну ногу</small></div>
    <div class="fx-kpi"><dt>Відкрито зв'язок</dt><dd id="s2b-nopen">—</dd><small id="s2b-float">—</small></div>
    <div class="fx-kpi"><dt>Закрито</dt><dd id="s2b-nclosed">—</dd><small id="s2b-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="s2b-real">—</dd><small id="s2b-day">—</small></div>
  </div>
  <div class="fx-scroll"><table class="fx-table" id="s2b-links"><thead><tr><th>Зв'язка</th><th>Ціна 1</th><th>Ціна 2</th><th>Відношення</th><th>Z-score</th><th>Кореляція ρ</th><th>Стан</th><th>Причина</th></tr></thead><tbody><tr><td colspan="8" class="fx-muted">Завантаження…</td></tr></tbody></table></div>
  <div class="fx-scroll fx-mt"><table class="fx-table" id="s2b-open"><thead><tr><th>#</th><th>Зв'язка</th><th>Ноги</th><th>Лот</th><th>Вхід 1</th><th>Вхід 2</th><th>Z входу</th><th>Z зараз</th><th>ρ зараз</th><th>USD</th><th>Годин</th><th>Відкрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <details class="fx-s2-det"><summary>Б: закриті зв'язки та журнал</summary>
  <div class="fx-scroll"><table class="fx-table" id="s2b-closed"><thead><tr><th>#</th><th>Зв'язка</th><th>Ноги</th><th>Z входу</th><th>Z виходу</th><th>Причина</th><th>Нетто, USD</th><th>Відкрито (Київ)</th><th>Закрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <ul class="fx-events" id="s2b-events"></ul></details>
</section>

<section class="fx-mod fx-strategy fx-s2 fx-scalp" id="fx-scalp" aria-labelledby="fx-scalp-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Скальпінг · основна</span><h2 id="fx-scalp-title">«Трендовий відкат M5» (Raschke + Brooks + VWAP)</h2></div>
    <span class="fx-status" id="sc-status">—</span>
  </div>
  <p class="fx-rules">EUR/USD, GBP/USD, USD/JPY · M5, напрямок дня M15 · M15: ціна вище EMA 50 і вище сесійного VWAP, EMA 50 вгору → лише купівлі (продаж дзеркально) · імпульс M5: ADX(14) &gt; 25 · лише перший відкат до EMA 20 · тригер: свічка в бік тренду біля свого екстремуму або пін-бар у зоні EMA 20 / VWAP · вхід buy/sell-stop на 1 п. за екстремум тригерної свічки, ордер діє 3 свічки · другий вхід після вибитого першого, якщо структура жива, протягом 3 свічок · стоп за екстремум відкату · тейк: попередній екстремум імпульсу, а якщо він ближче 5 п. — половина середнього розміру свічок імпульсу · часовий стоп 7 свічок без руху на користь · хаос: ATR M5 &gt; 2 × медіана 20 днів — пропуск · сесії за Києвом 10:15–12:00 і 15:00–18:00 · без входів у ролловер 23:00–01:00, у п'ятницю після 19:00 і ±15 хв від червоних новин · депозит 100 USD, лот 0,01 фіксовано · денний стоп −2 USD · до 6 угод на день разом із запасною · 3 збитки поспіль — пауза до завтра · тижневий ліміт −5 USD · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-scalp"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-scalp-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-scalp-log"></ul></details></div>
  <div class="fx-kpis2">
    <div class="fx-kpi"><dt>Баланс / еквіті</dt><dd id="sc-equity">—</dd><small id="sc-lot">лот 0.01 фіксовано · спільний рахунок із запасною</small></div>
    <div class="fx-kpi"><dt>Відкрито / ордери</dt><dd id="sc-nopen">—</dd><small id="sc-float">—</small></div>
    <div class="fx-kpi"><dt>Закрито (основна)</dt><dd id="sc-nclosed">—</dd><small id="sc-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="sc-real">—</dd><small id="sc-day">—</small></div>
  </div>
  <div class="fx-scroll"><table class="fx-table" id="sc-pairs"><thead><tr><th>Пара</th><th>Ціна</th><th>EMA 20 M5</th><th>ADX(14) M5</th><th>EMA 50 M15</th><th>VWAP</th><th>Напрям M15</th><th>Відкатів</th><th>Сесія</th><th>Стан</th><th>Причина</th></tr></thead><tbody><tr><td colspan="11" class="fx-muted">Завантаження…</td></tr></tbody></table></div>
  <div class="fx-scroll fx-mt"><table class="fx-table" id="sc-open"><thead><tr><th>#</th><th>Стратегія</th><th>Пара</th><th>Напрям</th><th>Стан</th><th>Лот</th><th>Вхід / рівень</th><th>SL</th><th>TP</th><th>Ціна</th><th>Пункти</th><th>USD</th><th>Свічок</th><th>Час (Київ)</th></tr></thead><tbody></tbody></table></div>
  <details class="fx-s2-det"><summary>Скальпінг: закриті угоди та журнал</summary>
  <div class="fx-scroll"><table class="fx-table" id="sc-closed"><thead><tr><th>#</th><th>Стратегія</th><th>Пара</th><th>Напрям</th><th>Вхід</th><th>Вихід</th><th>Причина</th><th>Пункти</th><th>Нетто, USD</th><th>Відкрито (Київ)</th><th>Закрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <ul class="fx-events" id="sc-events"></ul></details>
</section>

<section class="fx-mod fx-strategy fx-s2 fx-scalp" id="fx-scalp-asia" aria-labelledby="fx-scalp-asia-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Скальпінг · запасна</span><h2 id="fx-scalp-asia-title">«Азійський діапазон» (AUD/USD, USD/JPY, 02:00–09:00)</h2></div>
    <span class="fx-status" id="sa-status">—</span>
  </div>
  <p class="fx-rules">AUD/USD, USD/JPY · азійська сесія 02:00–09:00 за Києвом · флет: ADX(14) M15 &lt; 20 і годинний діапазон &lt; 15 п. · Боллінджер (20, 2) M5: фейд від зовнішньої смуги при RSI(14) &gt; 70 / &lt; 30, тригер — свічка розвороту з поверненням усередину смуг · вхід на закритті тригерної свічки · ціль — середня лінія · стоп 1,25×ATR за екстремум · якщо свічка закрилась за межами азійського діапазону більш ніж на 0,25×ATR — фейди до кінця сесії вимкнено · депозит 100 USD, лот 0,01 · спільні ліміти зі скальпінгом · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-scalp_asia"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-scalp_asia-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-scalp_asia-log"></ul></details></div>
  <div class="fx-kpis2">
    <div class="fx-kpi"><dt>Закрито (запасна)</dt><dd id="sa-nclosed">—</dd><small id="sa-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="sa-real">—</dd><small>після спреду</small></div>
    <div class="fx-kpi"><dt>Сьогодні угод</dt><dd id="sa-today">—</dd><small>разом з основною, ліміт 6</small></div>
    <div class="fx-kpi"><dt>Остання свічка M5</dt><dd class="fx-kpi-time" id="sa-bar">—</dd><small id="sa-cron">—</small></div>
  </div>
  <div class="fx-scroll"><table class="fx-table" id="sa-pairs"><thead><tr><th>Пара</th><th>Ціна</th><th>BB низ</th><th>BB середня</th><th>BB верх</th><th>RSI(14)</th><th>ADX(14) M15</th><th>Годинний діапазон, п.</th><th>Прорив</th><th>Стан</th><th>Причина</th></tr></thead><tbody><tr><td colspan="11" class="fx-muted">Завантаження…</td></tr></tbody></table></div>
</section>


<section class="fx-mod fx-strategy fx-s2" id="fx-sma" aria-labelledby="fx-sma-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Нова стратегія</span><h2 id="fx-sma-title">«Ціна − SMA», фільтр увімкнено</h2></div>
    <span class="fx-status" id="sma-status">—</span>
  </div>
  <p class="fx-rules">EUR/USD · H1 · EA SMA2 · різниця «ціна − SMA» у пунктах, PeriodM 10, PeriodN 170 · вхід у 7% екстремумів розподілу, вихід від 40% · фільтр увімкнено: купівля лише якщо відкриття поточного бару вище відкриття 10 барів тому, продаж лише якщо нижче · режим автора: нова позиція 0,01 на кожному новому барі H1, поки сигнал відкриття діє, без обмеження кількості · сигнал закриття закриває всі позиції цього напряму · депозит 100 USD, лот 0,01 фіксовано · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-sma"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-sma-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-sma-log"></ul></details></div>
  <div class="fx-kpis2">
    <div class="fx-kpi"><dt>Баланс</dt><dd id="sma-equity">—</dd><small id="sma-lot">старт 100 USD · лот 0.01 фіксовано</small></div>
    <div class="fx-kpi"><dt>Відкритих позицій</dt><dd id="sma-nopen">—</dd><small id="sma-float">—</small></div>
    <div class="fx-kpi"><dt>Закритих угод</dt><dd id="sma-nclosed">—</dd><small id="sma-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="sma-real">—</dd><small id="sma-bar">—</small></div>
  </div>
  <div class="fx-scroll fx-mt"><table class="fx-table" id="sma-open"><thead><tr><th>#</th><th>Напрям</th><th>Лот</th><th>Вхід</th><th>Ціна</th><th>USD</th><th>Відкрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <details class="fx-s2-det"><summary>«Ціна − SMA»: закриті угоди та журнал</summary>
  <div class="fx-scroll"><table class="fx-table" id="sma-closed"><thead><tr><th>#</th><th>Напрям</th><th>Вхід</th><th>Вихід</th><th>Причина</th><th>Нетто, USD</th><th>Відкрито (Київ)</th><th>Закрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <ul class="fx-events" id="sma-events"></ul></details>
</section>

<section class="fx-mod fx-strategy fx-s2" id="fx-dbb" aria-labelledby="fx-dbb-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Нова стратегія</span><h2 id="fx-dbb-title">Double Bollinger, як у коді</h2></div>
    <span class="fx-status" id="dbb-status">—</span>
  </div>
  <p class="fx-rules">EUR/USD · D1 від 17:00 Нью-Йорк · BB 20, зовнішні 2σ, внутрішні 1σ · напрям як у коді DBB.mq5: пробій зовнішньої смуги вгору — купівля, вниз — продаж; між смугами вище внутрішньої верхньої — продаж, нижче внутрішньої нижньої — купівля · перевірка на відкритті нового дня, одна позиція · SL і TP = 2 × ATR(14) Уайлдера · депозит 100 USD, лот 0,01 фіксовано · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-dbb"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-dbb-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-dbb-log"></ul></details></div>
  <div class="fx-kpis2">
    <div class="fx-kpi"><dt>Баланс</dt><dd id="dbb-equity">—</dd><small>старт 100 USD · лот 0.01 фіксовано</small></div>
    <div class="fx-kpi"><dt>Позиція</dt><dd id="dbb-nopen">—</dd><small id="dbb-float">—</small></div>
    <div class="fx-kpi"><dt>Закритих угод</dt><dd id="dbb-nclosed">—</dd><small id="dbb-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="dbb-real">—</dd><small id="dbb-day">—</small></div>
  </div>
  <div class="fx-scroll fx-mt"><table class="fx-table" id="dbb-open"><thead><tr><th>#</th><th>Напрям</th><th>Лот</th><th>Вхід</th><th>SL</th><th>TP</th><th>Ціна</th><th>USD</th><th>Відкрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <details class="fx-s2-det"><summary>Double Bollinger: закриті угоди та журнал</summary>
  <div class="fx-scroll"><table class="fx-table" id="dbb-closed"><thead><tr><th>#</th><th>Напрям</th><th>Вхід</th><th>Вихід</th><th>Причина</th><th>Нетто, USD</th><th>Відкрито (Київ)</th><th>Закрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <ul class="fx-events" id="dbb-events"></ul></details>
</section>


<section class="fx-mod fx-strategy fx-s2" id="fx-asian" aria-labelledby="fx-asian-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Нова стратегія</span><h2 id="fx-asian-title">Asian Breakout</h2></div>
    <span class="fx-status" id="asian-status">—</span>
  </div>
  <p class="fx-rules">XAU/USD і GBP/USD · M15 · пробій азійського боксу 23:00–03:00 UTC у бік SMA50: buy stop або sell stop на 10 пунктів за межею боксу, SL за протилежною межею, TP = 1,3 × ризик · о 13:00 UTC позиції закриваються, відкладені ордери скасовуються · один ордер на сесію на символ · один баланс 100 USD на всю стратегію · лот 0,01 · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-asian"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-asian-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-asian-log"></ul></details></div>
  <div class="fx-kpis2">
    <div class="fx-kpi"><dt>Баланс</dt><dd id="asian-equity">—</dd><small id="asian-lot">старт 100 USD · лот 0.01</small></div>
    <div class="fx-kpi"><dt>Відкритих позицій</dt><dd id="asian-nopen">—</dd><small id="asian-float">—</small></div>
    <div class="fx-kpi"><dt>Закритих угод</dt><dd id="asian-nclosed">—</dd><small id="asian-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="asian-real">—</dd><small id="asian-bar">—</small></div>
  </div>
  <div class="fx-scroll fx-mt"><table class="fx-table" id="asian-open"><thead><tr><th>#</th><th>Символ</th><th>Напрям</th><th>Стан</th><th>Лот</th><th>Вхід</th><th>SL</th><th>TP</th><th>Ціна</th><th>USD</th><th>Час (Київ)</th></tr></thead><tbody></tbody></table></div>
  <details class="fx-s2-det"><summary>Asian Breakout: закриті угоди та журнал</summary>
  <div class="fx-scroll"><table class="fx-table" id="asian-closed"><thead><tr><th>#</th><th>Символ</th><th>Напрям</th><th>Вхід</th><th>Вихід</th><th>Причина</th><th>Нетто, USD</th><th>Відкрито (Київ)</th><th>Закрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <ul class="fx-events" id="asian-events"></ul></details>
</section>


<section class="fx-mod fx-strategy fx-s2" id="fx-fxco" aria-labelledby="fx-fxco-title">
  <div class="fx-mod-head">
    <div><span class="fx-tag">Нова стратегія</span><h2 id="fx-fxco-title">Сигнали FX.co, фіксовані правила</h2></div>
    <span class="fx-status" id="fxco-status">—</span>
  </div>
  <p class="fx-rules">Сигнали <a href="https://www.fx.co/ru/signals" target="_blank" rel="noopener">fx.co/ru/signals</a>: валютні пари, Bitcoin і Litecoin · відкладений Buy Stop / Sell Stop діє, доки не спрацює · сигнал пропускається, якщо ризик (відстань від входу до SL + спред) × розмір понад 10% балансу · показано спільний рахунок, старт 100 USD · розмір — мінімальний лот 0.01 RoboForex MT4 Standard і ECN · лише паперова торгівля.</p>
  <div class="fx-learn" id="learn-fxco"><span class="fx-learn-ico" aria-hidden="true">⟳</span><span id="learn-fxco-txt">Навчання: ще не виконувалось</span><details class="fx-learn-log"><summary>журнал</summary><ul class="fx-events" id="learn-fxco-log"></ul></details></div>
  <div class="fx-kpis2">
    <div class="fx-kpi"><dt>Баланс</dt><dd id="fxco-equity">—</dd><small id="fxco-lot">спільний рахунок · старт 100 USD · лот 0.01</small></div>
    <div class="fx-kpi"><dt>Відкритих позицій</dt><dd id="fxco-nopen">—</dd><small id="fxco-float">—</small></div>
    <div class="fx-kpi"><dt>Закритих угод</dt><dd id="fxco-nclosed">—</dd><small id="fxco-wl">—</small></div>
    <div class="fx-kpi"><dt>Реалізовано, нетто</dt><dd id="fxco-real">—</dd><small id="fxco-bar">—</small></div>
  </div>
  <p class="fx-muted" id="fxco-fetch"></p>
  <div class="fx-scroll fx-mt"><table class="fx-table" id="fxco-open"><thead><tr><th>#</th><th>Інструмент</th><th>Напрям</th><th>Стан</th><th>Розмір</th><th>Вхід</th><th>SL</th><th>TP</th><th>Ціна</th><th>USD</th><th>Час (Київ)</th></tr></thead><tbody></tbody></table></div>
  <details class="fx-s2-det"><summary>Сигнали FX.co: закриті угоди, пропущені сигнали та журнал</summary>
  <div class="fx-scroll"><table class="fx-table" id="fxco-closed"><thead><tr><th>Інструмент</th><th>Ордер</th><th>Вхід</th><th>Вихід</th><th>Причина</th><th>Нетто, USD</th><th>Закрито (Київ)</th></tr></thead><tbody></tbody></table></div>
  <div class="fx-scroll fx-mt"><table class="fx-table" id="fxco-skipped"><thead><tr><th>Інструмент</th><th>Ордер</th><th>Опубліковано (Київ)</th><th>Спільний рахунок: причина пропуску</th><th>Ризик, USD</th><th>Баланс до сигналу</th></tr></thead><tbody></tbody></table></div>
  <ul class="fx-events" id="fxco-events"></ul></details>
</section>

<details class="fx-mod fx-tech">
<summary><span>Скальпінг і навчання: перевірка на історії та трактування правил</span><small>технічний модуль</small></summary>
<div class="fx-mod-body fx-help">
<div class="fx-scroll"><table class="fx-table"><thead><tr><th>Стратегія</th><th>Період</th><th>Угод</th><th>Прибуткових</th><th>Вінрейт</th><th>Без спреду, USD</th><th>Спред, USD</th><th>Нетто, USD</th></tr></thead><tbody>
<tr><td>«Трендовий відкат M5», 0.01 лота</td><td>05.10–24.12.2026 (M5 після розігріву індикаторів; зі святковою паузою 24.12)</td><td>48</td><td>21</td><td>43.8%</td><td>−1.54</td><td>−1.89</td><td class="fx-neg">−3.43</td></tr>
<tr><td>«Трендовий відкат M5», без святкової паузи</td><td>05.10–24.12.2026</td><td>49</td><td>22</td><td>44.9%</td><td>−0.74</td><td>−1.95</td><td class="fx-neg">−2.69</td></tr>
<tr><td>Запасна «Азійський діапазон», 0.01 лота</td><td>05.10–24.12.2026</td><td>2</td><td>2</td><td>100%</td><td>+1.17</td><td>−0.05</td><td class="fx-pos">+1.12</td></tr>
</tbody></table></div>
<ul>
<li><b>Лот:</b> скальпінг і запасна — депозит 100 USD і 0,01 лота фіксовано. Поточна стратегія «Повернення до середнього на кросах» далі рахує обсяг від ризику 0,5%.</li>
<li><b>VWAP:</b> обсяг не використовується, тому сесійний VWAP — незважене накопичувальне середнє типової ціни (H+L+C)/3 від 10:00 за Києвом з перезапуском о 15:00.</li>
<li><b>Напрямок дня:</b> остання завершена свічка M15: закриття вище EMA 50 і вище VWAP, EMA 50 вище, ніж на попередній свічці M15 — лише купівлі; дзеркально для продажу.</li>
<li><b>Відкат:</b> відлік відкатів починається, коли напрямок дня M15 змінюється. Відкат — дотик EMA 20 тінню; відкат завершується, коли свічка закривається за EMA 20 у бік тренду і далі за екстремум попередньої свічки. Торгується лише відкат №1.</li>
<li><b>Тригер:</b> свічка в бік тренду, що закрилась у межах 25% діапазону від свого екстремуму, або пін-бар (тінь відмови ≥ 60% діапазону, тіло ≤ 35%). Зона: тінь торкається EMA 20, або VWAP, якщо він не далі 0,5×ATR від EMA 20.</li>
<li><b>Ордер:</b> buy-stop на 1 п. вище максимуму тригерної свічки (sell-stop дзеркально), діє 3 наступні свічки M5. Стоп — екстремум відкату. Якщо в одній свічці зачеплено SL і TP, зараховується SL.</li>
<li><b>Другий вхід:</b> якщо перший вхід закрито стопом, протягом 3 свічок M5 дозволено ще один тригер у той самий бік, якщо напрямок дня M15 не змінився. Третьої спроби немає.</li>
<li><b>Часовий стоп:</b> через 7 свічок M5, якщо ціна жодного разу не пройшла 1 п. на користь; якщо рух на користь був, вихід через 8 свічок.</li>
<li><b>Час:</b> зимовий розклад за Києвом; перші 15 хв Лондона (10:00–10:15) пропускаються. Червоні новини — події High у Forex Factory по валютах пари, ±15 хв. Якщо календар недоступний, нові входи не відкриваються.</li>
<li><b>Ліміти:</b> денний стоп −2R при фіксованому лоті пораховано як −2,00 USD реалізованого результату за київський день, бо R (відстань до стопа) в кожній угоді різна. Тижневий ліміт −5 USD. Ліміти спільні для основної та запасної.</li>
<li><b>Витрати:</b> віднімається спред: EUR/USD 0,3, GBP/USD 0,6, AUD/USD 0,8 п. (раніше виміряні медіани Dukascopy), USD/JPY 0,4 п. (медіана Dukascopy за вибіркові дні). Комісія не врахована — безкоштовних даних про комісію немає. Своп для скальпінгу не нараховується (угоди внутрішньоденні).</li>
<li><b>Святкова пауза:</b> прибрана 25.12.2026. Скальпінг (основна і запасна) може відкривати нові входи щодня, зокрема з 24.12.2026 до 02.01.2027. Вихідні, п'ятниця після 19:00 і ролловер 23:00–01:00 лишаються як у правилах стратегії.</li>
<li><b>Навчання:</b> раз на київську добу, на хостингу через forecasts/cron.php. Кожна стратегія оцінює свої закриті паперові угоди та повтор останньої історії, збереженої на хостингу. Параметри змінюються лише в межах діапазонів, записаних у правилах самої стратегії, і лише в суворіший бік; зміна приймається, якщо нетто на історії краще щонайменше на 0,50 USD і лишається щонайменше половина угод. Раз на місяць переглядаються блоки «пара + години» (3-годинні блоки за Києвом): нижні 20% блоків (щонайменше 5 угод, від'ємний нетто) вимикаються для нових входів до наступного місячного перегляду. Менше 20 оцінених угод — нічого не змінюється. Логіка входу й виходу не змінюється, нові стратегії не створюються. У «Повернення до середнього на кросах» правила задають окремі значення, а не діапазони, тому навчання може лише вимикати збиткові блоки.</li>
</ul>
<p>Це лише симуляція, реальні ордери не виставляються. Минулі результати не гарантують майбутніх.</p>
</div>
</details>

<details class="fx-mod fx-tech">
<summary><span>Стратегія №2: перевірка на історії та трактування правил</span><small>технічний модуль</small></summary>
<div class="fx-mod-body fx-help">
<div class="fx-scroll"><table class="fx-table"><thead><tr><th>Стратегія</th><th>Період</th><th>Угод</th><th>Прибуткових</th><th>Вінрейт</th><th>Без спреду, USD</th><th>Спред, USD</th><th>Нетто, USD</th></tr></thead><tbody>
<tr><td>А «Коридор», 0.01 лота</td><td>02.10–24.12.2026 (уся доступна історія M15)</td><td>18</td><td>8</td><td>44.4%</td><td>−1.86</td><td>−1.67</td><td class="fx-neg">−3.53</td></tr>
<tr><td>Б Z-score, 0.01 лота на ногу</td><td>02.10–24.12.2026</td><td>31</td><td>9</td><td>29.0%</td><td>−13.28</td><td>−3.35</td><td class="fx-neg">−16.63</td></tr>
<tr><td>Б Z-score, 0.01 лота на ногу</td><td>19.04.2024–24.12.2026 (годинна історія)</td><td>500</td><td>181</td><td>36.2%</td><td>−35.59</td><td>−66.68</td><td class="fx-neg">−102.27</td></tr>
</tbody></table></div>
<ul>
<li><b>Лот:</b> А і Б — депозит 100 USD і 0,01 лота на інструмент (Б: 0,01 на кожну ногу). Відсотковий розрахунок лота і балансування ніг за ATR з опису не застосовуються. Поточна стратегія «Повернення до середнього на кросах» не змінена і далі рахує обсяг від ризику 0,5% еквіті.</li>
<li><b>А, режим:</b> ADX(14) останньої завершеної свічки H4 &lt; 25; EMA 200 пласка, якщо |EMA[t] − EMA[t−3]| &lt; 0,10 × ATR(14) H4.</li>
<li><b>А, сигнал:</b> прокол зовнішньої смуги тінню на свічці-тригері або в межах 3 попередніх свічок, RSI(14) на свічці проколу &gt; 70 (продаж) або &lt; 30 (купівля). Пін-бар: тінь відмови ≥ 60% діапазону, ≥ 2 тіл, тіло ≤ 35% діапазону, тінь за смугою, закриття всередині смуг. Поглинання: тіло повністю перекриває попереднє і більше за нього, напрям до середньої, закриття всередині смуг. Вхід — ціна закриття свічки-тригера.</li>
<li><b>А, вихід:</b> стоп 1,5 × ATR(14) M15 за мінімум/максимум свічки-тригера; тейк — середня лінія на свічці-тригері; через 10 свічок вихід закриттям. Якщо в одній свічці SL і TP — SL.</li>
<li><b>А, час і новини:</b> сесії за Києвом, початок включно, кінець виключно; ролловер 23:00–01:00 без входів. Червоні новини — події High у Forex Factory по валютах кросу, ±30 хв. NFP стосується USD, а ці кроси USD не містять. Якщо календар недоступний, нові входи А не відкриваються. Святкова пауза не вмикалась.</li>
<li><b>Ліміти:</b> денний стоп −2 USD реалізованого результату за київський день і пауза після 3 збиткових угод поспіль до наступного київського дня застосовуються до А і так само до Б, окремо для кожної.</li>
<li><b>Б:</b> стандартне відхилення — генеральне (ділення на 100); кореляція — Пірсона за лог-дохідностями 100 барів H1. Рішення за цінами закриття H1. Своп не враховано (немає безкоштовної історії свопів для цих пар у розрахунку).</li>
</ul>
<p>Лише симуляція. Минулі результати не гарантують майбутніх.</p>
</div>
</details>

<details class="fx-mod fx-tech">
<summary><span>Перевірка на історії (бектест)</span><small>02.10–24.12.2026, 269 угод</small></summary>
<div class="fx-mod-body">
<div class="fx-scroll"><table class="fx-table" id="fx-backtest"><thead><tr><th>Варіант</th><th>Угод</th><th>Прибуткових</th><th>Вінрейт</th><th>Без витрат, USD</th><th>Спред, USD</th><th>Своп, USD</th><th>Нетто, USD</th></tr></thead><tbody>
<tr><td>Спред Dukascopy (медіана), своп IC Markets, фільтр новин</td><td>269</td><td>155</td><td>57.6%</td><td>−5.26</td><td>−9.87</td><td>−0.71</td><td class="fx-neg">−15.85</td></tr>
<tr><td>Без спреду і свопу</td><td>269</td><td>163</td><td>60.6%</td><td>−5.52</td><td>0.00</td><td>0.00</td><td class="fx-neg">−5.52</td></tr>
<tr><td>Без фільтра ADX (для порівняння)</td><td>561</td><td>337</td><td>60.1%</td><td>−2.44</td><td>−7.41</td><td>−1.31</td><td class="fx-neg">−11.16</td></tr>
</tbody></table></div>
<p class="fx-note">Депозит 100 USD, ризик 0,5% поточного еквіті. Дані: 15-хвилинні та годинні котирування RoboForex. Спред: медіана різниці ask−bid хвилинних свічок Dukascopy за вибіркові дні вересня–грудня 2026 (EUR/GBP 0.6, EUR/CHF 0.9, AUD/CAD 1.8, AUD/NZD 1.8 пункта). Своп: опубліковані пункти IC Markets, нарахування о 17:00 за Нью-Йорком, у середу потрійний. Новини: рішення центробанків (interestratedecision.com) та дати виходу інфляції (macrodates.com, ONS, FSO, Stats NZ), ±15 хв. На історії стратегія збиткова навіть без витрат.</p>
</div>
</details>

<details class="fx-mod fx-tech">
<summary><span>Рішення центробанків та інфляція (календар)</span><small id="fx-news-src"></small></summary>
<div class="fx-mod-body"><ul class="fx-events" id="fx-news-list"></ul></div>
</details>

<details class="fx-mod fx-tech">
<summary><span>Журнал подій</span></summary>
<div class="fx-mod-body"><ul class="fx-events" id="fx-events"></ul></div>
</details>

<details class="fx-mod fx-tech">
<summary><span>Правила стратегії та детерміновані трактування</span><small>технічний модуль</small></summary>
<div class="fx-mod-body fx-help">
<p>Дані: котирування RoboForex — 15-хвилинні для EURGBP, EURCHF, AUDCAD, AUDNZD і годинні для них та для GBPUSD, USDCHF, USDCAD, NZDUSD (перерахунок у USD). Свічки H4 складаються з годинних за межами 00, 04, 08, 12, 16, 20 UTC. Рішення приймаються лише на завершених свічках M15; пропущені свічки відтворюються по порядку на хостингу (forecasts/cron.php), тому входи, SL, TP і вихід через 30 свічок виконуються і без відкритої сторінки.</p>
<ul>
<li><b>Боллінджер (50, 2):</b> середня — SMA 50 закриттів M15, смуги — ±2 стандартних відхилення, розрахованих як генеральна сукупність (ділення на 50).</li>
<li><b>Вхід:</b> свічка M15 закрилась нижче нижньої смуги, а одразу наступна закрилась усередині смуг — купівля; свічка закрилась вище верхньої, а наступна повернулась усередину — продаж. Вхід — на відкритті свічки після свічки повернення.</li>
<li><b>Фільтр тренду:</b> ADX(14) за Уайлдером на останній завершеній свічці H4 на момент сигналу має бути нижче 25.</li>
<li><b>Стоп:</b> 2 × ATR(14) за Уайлдером на M15 на свічці повернення, від ціни входу.</li>
<li><b>Тейк:</b> значення середньої лінії Боллінджера на свічці повернення, зафіксоване на момент входу. Якщо середня лінія вже по інший бік від ціни входу — пропуск.</li>
<li><b>Час утримання:</b> якщо за 30 свічок M15 після входу не спрацював SL чи TP, угода закривається за ціною закриття 30-ї свічки. Якщо в одній свічці зачеплено і SL, і TP, зараховується SL. При розриві через рівень вихід за ціною відкриття.</li>
<li><b>Опівніч:</b> нові входи не відкриваються з 23:30 до 00:30 за Києвом.</li>
<li><b>Новини:</b> рішення центробанків і вихід інфляції (CPI) по EUR, GBP, CHF, AUD, NZD, CAD з безкоштовного тижневого календаря Forex Factory, будь-якої важливості; протоколи, виступи та очікування інфляції не враховуються. Входи блокуються за 15 хвилин до і 15 хвилин після події по валютах пари. Якщо календар недоступний або старіший за 6 годин, нові входи не відкриваються.</li>
<li><b>Розмір позиції:</b> ризик 0,5% поточного еквіті (старт 100 USD) ділиться на відстань до стопа. Сумарно не більше 3 відкритих угод (1,5%). Одна угода по парі, без усереднення. AUDCAD і AUDNZD одночасно не відкриваються.</li>
<li><b>Витрати:</b> зі результату кожної угоди віднімається спред (медіана Dukascopy) і додається своп за кожну ніч утримання (пункти IC Markets). Плаваючий результат відкритих угод показаний після спреду.</li>
</ul>
<p>Це лише симуляція, реальні ордери не виставляються. Минулі результати не гарантують майбутніх.</p>
</div>
</details>

<script src="/admin/forex.js?v=<?=$h($v('forex.js'))?>"></script>
</main></body></html>
