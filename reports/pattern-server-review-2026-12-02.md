# Production pattern review - 2026-12-02

Three retained unique mean reversion signals, all QUEUED_EXISTING_ALERT_CHANNEL:
- Binance BTCUSDT: 2026-11-25 17:45 Tehran
- Nobitex BTCUSDT: 2026-11-25 18:30 Tehran
- Binance XAUTUSDT: 2026-12-01 05:15 Tehran

No completed breakout/retest signals in durable counters across four markets. Recent observations contain initial breakouts but incomplete or invalidated retests. Queue registration does not establish device receipt.

Detailed audit retained 215 observations covering about 2.2 hours, subject to a 500-row and 32 MiB cap. Durable monitoring counters start November 23/24; these records cannot prove continuous operation over all preceding weeks.

Observed failures: Binance proxy timeout and request budget exhaustion, late candle publication, revised closed candles, and no-trade gaps. Nobitex XAUT had only 64 consecutive valid candles versus 72/98 required. Data rejection must not be interpreted as a negative pattern evaluation. Quality checks and pattern thresholds were preserved.

Validation: 46 pattern tests passed including both directions, individual condition rejection, missing/open/revised data, no lookahead, shared alert queue, six concurrent processes, and restart deduplication. PHP suites, notification display/receipt tests and trade rendering passed.
