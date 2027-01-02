# HTTP API conventions

APIs are versioned under `/api/v1`, use JSON, and require `Accept: application/json`. Successful and failed responses share this shape:

```json
{"success":true,"data":{},"meta":{"request_id":"..."},"error":null}
```

```json
{"success":false,"data":null,"meta":{"request_id":"..."},"error":{"code":"STABLE_CODE","message":"Safe message","details":{}}}
```

Validation details map field names to arrays of safe messages. Never expose SQL, paths, stack traces, secrets, or internal exception messages. Clients may send a canonical UUIDv4 `X-Request-ID`; any missing, malformed, non-v4, or noncanonical value is replaced with one server-generated lowercase UUIDv4. The same identifier appears in the response header, `meta.request_id`, relevant logs, and Audit evidence for that operation.

Protected/finalized evidence has no generic update or delete endpoint. Future correction endpoints are explicit domain actions, retain the original, require the domain permission/reason, use domain source/reversal links and locks, and add Audit causality. Before Phase 10, repeat safety is domain-specific: UUIDs, unique constraints, conditional transitions, locks, and specific `409` conflict codes. There is no generic `DUPLICATE_OPERATION`, `idempotency_key`, durable request replay, or Sync Receipt behavior.

Phase 2 exposes no change pull, watermark, cursor, acknowledgement, or replay endpoint. Change publication and watermark acquisition are internal owning-service contracts.

Future collections use `meta.pagination` with `page`, `per_page`, `total`, and `total_pages`. `per_page` is server-capped. The centralized browser client supplies same-origin credentials, CSRF headers on writes, request IDs, JSON normalization, cancellation/timeouts, and stable client errors.

## Phase 2 Audit reads

Owner Audit uses `GET /api/v1/shop/audit-events` and `GET /api/v1/shop/audit-events/{public_id}`. Tenant/Shop authority is server-derived. Normal Platform Audit uses the equivalent `/api/v1/platform/audit-events` GET routes and cannot accept Tenant/Shop scope. Tenant-support Audit uses POST `/api/v1/platform/audit-events/support/query` and POST `/api/v1/platform/audit-events/support/events/{public_id}` so the required reason and scope do not enter URLs, browser history, or routine access logs.

Audit collections use stable keyset pagination with an opaque `next_cursor`, not offset pagination. Filters are bounded to date range, category, action, actor, resource type/public UUID, and canonical correlation UUID. Page sizes are 1–50. Invalid filters and cursors use `AUDIT_FILTER_INVALID` and `AUDIT_PAGE_INVALID`; foreign or unavailable events use the non-enumerating `AUDIT_EVENT_NOT_FOUND`. Audit requests share identity-scoped throttle buckets and return `RATE_LIMITED` with `Retry-After` when exhausted.

## Phase 3 WP1 Product and stock resources

Authenticated Shop routes provide paginated Product search/list, Product detail/create/edit/explicit deactivation, and explicit low-stock-threshold update. External identity is Product UUID; Stock Position detail is addressed through its Product. Protected quantity/cost/state/pointer fields have no generic route. Stable conflicts include `PRODUCT_UNCHANGED`, `PRODUCT_ALREADY_INACTIVE`, `PRODUCT_UNIT_IMMUTABLE`, and `THRESHOLD_UNCHANGED`.

## Phase 3 WP2 Intake resources

Explicit authenticated Shop routes support Intake list/detail, Draft create/header edit, item add/edit/remove, Draft discard, and `/post`. Generic status, movement-create, position-update and posted-evidence delete routes do not exist. Stable conflicts include `INTAKE_ALREADY_POSTED`, `OPENING_ALREADY_ESTABLISHED`, `INVENTORY_STATE_CONFLICT`, `PRODUCT_INACTIVE`, and `INTAKE_LINE_CONFLICT`.

## Phase 3 WP3 accountable movement commands

Explicit commands record allow-listed manual movement/Correction, reverse one Movement, reverse one eligible current-suffix Intake, and create a reasoned replacement Draft. Replacement creation accepts `RECEIPT` or `OPENING`; Receipt is normal and Opening remains subject to the same locked eligibility rule as ordinary Opening. Draft operations emit no Audit/change publication. Posting makes the relationship authoritative. Clients cannot submit scope, source kind/FKs, actor, cost basis, or before/after snapshots. Stable conflicts include `INVALID_MOVEMENT_TYPE`, `INVALID_MOVEMENT_SIGN`, `INVALID_INTAKE_KIND`, `MOVEMENT_ALREADY_REVERSED`, `REVERSAL_OF_REVERSAL_NOT_ALLOWED`, `INTAKE_ALREADY_REVERSED`, `INTAKE_REVERSAL_NOT_CURRENT`, `REPLACEMENT_REQUIRES_REVERSAL`, and `INTAKE_REPLACEMENT_EXISTS`.

