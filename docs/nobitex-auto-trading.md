# Nobitex alert execution

## Sizing and scope

Default allocation is 5% of **free USDT in the margin wallet**. Planned notional
equals this collateral budget times the selected integer leverage (1–10). Market
and account delegation limits must support the requested leverage; it is never
silently reduced. Quantity is rounded down to the market step. No wallet transfers
or withdrawal endpoints are implemented.

Only fresh confirmed Nobitex or Binance strategy entry alerts with an explicit trade plan
are eligible. Preliminary alerts, cancellations, test notifications, chart-only
patterns, other exchanges and alerts predating activation are excluded. The first
take-profit is used for a full position exit. Entry is a limit order at the alert's
planned entry/reference price. Unfilled remainder is cancelled after 120 seconds;
on partial fill the remainder is cancelled before protecting the filled position.
Rounded orders below exchange minimums or exceeding allocation are not submitted.

## Entry eligibility and Binance to Nobitex routing

All execution remains on Nobitex. The source exchange remains recorded on the
intent. Both native Nobitex and Binance strategy alerts must pass an absolute
entry-price deviation limit of 0.5 percent at issuance. Immediately before order
submission, check the rounded entry again against a fresh executable Nobitex
ask (buy) or bid (sell). A failed check creates a SKIPPED intent without sending
an order. A failed Nobitex execution-price check also atomically excludes that
alert's outcome from win-rate calculations. Do not shift the entry/stop/target
to force eligibility. Existing open positions and their exits are not rewritten.

Alerts outside the limit remain visible but are excluded from wins, losses,
pending totals, target-hit rates and the win-rate denominator. Historical outcomes
are checked against their saved alert-time price as well. See
[the Persian rule and worked example](entry-price-guard-fa.md).

## Native exchange OCO for new positions

After entry fills, submit one position-scoped close request with `mode: oco`,
`execution: limit`, `amount` equal to the exact actual position liability,
`price` equal to the first strategy target, `stopPrice` equal to the strategy stop,
and `stopLimitPrice` equal to `trade.stop_loss_limit_price` or the trigger itself.
The official response contains two orders in `orders`: Limit and StopLimit.
Both IDs must be confirmed before a position is shown as OCO protected.
Exchange-native linkage cancels the counterpart as the exit executes.

This is not an atomic entry bracket: OCO is attached after entry fills. On a partial
entry, cancel its remainder before protecting the actual fill. A stop limit can
trigger without filling. On a definitive OCO rejection, request an emergency
position-scoped market close. An ambiguous timeout or malformed response suspends
the intent for manual reconciliation; never blindly repeat a close request.
Only exchange-confirmed closure releases the symbol reservation.

Existing legacy intents retain their recorded stop-market/server-target lifecycle;
upgrading the app never silently replaces existing exchange exit orders.

## Operation

The owner panel shows four independent states: encrypted credentials stored,
connection test passed, scheduler heartbeat recent, and live entries enabled.
Saving credentials/sizing disables new entries and does not require a heartbeat.
Connection testing only reads the margin wallet and active positions; an empty
wallet can pass authentication but cannot fund an entry. Activation requires a
successful test within one hour, scheduler activity within 90 seconds, and explicit
acceptance of live OCO trading. Missing credentials and missing acceptance have
separate messages. The activate/pause actions use saved sizing, never unsaved inputs.

No manual order-price panel is needed: all prices come from the originating alert's
immutable trade snapshot. Exchanges other than Nobitex/Binance, other owners, preliminary/test/cancelled
alerts, old alerts and alerts without a complete plan never create new entries.
Default sizing is 5 percent of free margin USDT times configured leverage.

Run `php trading.php run` under a supervisor, or a server cron every minute invoking
`php trading.php minute`. The latter runs a bounded 55-second loop with five-second
wakeups. Account/API polling still respects quotas. The regular strategy scheduler
must also run to generate alerts. Disabling entries still manages prior positions.

Hourly strategy uploads remain public and independent of exchange credentials;
see [scheduler API guide](strategy-scheduler-fa.md).

The expiring owner setup workflow uses a random lease, a ten-minute endpoint and
sealed-box transport encryption to provision keys directly into the server's
secretbox storage. Exchange credentials are never workflow inputs, repository
files, logs, or returned status values. The setup endpoint cannot activate trading
or submit orders and is removed after setup or expiration. It can install only the
application-specific trading cron while preserving existing crontab entries.

Every intent reserves `(user, symbol)` until exchange-confirmed close/cancellation.
Choosing **Close and archive** requests cancellation of that trade's entry and exit
orders and a position-scoped market close of any remaining liability. The scheduler
keeps it visible while closing, then archives it and releases its reservation after
exchange confirmation. Interrupted writes are reconciled by saved order IDs and
client order IDs before any further close. An ambiguous market close is never
blindly repeated. Restoring an archived trade only restores its history; it does
not reopen a position. Previously archived nonterminal trades enter this closing
workflow automatically. Pending settlement and execution blockers are displayed
even when the scheduler heartbeat is healthy.
The exchange is checked for any active position or open order in the base currency
before entry. External/manual orders can still race with these exchange reads;
there is no atomic exchange lock across clients. Avoid another trading bot using
the same account concurrently.

Before each non-idempotent order write, a durable SUBMITTING marker is persisted.
An ambiguous timeout/crash becomes UNKNOWN and suspends new entries for the
account. Review such cases directly in Nobitex; do not clear local records to force
a retry. The private transport never retries writes or exposes response bodies,
credentials or signing headers in public status.

Credentials use sodium secretbox encryption. The 32-byte master key is generated
in protected `data/nobitex-trading.key`; it must be backed up together with the
database. Deployment never uploads local runtime data or replaces this file.

## Official sources checked 2026-12-05

- [Margin API specification](https://apidocs.nobitex.ir/openapi/margin_trade.yaml)
  — entry, position state, close, delegation limits and liability semantics.
- [Spot/order API specification](https://apidocs.nobitex.ir/openapi/spot_trade.yaml)
  — order state, clientOrderId and cancellation confirmation.
- [Wallet API specification](https://apidocs.nobitex.ir/openapi/user_data.yaml)
  — margin wallet `balance - blocked`.
- [API key guide](https://apidocs.nobitex.ir/api_key/api-key-guide)
  — Ed25519 signature over timestamp + method + full path + exact body.

## Validation

`php tests/nobitex-trading.php` and `php tests/nobitex-auto-trader.php` and `php tests/nobitex-oco.php` use isolated
SQLite databases, synthetic keys and injected transports. They do not place real
orders. Sodium must be enabled. Full PHP suites and deployment tests also apply.
