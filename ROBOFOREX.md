# RoboForex market data for the portal Forex strategies

The current bets.pp.ua paper strategies are in `api/src/`:

- ForexBasketV1.php — «Повернення до середнього на кросах»
- ForexStrat2V1.php — Стратегія №2 А «Коридор» and Б «Парний арбітраж»
- ForexScalpV1.php — скальпінг M5
- ForexExtraV1.php — «Ціна − SMA» and Double Bollinger
- ForexAsianV1.php — Asian Breakout (XAUUSD, GBPUSD)
- ForexFxcoV1.php — «Сигнали FX.co» (signals stay from https://www.fx.co/ru/signals)
- ForexLearnV1.php — daily learning
- ForexRoboV1.php — RoboForex public feed client

Quotes: `https://price.rbtech.pro/prime/md` (bid/ask, no login).
Candles: `https://price.rbtech.pro/prime/{year}/{symbol}/{M5|M15|H1}/b?jsonp=jsonp1&from=&to=`.
Bar index counts from 31 Dec 22:00 UTC of the previous year (feed offset UTC+2).

#Bitcoin maps to BTCUSD and #Litecoin to LTCUSD for prices only.
News calendar stays Forex Factory. Fixed spread assumptions are unchanged.
USDRUB and USDINR are not available as live candles in this public feed.

`src/ForexSignalsV1.php` is the older daily ECB simulation and is unchanged.

The separate GitHub Actions schedule that stepped «Повернення до середнього на кросах» every 15 minutes, and its runner `bin/forex_robo.php`, are removed. The strategy itself stays in `api/src/ForexBasketV1.php`: the portal cron `api/cron/forex.php` still runs it on bets.pp.ua.

Runtime state stays under `storage/private/forex/` and is gitignored. Do not commit it.

## Where BETS gets RoboForex prices

bets.pp.ua reads RoboForex directly. The admin price endpoint `portal-admin/forex_prices.php` requests `https://price.rbtech.pro/prime/md` and caches the result for 25 seconds; the open Forex page asks that endpoint every 30 seconds. The strategy cron reads RoboForex candles itself.

GitHub is not a timely price source for BETS:

- A scheduled workflow cannot run more often than every 5 minutes, and GitHub may delay or skip scheduled runs.
- A file committed to the repository stays unchanged until a workflow writes it again, and `raw.githubusercontent.com` caches responses.
- The portal does not read this repository.

So this repository stores the code. It does not publish live quotes.
