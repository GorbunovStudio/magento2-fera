# Spec Delta

## Purpose

Deliver Fera exports in bounded batches and preserve successful remote steps so delayed retries can finish without duplicating exported entities.

## ADDED Requirements

### Requirement: Fulfillment scheduling uses one chronological batch across stores
Scheduled fulfillment export SHALL run every ten minutes and enqueue at most 25 orders in total across enabled stores. Eligible orders SHALL retain their store-specific completion delay and SHALL be ordered by completion time ascending, then fulfillment row ID ascending. Unselected orders SHALL remain eligible for later runs.

#### Scenario: More than one batch is eligible across stores
- **GIVEN** 40 eligible orders across two enabled stores, interleaved by completion time
- **WHEN** two successive scheduled runs execute without new eligible orders
- **THEN** the first run enqueues the oldest 25 orders globally and the second enqueues the remaining 15
- **AND** each run skips orders already enqueued or exported

#### Scenario: Completion times are equal
- **WHEN** eligible orders from different stores have the same completion time
- **THEN** the order whose fulfillment row has the lower ID is enqueued first

#### Scenario: Stores have different completion delays
- **WHEN** an older order has not yet passed its store's completion delay and a newer order has
- **THEN** only the newer eligible order participates in the chronological batch
- **AND** disabled stores do not consume the batch allowance

#### Scenario: Queue publication fails
- **WHEN** queue publication for a selected order fails
- **THEN** that order's enqueued marker is not committed
- **AND** it remains eligible for a later scheduled run

### Requirement: Fera requests do not hold database transactions open
Every Fera request made while processing an order, fulfillment, order-update, or product export SHALL execute with no open database transaction. Local persistence SHALL NOT roll back a previously successful remote step when a later remote request fails.

#### Scenario: Each export reaches its remote calls
- **WHEN** any of the four exports sends any Fera request, including follow-up product-status or customer-synchronization requests
- **THEN** no database transaction is open during that request
- **AND** transactions used only for local persistence finish before the next request

### Requirement: Order creation is a durable replay checkpoint
A successful order creation SHALL persist its Fera order ID before fulfillment is sent. Replaying an order creation with a saved mapping SHALL succeed without creating another Fera order. Fulfillment SHALL reuse that mapping and mark fulfillment exported only after its remote request succeeds.

#### Scenario: Fulfillment is rate-limited after order creation
- **WHEN** order creation succeeds and fulfillment returns HTTP 429
- **THEN** the order mapping remains saved and fulfillment remains unexported
- **AND** the next delivery sends fulfillment without creating the order again
- **AND** successful fulfillment records its exported timestamp

#### Scenario: Completed export is delivered again
- **WHEN** an already-created order export or an already-exported fulfillment is delivered again
- **THEN** processing succeeds without repeating its completed remote step

#### Scenario: Order has no eligible reviewable items
- **WHEN** ordinary eligibility filtering leaves no order lines to export
- **THEN** no Fera order or fulfillment is created
- **AND** the export keeps its existing successful skip behavior

### Requirement: Existing external-ID conflicts recover only the identified order
Order creation that receives HTTP 422 identifying an external ID already used by another order SHALL reuse a usable existing Fera order ID supplied by that response. It SHALL persist the recovered mapping and continue fulfillment without a queue retry. Other HTTP 422 outcomes or responses without a usable existing order ID SHALL remain failures.

#### Scenario: External-ID conflict supplies the existing order ID
- **WHEN** Fera rejects order creation with HTTP 422 for "External ID already exists with another order" and supplies its existing order ID
- **THEN** the exporter saves that ID for the Magento order
- **AND** sends fulfillment for that ID without another order-create request

#### Scenario: External-ID conflict lacks a usable ID
- **WHEN** the same conflict response omits the existing order ID or supplies an unusable value
- **THEN** processing fails without saving a mapping or sending fulfillment

#### Scenario: External-ID conflict contains ambiguous order IDs
- **WHEN** the response identifies the external-ID conflict but supplies more than one distinct usable Fera order ID
- **THEN** processing fails without choosing an arbitrary order or sending fulfillment

#### Scenario: Another validation reason supplies an ID
- **WHEN** Fera returns HTTP 422 for "Email already exists with another customer" or any other validation reason without the recognized external-ID conflict, even with an ID
- **THEN** the exporter preserves the failure and does not recover an order from that ID

### Requirement: Conflict identity extraction is narrow and field-location independent
For the recognized external-ID conflict only, recovery SHALL accept exactly one distinct complete order-ID token in the returned body, using the known ford_ prefix case-insensitively and an alphanumeric suffix, fitting the existing mapping length. It SHALL preserve the returned ID's case and SHALL NOT require an unconfirmed JSON field location.

#### Scenario: Order ID appears in error text or a response field
- **WHEN** the recognized conflict body contains one usable order ID in either error text or a JSON value, using ford_ or fOrd_
- **THEN** recovery returns the exact ID without changing its case
- **AND** repeating the identical ID within the body does not create ambiguity

#### Scenario: Only unrelated or malformed identifiers appear
- **WHEN** the recognized conflict contains only customer IDs, product IDs, numeric IDs, malformed order IDs, or an order ID longer than the mapping supports
- **THEN** processing fails rather than treating those values or truncated substrings as an existing order ID

### Requirement: Product creation is saved before follow-up requests
After a successful create response, a product export SHALL save its returned Fera product ID for the product and account's canonical store before making a follow-up status request. Replaying an export with a saved mapping SHALL update that product rather than create it again.

#### Scenario: Status update fails after product creation
- **WHEN** product creation succeeds but its follow-up status request fails temporarily
- **THEN** its mapping remains saved
- **AND** a later delivery updates the saved Fera product without repeating creation

#### Scenario: Previously exported product is delivered again
- **WHEN** a product export has an existing usable mapping
- **THEN** the export uses the existing update flow and does not create a duplicate

### Requirement: Fera requests are bounded in time
Every Fera request SHALL time out after 150 seconds, which is longer than the proxy's own response timeout.

#### Scenario: Connection stalls after sending
- **WHEN** Fera sends no response and the connection stays open
- **THEN** the request fails with a transport timeout

### Requirement: Delivery failures preserve machine-readable causes
Failed exports SHALL retain HTTP status, available response data, and the originating transport exception through their exception chain. The package SHALL NOT decide queue retry eligibility or depend on the consuming application's queue retry module.

#### Scenario: Handler wraps a rate-limit response
- **WHEN** a Fera request returns HTTP 429 with a Retry-After header and the export handler wraps the failure
- **THEN** the caller can recover the status and original response header from the exception chain

#### Scenario: Handler wraps a connection failure
- **WHEN** a Fera request fails with a connection exception
- **THEN** the caller can identify that transport exception through the preserved causes

#### Scenario: Handler wraps a connection drop after sending
- **WHEN** a request drops or times out after sending without a response
- **THEN** the caller can identify the preserved no-response transport exception and absent HTTP status through the causes
