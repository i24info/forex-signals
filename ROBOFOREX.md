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

Run: `php bin/forex_robo.php`
State is written under `storage/private/forex/` and is gitignored. Do not commit it.

GitHub Actions schedule is every 15 minutes at best, and scheduled runs can be delayed. The portal cron remains the live calculator. A separate Actions state would be a second simulation, not the portal balances.
