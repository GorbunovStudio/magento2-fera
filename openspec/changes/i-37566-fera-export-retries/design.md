# Design

## Context

See [proposal.md](proposal.md) for motivation and [the delivery contract](specs/fera-export-delivery/spec.md) for behavior.

The current cron fetches 100 rows per store without ordering. All four export handlers begin one transaction before loading their entity and keep it open through every remote request. Fulfillment writes `exported_at` before its request, and order creation's mapping rolls back when fulfillment fails.

`OrderExporter::pushOrder()` saves `fera_orders` after `OrdersClient::create()` returns. `ProductExporter` saves its mapping after `ProductsClient::create()` returns, but that client performs both POST creation and a PUT status update first. The second request can therefore fail after the remote product exists but before its ID is durable.

The package already retains HTTP status/body/data in `HttpRequestException`, its original Guzzle request exception as `previous`, and connection exceptions under `FeraApiException`. A dropped request can also appear as `HttpRequestException` with null status and a previous Guzzle `RequestException` without a response. Preserve both forms; the consuming application's companion change owns retry classification, including retries after a mid-request drop/timeout. No package dependency on its queue module is needed.

## Goals / Non-Goals

**Goals:** Establish remote-step checkpoints with existing mappings and exported timestamps; keep all Fera requests outside DB transactions; preserve existing eligibility, account/store routing, product updates, and customer synchronization.

**Non-Goals:** New persistent workflow state, exactly-once delivery across arbitrary network/DB crashes, a global account throttle, historical repairs, schema changes, or changes to public method signatures.

## Decisions

### Use one globally ordered collection

In `Cron/EnqueueFulfillmentExports`, first collect enabled store IDs and each store's due threshold using the existing fulfillment delay. Build one collection whose eligibility is the OR of each store ID and its `completed_at` threshold, with the existing completed/not-exported/not-enqueued filters. Order by `main_table.completed_at ASC`, then `main_table.id ASC`, and apply one page size of 25 after all store predicates. Keep `enqueued_at` update and queue publication in the existing per-order transaction. Set the existing cron schedule to `*/10 * * * *`; preserve its group.

This is reuse plus a small query change (cost rungs 2 and 4). A remaining quota inside a store loop is cheaper-looking but cannot provide global completion ordering. Fetching all pending orders to sort in PHP is unnecessary; no `sales_order` join is needed. The sort is completion age, not creation age or due time.

### Keep requests outside transaction scopes and reuse durable checkpoints

Remove the handler-wide transactions from `ExportOrder`, `ExportOrderFulfillment`, `ExportOrderUpdate`, and `ExportProduct`, retaining their logging, exception causes, and request-state cleanup. Do not replace them with a second long-running transaction in a lower-level service.

The existing resource-model save or single-row update commits each isolated checkpoint. If a coherent local operation needs multiple DB writes, wrap only those writes at the top-level handler, completing that scope before a remote request. No explicit transaction is needed around a single isolated update. The cron's local marker/publication transaction is unaffected because it makes no Fera call.

The `ExportOrder` handler returns when the order is already exported, so a completed create becomes a successful no-op instead of an error. The other callers of `OrderExporter::pushOrder()`, the fulfillment handler and the two console commands, already skip mapped orders, so the exporter needs no guard of its own.

For fulfillment, load and honor the existing fulfillment `exported_at` checkpoint. Preserve the current complete-state/completion-time validation for work still needing export. Obtain or create the Fera order mapping, which must now commit before proceeding. Send `fulfill`, then set fulfillment `exported_at` on success only. A failed fulfillment must leave the order mapping intact and its own exported timestamp unset.

This extends the current persistence flow (rungs 2 and 4); it does not introduce a new state machine (rung 5). Merely adding a retry plugin leaves the rollback defect intact and does not meet the checkpoint requirement.

### Recover the one confirmed order-create conflict at the API boundary

Handle `HttpRequestException` specifically around order creation in `Services/ApiClient/OrdersClient::create()`. Require HTTP 422 and the response's external-ID-already-exists validation reason; never infer this case from the formatted exception message. A narrowly identified usable existing order ID is returned through the same successful create result, so `OrderExporter` uses its ordinary mapping save and fulfillment continues normally.

Recognize the reason only in the documented response `message` or `errors.external_id` problem strings: the message identifies "External ID already exists with another order", or the external-ID problem identifies "already exists with another order". Match that semantic phrase case-insensitively, not arbitrary exception text. Additional validation problems do not veto recovery when this conflict is recognized and exactly one usable order ID is present. Without the recognized conflict, a 422 remains a failure even when an order ID appears.

Do not assume an undocumented ID field name. For this one positively identified conflict, collect complete Fera order-ID tokens from the returned response body using the observed case-insensitive `ford_` prefix and an alphanumeric suffix. Preserve the exact returned case. Enforce full token boundaries so malformed or overlong identifiers are not truncated into a valid-looking match; a usable token must fit the existing 64-character mapping column. Deduplicate repeated identical tokens and require exactly one distinct usable order ID; zero, multiple, malformed, or unrepresentable candidates preserve the original exception. Do not accept a customer/product ID, arbitrary numeric ID, or a Magento order number.