Phase 3 collection reads are bounded. Products, Stock Intakes and Product stock history accept positive `page`/capped `per_page` and return `meta.pagination`; ordering includes a stable internal-ID tie breaker while external identity remains UUID. Product `stock_state` accepts `ALL`, `LOW`, or `NEGATIVE`. Internal IDs are never returned as resource identity.


## Phase 4 WP1 Opening Cash

Owner-only `/api/v1/shop/opening-cash` state/start and explicit count/commit-count/review/finalize/abort commands. Exact decimal strings, standard envelopes, scoped UUIDs, CSRF and no-store responses. See [integration contracts](../Phase-4/Phase_4_WP1_Integration_Contracts.md). No Sale endpoint exists yet.

## Phase 6 WP1 expense API

Authenticated current-Shop routes: GET `/api/v1/shop/financial-movements` and `/{public UUID}`; POST `/api/v1/shop/financial-movements/expenses/preview` and `/expenses`. Existing CSRF, no-store, correlation and error envelopes apply. Preview/post accept only public_id, channel (CASH|TRANSFER), positive decimal-string amount, description, optional external_reference and occurred_at (null means first-save time); post additionally requires review_fingerprint from preview. No actor/scope/type/signed delta/link can be submitted. See [complete contract](../Phase-6/Phase_6_WP1_Integration_Contracts.md). Reads require financial.view; post also financial.record and FULL current access. History accepts page/per_page (max50), channel ALL|CASH|TRANSFER, from_date/to_date in the Shop calendar and orders posted_at/id descending. Public amounts remain strings. No generic movement/correction/owner-action route is exposed.


## Phase 6 WP2 — 13 November 2026

Four explicit authenticated POST routes extend /api/v1/shop/financial-movements: owner-withdrawals/preview, owner-withdrawals, owner-introductions/preview and owner-introductions. Closed DTO/fingerprint follows WP1; server selects type/sign. Both grants financial.view/record plus current ACTIVE PRIMARY_OWNER and FULL access are rechecked inside the owning lock boundary for preview and save. Shared GET history/detail carries all three recorded types. Expense-v1 fingerprints remain compatible; Owner fingerprints include operation identity. No generic type, undo or correction route. [WP2 contract](../Phase-6/Phase_6_WP2_Integration_Contracts.md).


## Phase 6 WP3 protected correction commands

Under /api/v1/shop/financial-movements, the scoped GET /{uuid}/correction-state returns a bounded causal graph. Explicit POST commands are /{uuid}/reversal-preview, /{uuid}/reverse, /{uuid}/correction-preview and /{uuid}/correct. Reversal DTO: new inverse public_id, required reason; post additionally requires the preview review_fingerprint. Correction DTO: distinct inverse public_id and replacement_public_id, direction (MONEY_IN or MONEY_OUT), positive decimal-string amount, channel, required corrected description, optional external_reference and bounded UTC occurred_at, plus required reason; post additionally requires review_fingerprint. The path UUID identifies the original. No signed amount, type, actor, Tenant/Shop, internal FK, posted time, or link is client-controlled. Reversal requires financial.view + financial.reverse; correction additionally requires financial.correct. Both commands recheck FULL current-Shop access and grants at confirmation. No PUT/PATCH/DELETE endpoint exists. See [WP3 contract](../Phase-6/Phase_6_WP3_Integration_Contracts.md).


## Phase 6 WP4 — history filter and expected Cash boundary

The scoped Financial Movement history GET accepts the optional `movement_type` filter: ALL, SHOP_EXPENSE, OWNER_WITHDRAWAL, OWNER_INTRODUCTION, FINANCIAL_CORRECTION or REVERSAL. It remains bounded by page/per_page (maximum 50), channel and Shop-local from_date/to_date filters applied to posted_at; ordering is posted_at DESC then id DESC. Detail keeps occurred_at separate from Date recorded. WP4 does not add an expected-Cash public API route. ExpectedCashQuery is an internal read-only Reconciliation component called with server-resolved ShopContext, server-selected baseline and exact UTC period boundaries. See [WP4 contract](../Phase-6/Phase_6_WP4_Integration_Contracts.md).


