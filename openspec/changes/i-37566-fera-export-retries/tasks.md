# Tasks

## 1. Global fulfillment batch

- [x] 1.1 Replace per-store batches in `Cron/EnqueueFulfillmentExports.php` with one eligible-store/due-threshold collection, ordered by `completed_at` then fulfillment row `id`, limited to 25, and change the existing schedule to `*/10 * * * *`; verify cron XML and mocked tests for 40 interleaved orders across stores yielding 25 then 15.
- [x] 1.2 Preserve per-order marker/publication atomicity and existing store eligibility; verify mocked regressions for completion-time ties, different store delays, disabled stores, already-enqueued/exported rows, no eligible stores, and publication rollback.
- [x] 1.3 Update the package README's fulfillment scheduling description; verify it states the total cross-store cap, completion-based ordering, and unchanged store delay semantics.

## 2. Order checkpoints and request transaction boundaries

- [x] 2.1 Remove request-spanning transactions from all four export handlers while preserving failure wrapping, causes, and finally cleanup; use a connection transaction spy in handler tests to verify zero open transactions during every mocked remote call, including order-update customer calls and product follow-up calls.
- [x] 2.2 Make `OrderExporter::pushOrder()` reuse the saved mapping before another create and remove the `ExportOrder` handler's already-exported exception; verify a second delivery succeeds with zero additional creates and ordinary empty-line filtering still skips remote export.
- [x] 2.3 Change fulfillment to honor its existing exported checkpoint, persist/reuse the created order mapping before fulfillment, and mark fulfillment exported only after remote success; verify create success followed by HTTP 429 leaves the mapping saved and timestamp unset, then a second delivery sends only fulfillment and records success.
- [x] 2.4 Preserve invalid-state rejection for pending fulfillment and successful no-ops for completed fulfillment; verify closed/incomplete orders fail without an API call and already-exported fulfillment does not call Fera again.
- [x] 2.5 Document package checkpoint/resume behavior and the absence of distributed exactly-once guarantees in README; verify the documented order-create/fulfillment sequence matches the tests and state that a lost product-create response can lead to a duplicate or terminal 422 on retry, with no new guard or product-422 recovery.

## 3. Order external-ID conflict recovery

- [x] 3.1 Add narrowly scoped recovery around `OrdersClient::create()` for the documented response reason plus exactly one usable Fera order-ID token, without guessing an ID field; verify synthetic fixtures for IDs in response text and JSON values, both observed prefix cases, repeated identical IDs, and preservation of exact ID case.
- [x] 3.2 Keep non-recoverable failures unchanged; verify missing, ambiguous, malformed, and overlong order IDs, customer/product/numeric IDs, unrecognized reasons including email conflicts without the recognized external-ID conflict, and non-422 responses do not recover.
- [x] 3.3 Verify the recovered ID flows through the normal order mapping save and fulfillment request with a composed mocked regression, without another create request or queue retry directive.
- [x] 3.4 Document the deliberately narrow conflict contract and the unconfirmed real response body; verify constructed fixtures are explicitly synthetic and no response payload or customer data is added to diagnostics.

## 4. Product creation checkpoint

- [x] 4.1 Change `ProductExporter` to create without optional status, save the ID, and then apply the full update; use the existing mapping update operation for the update-404/recreate path. Verify mocked POST-success/status-failure/replay sends one create only and resumes through the mapped update.
- [x] 4.2 Preserve existing mapped-product updates, product-not-found recreation, and canonical-store mapping; verify focused regressions and document the product checkpoint order in README.

## 5. Combined implementation checks

- [x] 5.1 Run focused package tests and the existing package unit suite in isolated PHP 8.5 with the consuming application's vendor mounted read-only; verify the autoloader resolves `Fera\Ai` classes from this feature package rather than the installed vendor package, extending only test factory stubs as necessary.
- [x] 5.2 Run applicable PHP lint, package PHPCS/PHPStan, XML checks, and strict validation of this OpenSpec change; verify no vendor source, schema, production configuration, Composer lock, queue topology, or dependency on `Budsies_MessageQueue` was added. Do not use the occupied local Magento installation or send live Fera requests.