This is deliberately a narrow token contract, not a guessed JSON-field fallback list. The semantic conflict reason and single order-ID token together identify the only approved recovery. It does not fetch customer data, introduce an additional remote request, or retry a 422.

**Unconfirmed external contract:** There is no captured 422 body in the repositories, ticket evidence, or available local logs. Fera's [error documentation](https://developers.fera.ai/errors) describes `message` and optional `errors` (attribute to problem-string arrays), but does not identify a field for the existing order ID. The ticket asserts that the ID is supplied and shows `ford_` identifiers; the [Create Order documentation](https://developers.fera.ai/md/reference/private/post-orders.md) shows `fOrd_12ab`, hence case-insensitive prefix recognition. The concrete 422 body's shape is unconfirmed. Tests must label constructed fixtures as synthetic rather than captured evidence. An actual response would confirm compatibility, supply a regression fixture, and allow extraction to be narrowed to an authoritative ID field; it does not change the single-ID-or-fail behavior.

**Identity evidence:** `OrderDataBuilder::buildOrderData()` uses the string representation of `sales_order.entity_id` as `external_id`, not the store-scoped display order number. That entity ID is unique across stores in this Magento installation. `fera_orders.order_id` has a unique constraint, fulfillment references the same sales-order entity, and the main repository does not replace this order external ID. Two stores sharing one Fera account therefore cannot collide through overlapping display order numbers. No extra store/customer lookup is warranted for this flow.

The recovery is a small API-specific addition (rung 4). Extra read requests or new account/store identity storage do not solve a demonstrated collision in this installation and are not added.

### Save product identity before applying post-create status

Keep the existing public `ProductsClientInterface` unchanged. In `ProductExporter`, use the existing create API with a copy of the payload without optional `status`; the current client then makes only POST and returns the created ID. Persist that ID immediately, then call the existing update API with the full current product payload, including status.

On replay, the normal mapping lookup selects update, so the successful POST is not repeated. For the existing update-404/recreate path, replace the mapping through the manager's existing `updateFeraId()` rather than deleting and inserting it around later remote work. A first mapping still uses `saveSuccessfulExport()`.

This reuses optional input and update methods as designed (rung 2), with a small orchestration change (rung 4). Moving all status behavior out of `ProductsClient::create()` would change a public method's behavior unnecessarily; adding a persistent status checkpoint is more machinery than required because PUT can safely reapply current product data.

### Preserve typed transport evidence without extending the exception contract

Keep original Guzzle causes intact, including a no-response `RequestException` under a null-status `HttpRequestException` after a dropped request. They already expose `Retry-After` when a response exists, so do not add a header container, retry settings, or a queue-specific exception to the package. The companion main-repository classifier can read the original response header even though the response body stream has already been consumed.

### Bound every Fera request

Without a timeout a connection that stalls silently holds the consumer indefinitely and never becomes the timeout that the companion adapter retries. `ApiClient` sets a 150-second request timeout. It exceeds Cloudflare's default 125-second [proxy read timeout](https://developers.cloudflare.com/support/troubleshooting/http-status-codes/cloudflare-5xx-errors/error-524/), so a slow request still ends as HTTP 524, which stays terminal.

## Risks / Trade-offs

- **Remote success followed by a lost response or local persistence failure** → There is no distributed transaction. Mid-request connection drops/timeouts are retried by the companion adapter, like 500/502/503, in all four exports. Known order external-ID conflicts recover through the specified 422 path; HTTP 524 stays terminal.
- **Product creation succeeds but the connection drops before its ID is returned and saved** → Retrying may create a second Fera product or fail with 422 for the repeated external ID. This rare risk is accepted: no product-create guard or product-422 recovery is added, and a manual rerun would send the same request. Document the limitation in the consuming module README's retry table as well as the package's checkpoint description.
- **Retry after an order update partly completes customer synchronization** → Existing mapped order/customer updates may be reapplied; do not invent per-request progress storage for idempotent update calls.
- **A product-status failure leaves a newly created product at its initial remote status** → Its mapping is durable and the retry applies the current full product update.
- **Repeated missing-product scheduling before order creation succeeds** → Existing product mapping/update behavior makes repeated product messages converge; a separate scheduling deduplication store is not added.
- **An unrelated Magento installation or historical importer shares the Fera account and external-ID namespace** → Source code cannot prove external account history. This change relies on the existing installation-level identity contract; no undocumented cross-system ownership lookup is invented.
- **Removing rollback means local completed steps stay committed on later failure** → This is the intended resume behavior. Preserve exception visibility and test the exact mapping/timestamp state after failures.

## Migration Plan

Merge `feraai/fera` into `budsies` before the companion main-repository change. The consuming application must refresh its Composer lock after that merge; this ticket does not edit the lock. Deploy the combined release through the normal application process, with no data patch or historical repair.

Production retry enablement is documented by the companion main change and is not performed here. Rolling back only the package restores the old unsafe checkpoint behavior, so roll back the companion retry adapter first or disable global application retries as an explicitly approved operator action. Existing mapping rows and queue messages require no destructive rollback.

## Open Questions

- Obtain a sanitized real external-ID-conflict response to verify the narrow token contract. Its absence does not block implementation: an unrecognized reason or an absent/ambiguous usable ID remains an ordinary terminal 422 failure.