## Phase 7 WP1 Device/control APIs

See [complete contract](../Phase-7/Phase_7_WP1_Integration_Contracts.md). Authenticated Shop /devices collection/current plus explicit register/current-validate/rename/revoke/recover commands. Owner-only collection/admin; active Staff own-cookie status/validation. No generic Device CRUD or expected-Cash route. Closed DTOs, no-store/CSRF, stable errors and bounded pagination; cookie proof never appears in JSON. BLIND_COUNT_ACTIVE denies revealing source reads for standard counting actors; no standard session route activated here.


## Phase 7 WP2 — standard Cash/readiness API

Authenticated Shop /cash-controls provides bounded history, start/detail, readiness/challenge/acknowledge/exclude, count/commit/review/explain/finalize/abort, Staff context, append-only notes and blind-safe source-status. See [complete method/grant/DTO contract](../Phase-7/Phase_7_WP2_Integration_Contracts.md). No generic reconciliation CRUD, public expected-Cash or Stock/Full route. Closed command DTOs, exact decimal strings, private no-store/CSRF/correlation, revision conflicts and same-identity recovery apply. Money review projection is absent until commitment/current review; historical controls and notes respect active blindness.


## Phase 7 WP3 integration

Stock/Full now share Cash lifecycle/authority/readiness with server-bound scopes and blind DTOs. Inventory owns reviewed one-effect Stock delta against the current position; late source Audit and control refresh publish in the source transaction. Existing Cash API/recovery markers remain compatible. See the [complete WP3 contract](../Phase-7/Phase_7_WP3_Integration_Contracts.md), [native guide](../manual-verification-phase-07-wp3.md) and [operations](../operations/phase-07-wp3-stock-full.md). Native verification remains open.


## Phase 8 WP1 — Sales report

The read-only `GET /api/v1/shop/reports/sales` endpoint accepts `period=TODAY|THIS_MONTH|CUSTOM`; CUSTOM additionally requires `from_date` and `to_date` in `YYYY-MM-DD` Shop calendar format and is capped at 366 inclusive dates. The server resolves current Shop context and `shops.timezone_name`; it converts Shop-local day boundaries to UTC and filters posted evidence by `posted_at`. Every request requires `report.view`. Gross Profit is returned only when `sale.profit.view` is independently active; `report.view` does not imply it. The existing `sale.view` separately controls Sales/Returns history and source-detail navigation. Responses use the standard envelope and private no-store behavior. The endpoint is read-only and emits no Audit or Sync change. See [Phase 8 WP1 integration contract](../Phase-8/Phase_8_WP1_Integration_Contracts.md).

## Phase 10 WP3

Under /api/v1/shop/sync, POST provision accepts password, POST renew accepts password and provision_id. Both require the original Shield session, current password, CSRF, registered Device cookie and full Shop access. Combined limit five requests per five minutes per identity. Response contains a private profile_key, protected evidence, server_time, version, rights and until. Never log or cache the response. GET status returns opaque valid version markers on this installation and current plan boundary. Status may restrict, never extend. No PIN or supplied Shop identity is accepted. See [WP3](../Phase-10/WP3_Verification.md).

## Phase 10 WP5

Authenticated CSRF-protected POST endpoints under /api/v1/shop/sync share a separate 60-request per minute download budget. Use the standard private JSON envelope. Send provision_id, marker and token. Use null token for bootstrap. Send the returned opaque token unchanged to pull until complete. Apply the final result atomically before acknowledge. A later incremental pull starts from the stored delivery token. Never construct positions on the client.

The response identifies the provision, marker, Device, generation and blind restrictions. Each intermediate page has group, reset, rows and token. An empty page may still require another pull. Only complete=true includes the certified cursor, lastSequence, branding and asOf. Acknowledge returns acknowledged as a decimal string. A lost response permits repeating the same delivery token. GET status adds view, an opaque invalidation marker. See [WP5 recovery](../Phase-10/WP5_Verification.md).

## Phase 10 WP6 — isolated C06 exchange

