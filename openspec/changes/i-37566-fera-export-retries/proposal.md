# Proposal

## Why

Large hourly batches and rolled-back export checkpoints leave completed orders missing from Fera after rate limits or temporary API failures. Export delivery must preserve confirmed successful steps so bounded queue retries do not repeat durably recorded creations; a product create whose response is lost remains an accepted ambiguous outcome.

## What Changes

- Enqueue at most 25 eligible fulfillment exports across all enabled stores every ten minutes, earliest completed first with fulfillment row ID breaking ties, while retaining store-specific completion delays.
- Remove database transactions around Fera requests in the four export handlers.
- Persist order creation before fulfillment, record fulfillment success only after Fera accepts it, and acknowledge already-completed exports.
- Recover an order-create HTTP 422 reporting an existing external ID only when the response supplies a usable existing Fera order ID; all other validation failures remain failures.
- Persist a newly created product's mapping before its follow-up status update.
- Keep HTTP status, response data, and original transport exceptions available to the consuming application's selective retry policy.

## Capabilities

### New Capabilities

- `fera-export-delivery`: Bounded fulfillment scheduling, durable export checkpoints, duplicate-safe replay, and request transaction boundaries for Fera exports.

### Modified Capabilities

None. Review snapshots and notification capabilities are unchanged.

## Impact

- Package-owned changes in `Cron/EnqueueFulfillmentExports.php`, `etc/crontab.xml`, the four export handlers, and export services/managers as needed; mocked unit tests and package documentation.
- Companion change `i-37566-fera-export-retries` in `budsies-store-m2` adds the `Budsies_Fera` retry adapter against the existing #36996 queue subsystem.
- No new dependencies, schema, queue topology, Admin settings, historical data repair, or live Fera test requests. The package remains independent of `Budsies_MessageQueue`.
- Merge this package before the main repository; update the consuming application's Composer lock only after that merge.
