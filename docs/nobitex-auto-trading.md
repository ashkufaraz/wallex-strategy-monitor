# Nobitex alert execution

## Sizing and scope

Default allocation is 5% of **free USDT in the margin wallet**. Planned notional
equals this collateral budget times the selected integer leverage (1–10). Market
and account delegation limits must support the requested leverage; it is never
silently reduced. Quantity is rounded down to the market step. No wallet transfers
or withdrawal endpoints are implemented.

Only fresh confirmed Nobitex strategy entry alerts with an explicit trade plan
are eligible. Preliminary alerts, cancellations, test notifications, chart-only
patterns, other exchanges and alerts predating activation are excluded. The first
take-profit is used for a full position exit. Entry is a limit order at the alert's
planned entry/reference price. Unfilled remainder is cancelled after 120 seconds;
on partial fill the remainder is cancelled before protecting the filled position.
Rounded orders below exchange minimums or exceeding allocation are not submitted.

## Exit policy: no OCO

After entry fills, submit a position-scoped `stop_market` close at the planned stop.
The first take-profit is stored in the local trade intent and monitored against a
fresh executable exchange bid (long) or ask (short). It is **not a standing native
take-profit order**. At the target, cancel the untriggered stop, confirm cancellation,
reload the actual position and submit a position-scoped market close for its exact
remaining liability. A triggered/partially executed stop has priority. No opposite
entry order is used for closing.

Nobitex reserves liability/assets for outstanding close orders; two independent
full-size native close orders cannot replace OCO safely. There is an unprotected
interval after entry and between cancelling a stop and submitting a target exit.
Market exit price, stop fill price, API availability and server uptime are not
guaranteed. On a definitive native-stop rejection, request an immediate market
close instead. On uncertain transport outcome, never blindly resubmit.

## Operation

Credential saving is separate from live activation. The Save button uses
`save_only` and disables new entries without requiring a scheduler heartbeat.
After saving, test the connection, run the trading scheduler continuously, then
use the separate activation button. Activation still requires a recent account
heartbeat, verified credentials and explicit acknowledgement.

The order editor stores entry, first target, stop trigger and optional
`trade.stop_loss_limit_price` on the strategy for future alerts. With this field,
the position close uses `stop_limit` with the exact filled position liability;
without it the existing `stop_market` behavior is preserved. A stop limit may
trigger without filling. Native stop-limit compatibility has not been verified
against the live exchange in this change. Take profit remains server managed;
simultaneous exchange-side bracket/OCO placement is not implemented.

Hourly strategy uploads are public without authentication and use the same strategy
validation/store as manual uploads, assigned to the designated site owner. See [scheduler API guide](strategy-scheduler-fa.md).
The trading loop must run continuously even when strategy generation is hourly.

1. Sign in as owner. Save a Nobitex public API key and URL-safe Base64 Ed25519
   private seed with READ and TRADE permissions. Withdrawal permission is unneeded.
2. Run the connection test (wallet + active positions; no order is submitted).
3. Ensure the scheduler heartbeat is recent; accept the displayed exit policy and
   explicitly enable real entries. Defaults remain disabled.
4. Existing `cron.php` calls the executor before/among/after normal checks.
   For continuous operation run `php trading.php run` under a process supervisor;
   it wakes every 5 seconds, with polling paced by exchange/account limits.
   Cron-only deployments have longer target detection latency. Native stop remains
   exchange-side after registration, even if the application stops.
5. Disabling entries still manages prior positions and cancels pending entry
   remainder. Credentials cannot be removed/replaced while a trade is unresolved.

Every intent reserves `(user, symbol)` until exchange-confirmed close/cancellation.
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

## Official sources checked 2026-12-02

- [Margin API specification](https://apidocs.nobitex.ir/openapi/margin_trade.yaml)
  — entry, position state, close, delegation limits and liability semantics.
- [Spot/order API specification](https://apidocs.nobitex.ir/openapi/spot_trade.yaml)
  — order state, clientOrderId and cancellation confirmation.
- [Wallet API specification](https://apidocs.nobitex.ir/openapi/user_data.yaml)
  — margin wallet `balance - blocked`.
- [API key guide](https://apidocs.nobitex.ir/api_key/api-key-guide)
  — Ed25519 signature over timestamp + method + full path + exact body.

## Validation

`php tests/nobitex-trading.php` and `php tests/nobitex-auto-trader.php` use isolated
SQLite databases, synthetic keys and injected transports. They do not place real
orders. Sodium must be enabled. Full PHP suites and deployment tests also apply.