Authenticated POST /api/v1/shop/sync/push and /api/v1/shop/sync/outcome use the same [v1 envelope](../Phase-10/WP1_Protocol.md). Require CSRF, matching Device cookie and current original actor. A full envelope on lookup allows an exact hash comparison before disclosing results. Up to 32 KiB per expense request and 200 earlier dependencies. The endpoints share 30 requests per minute per identity. An unavailable pilot returns UNSUPPORTED_COMMAND. GET status includes expense_pilot.

Outcome returns UNKNOWN when the authorised identity has no receipt. This permits resending the same command. Only ACCEPTED proves a posting. Compare operation_id and resource_id, then use the change_sequence string for coverage in the same generation. A terminal refusal consumes the sequence. Identity collisions, missing authority, version errors and gaps do not. See [verification](../Phase-10/WP6_Verification.md).

## Phase 10 WP7

On isolated development and testing installations with `offline.tradingPilot = true`, completed downloads include `trading: true`. Use the same authenticated push and outcome routes for [C01–03](../Phase-10/WP1_Operation_Catalogue.md). The limit is 128 KiB per trading request, 200 sale lines and 200 bill references per list. The immutable customer command requires a sibling `linked_sale` containing the full sale command. Use the same original grant for both. Submit the sale separately at the next position. An accepted credit sale returns `receivable_public_id` alongside `resource_id` and `change_sequence`. Collections may refer to that accepted sale through its operation ID in the dependency list. The server resolves the reference only after verifying identity. Preserve the original command on retry. See [WP7 verification](../Phase-10/WP7_Verification.md).

## Phase 10 WP8

The [movement pilot](../Phase-10/WP8_Contract.md) adds `movements` to completed downloads. Use the same authenticated push and outcome routes for C04–08. Money commands accept up to 32 KiB. Stock commands accept up to 128 KiB with up to 200 ordered delivery lines. Stock facts use scale 4 for quantities, scale 6 for unit costs, observed_unit and optional observed_version from the product download. Accepted results retain resource_id as local correlation and return stock_intake_public_id or stock_movement_public_id for server-generated IDs. Money uses resource_id directly. Only ACCEPTED confirms a posting.

## Phase 10 WP9

Use the existing authenticated Shop API and CSRF rules. All paths below are relative to /api/v1/shop/sync/. See [review rules](../Phase-10/WP9_Contract.md).

- GET exceptions?page=1 returns items and more, ten per page, for the active generation. The price review fingerprint covers what the owner saw.
- POST resolve takes id (original operation UUID), decision and reason. MATCH also requires target (existing payment UUID). CORRECT requires review (the fingerprint). DISMISS posts nothing. Successful replies include decision_id and nullable result_id. Reload after REVIEW_CHANGED or a lost reply. A repeated saved choice with the same reason and target returns its existing result.
- POST progress takes provision_id, marker, generation, pending and ids (up to 100 operation UUIDs). A valid device proof is required. The resolved list contains only operation_id and decision for this actor and device. This request never sends a business command or advances the cursor.

## Phase 10 WP10

Authenticated Shop POST routes under /api/v1/shop/sync/ use the existing CSRF, throttle and no-store response rules.

- count-hold takes provision_id, marker and action. Probe before pause or release. Echo generation and version, plus cursor, sequence and zero pending for pause.
- count-plan takes scope and id. Send the returned proof and an exclude object mapping unavailable device UUIDs to reasons with the existing start request. The later per-device challenge remains separate.
- count-sheet takes id, scope, provision_id and marker. count-upload also takes revision and values keyed by cash or product UUID. Use decimal strings. Reload after an uncertain response. [Verification](../Phase-10/WP10_Verification.md)

## Phase 10 WP11 recovery

Authenticated, CSRF-protected POST `/api/v1/shop/sync/check-work` shares the download rate limit. Supply provision_id and marker. Optional records is a list of up to 50 objects with id and hash, the lowercase SHA-256 hex digest of the canonical v1 command. Never send a command body to this route. The response includes supported app, schema, protocol and command versions, pilot availability, device, generation, minimum grant version, last sequence, continuity and ordered results. REVIEW discloses only the submitted ID and state. No posting, receipt creation or cursor movement occurs. GET status also includes generation. See [WP11](../Phase-10/WP11_Contract.md).

### WP12 expiry handling

An empty check-work request can negotiate transport after an offline deadline or on a read-only plan with a valid original identity. Detailed comparisons and downloads retain the fresh access checks. Push and outcome independently evaluate the original evidence and current authority. See [the release review](../Phase-10/WP12_Release.md).
