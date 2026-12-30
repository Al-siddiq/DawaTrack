# WP1 — Version 1 transport and transaction contract

[Command catalogue](WP1_Operation_Catalogue.md) · [Schema §16](../DawaTrack_Database_Schema_Design.md) · [API conventions](../api/conventions.md)

Future interface under /api/v1/shop/sync. This is a design freeze for the listed command versions, not a live API. Preserve Shop authentication, CSRF on writes, Device proof, throttling, request IDs, no-store responses and the existing success/data/meta/error envelope. Never accept context from a user-supplied role or Shop identifier. Device registration alone does not grant offline rights.

## Wire contract

| Proposed method and suffix | Request | Response and boundary |
|---|---|---|
| GET capabilities | local protocol, schema and command versions | supported versions, minimum compatible schema, active generation, limits and server time |
| POST provision or renew | authenticated membership, Device proof, prior provision if renewing | protected grant reference, version, allowed dataset, capabilities and deadline. No PIN sent. |
| POST bootstrap | grant reference, optional server continuation | snapshot ID, generation, certified boundary and pages. Only activate after complete catch-up. |
| POST push | one frozen command, original grant evidence, linked evidence for C01 | one terminal outcome or a nonterminal error |
| POST outcome | original operation_id | same scoped receipt or unknown. Unknown after restore requires review. |
| POST pull | generation, coverage token, last applied boundary and limit | ordered authorised changes, removals and certified next position |
| POST acknowledge | generation, delivered token and applied position | monotonic acknowledged position. Reject ahead-of-delivery claims. |

C09 uses an authenticated count upload adapter in WP10 with the existing count route semantics. It never enters push. Revocation reuses existing Device controls plus provision invalidation. Health is scoped through existing Owner and Platform queries. Neither Admin nor support can sign Shop operations.

**Envelope.** Within push, command is the object below. grant_evidence is the original server-issued proof beside it, excluded from logs. linked_sale is required beside C01 only. All identities are lowercase canonical UUIDv4 public references. Session and Device proof must resolve the same scope as the grant. Do not expose internal user keys. The provision reference and version bind the actor. Decimal counters are positive unsigned BIGINT strings, with zero allowed only for an initial cursor. Protocol, command version, line numbers and minutes offset are bounded JSON integers. Occurrence is UTC DATETIME(6) plus offset in minutes. Server time determines posting order.

Example C06 request with illustrative proof placeholder. Repeating this exact command after response loss returns the same business reference.

```json
{
  "grant_evidence": "<original protected grant>",
  "command": {
    "protocol": 1,
    "version": 1,
    "operation_id": "10000000-0000-4000-8000-000000000001",
    "resource_id": "20000000-0000-4000-8000-000000000001",
    "device_id": "30000000-0000-4000-8000-000000000001",
    "provision_id": "40000000-0000-4000-8000-000000000001",
    "provision_version": "3",
    "generation": "50000000-0000-4000-8000-000000000001",
    "client_sequence": "41",
    "client_occurred_at": "2026-12-29 09:15:00.000000",
    "device_local_offset_minutes": 60,
    "type": "money.expense",
    "depends_on": [],
    "payload": {"channel":"CASH","amount":"1250.00","description":"Delivery"}
  }
}
```

```json
{"success":true,"data":{"operation_id":"10000000-0000-4000-8000-000000000001","state":"ACCEPTED","code":"POSTED","resource_public_id":"20000000-0000-4000-8000-000000000001"},"meta":{"request_id":"60000000-0000-4000-8000-000000000001"},"error":null}
```

Second pair, using the same envelope with a new operation and resource UUID, sequence 42 and type debt.collect. The following is the payload only. The other Device settled this bill before the request arrived.

```json
{"customer_public_id":"70000000-0000-4000-8000-000000000001","channel":"CASH","amount":"5000.00","allocation_mode":"OLDEST_FIRST","allocations":[],"reviewed_bills":[{"receivable_public_id":"80000000-0000-4000-8000-000000000001","outstanding_amount":"5000.00","due_date":null,"collected_amount":"0.00","adjustment_delta":"0.00","applied_amount":"5000.00"}]}
```

```json
{"success":true,"data":{"operation_id":"10000000-0000-4000-8000-000000000002","state":"NEEDS_ATTENTION","code":"DEBT_REVIEW_STALE"},"meta":{"request_id":"60000000-0000-4000-8000-000000000002"},"error":null}
```

HTTP 200 indicates a receipt was retrieved. Only ACCEPTED confirms posting. The client must inspect state. Keep outcome_detail bounded to public mappings, stable reasons and permitted next actions. Use separate request IDs on retries.

### Canonical form and local commit

Use RFC 8785 JSON canonicalization of command alone, UTF-8, SHA-256 raw 32 bytes for payload_hash. Reject duplicate or unknown keys, invalid Unicode, unsupported versions, noncanonical decimals and ambiguous aliases. No Unicode folding. Normalize user input before confirmation. Omit absent optional properties. Preserve ordered lines and reviewed allocations. Sort unique depends_on UUIDs lexically before freezing. Transport headers, grant bytes, cursor, backoff and resolved server references never enter the hash. Hash linked_sale independently. Hash equality does not authorize access.

Map catalogue labels to observed_unit, observed_price, observed_version, public_id for sale line UUID and items for ordered lines. Use the exact field names in the debt example, replacing receivable_public_id with sale_operation_id when pending. A due_date in reviewed_bills may be null. Use plain decimal strings with no leading zeros except zero itself. Money and prices DECIMAL(19,2), quantities DECIMAL(19,4), unit costs DECIMAL(19,6). Positive business quantities, nonnegative physical counts, strictly positive collections and movements. Only adjustment_delta in the bill snapshot may be signed. No excess precision or overflow. Match CommercialDecimal and InventoryDecimal exact multiplication and MySQL ROUND to two places per line before summation. No binary float arithmetic.

One IndexedDB transaction claims the draft revision, assigns IDs and consecutive sequences, freezes commands and dependencies and records projected effects. C01 and C02 commit locally together. Failure leaves editable input and no success claim. Drafts consume no sequence. Key allocation by registered Device across all memberships, tabs, grants and generations. Do not restart at renewal. One sender with expiring leadership per installation. Resume the same identity after a crash. A Device replacement requires reconciliation of prior evidence before starting a new identity.

## Authority and ordering

Keep immutable original server-issued grant evidence with each command binding Tenant, Shop, user, membership, Device, provision and version, permissions snapshot hash, trusted validation time, entitlement cutoff and deadline. Use an authenticated server-issued assertion with retained verification material through supported recovery. No new history table assumed. Never substitute the latest mutable provision row for historical evidence. A renewed version permits validation of an earlier assertion but never revives a revoked grant.

Online reauthenticate the original actor and recheck lifecycle, Device, membership, permission, grant evidence, generation and scope. Known revocation locks access. Expired offline entry rights block new entry. When only the plan has expired, a legitimate pre-expiry operation remains eligible through a dedicated delayed-work policy shared with AccessGate and ControlScopeGuard. Require independent server evidence binding that operation and hash before cutoff for automatic acceptance in read-only mode. A prior server-recorded receipt replays only. Without corroboration preserve for authorised review, including a genuinely offline sale. Never fabricate time evidence. Review may authorize a separately linked resolution under current authority. No general override of READ_ONLY or BLOCKED. WP3 and WP6 must demonstrate this path before enabling delayed writes.

Validate same-Device, same-scope, earlier dependencies and original author. C01 → C02 → C03 references use immutable operation IDs. A failed predecessor yields NEEDS_ATTENTION / DEPENDENCY_FAILED without effects. Missing sequence or unresolved predecessor pauses. A different user cannot fill a gap. Restore original authority or initiate audited recovery. Never fabricate terminal records for unknown commands.

## One transaction per command

Current [CommercialAccess::mutate](../../app/Modules/Sales/Application/CommercialAccess.php) refuses nesting, locks Tenant, Shop and active membership, evaluates rights and commits. IntakePostingService::post and ManualMovementService::record own transactions directly. Existing commercial preview calls also enter mutation wrappers. Extract transaction participants shared with online wrappers. Do not invoke the wrappers inside push or disable their safeguards. Use the same database connection for all evidence.

```mermaid
flowchart TD
    A["Authenticate and lock scope"] --> B{"Receipt exists?"}
    B -->|Matching| C["Replay scoped result"]
    B -->|Different facts| D["Deny and audit mismatch"]
    B -->|No| E["Check order and reserve unique receipt"]
    E --> F["Savepoint and owning service"]
    F -->|Accepted| G["Audit, publish and seal receipt"]
    F -->|Domain failure| H["Undo effects and seal refusal with Audit"]
    F -->|Transient| I["Roll back entire transaction"]
    G --> J["Commit once"]
    H --> J
```

1. Validate framing, identity and size. Lock Tenant → Shop → active membership → Device → provision → progress row, in that order. Recheck scope and privileges. Look up original receipt before new sequence enforcement. Exact authorised replay returns stored result even after cursor advancement. Mismatch by actor, hash or sequence never reveals another result.
2. Require next sequence after the last contiguous terminal receipt, including declines. The cursor is advisory. Verify dependencies and active generation. Reserve the unique operation and Device/sequence inside the transaction with an uncommitted candidate terminal row. No durable PROCESSING state. Uniqueness race → roll back loser and read committed winner under the same authorization.
3. Establish a domain savepoint. Lock applicable controls before source rows. Sale uses stock then cash when cash is present, then draft, customer, products and positions in stable ID order. Intake locks stock, draft, products and positions. Manual removal locks stock, product and position. Debt locks cash when applicable, customer and relevant bills. Financial movements check Owner identity where required and cash control for cash. Customer creation locks its scoped UUID. Retain domain validation and Audit.
4. Collect notifications and mappings. Perform late-operation association before taking the generation lock. [ChangeSequenceService::publish](../../app/Modules/Sync/Application/ChangeSequenceService.php) is the final business lock boundary. Verify the locked generation matches the submitted one before commit. Update only already owned receipt and progress rows afterwards. No later business locks.
5. For deterministic refusal undo all participant effects to the savepoint, append refusal Audit and seal the terminal result. If transaction health, generation, Audit, publication, savepoint or commit is uncertain, roll back or resolve by original ID. Never claim rejection after an unknown commit. Exercise CI4 transaction state on MySQL before enabling writes.

### Outcomes, pull and compatibility

| Condition | Response and action |
|---|---|
| Bad framing, unsupported command, missing authority | API error 422, 409 or 401/403 respectively. No sequence consumption. Pause for correction, compatibility or original sign-in. |
| Unknown gap, mismatched generation, ID reuse | 409 SEQUENCE_GAP, GENERATION_CHANGED or IDENTITY_CONFLICT. Preserve evidence. Audit mismatch and never allocate a replacement automatically. |
| Temporary failure or throttling | 503 or 429, respect Retry-After. Lost reply → lookup then retry same payload with jitter up to five minutes. |
| Valid envelope, deterministic invalid business input | REJECTED with safe validation code. Consume sequence. New authorised linked command only after disposition. |
| Changed price, stale allocation, unavailable product, control conflict or ambiguous timing | NEEDS_ATTENTION with specific reason. Consume sequence and retain evidence. No guessed allocation or silent retry. |

```mermaid
flowchart TD
    A["Push or resolve lost replies"] --> B["Fetch certified page"]
    B --> C{"Same scope and generation?"}
    C -->|No| D["Preserve work and rescope"]
    C -->|Yes| E["Apply base and correlate effects"]
    E --> F{"Local transaction committed?"}
    F -->|No| B
    F -->|Yes| G["Acknowledge position"]
    G -->|More pages| B
    G -->|Complete| H["Check unresolved work before showing status"]
```

Bootstrap to a staged snapshot with a consistent generation and boundary. Catch up before activation. Pull in server order, default 50 notifications, maximum 200. Bound response bytes and resume at the last fully represented group. Return certified scan progress even for filtered records. Apply scoped base, deactivations, operation coverage and progress atomically. Retire each overlay effect only when authoritative inclusion is proved by operation correlation or receipt and resource evidence. If a current aggregate may include an uncertain submission, hold that projection for reconciliation instead of adding it twice. Acknowledgement never advances past delivery. Track per-user coverage separately.

| Client condition | Allowed behaviour |
|---|---|
| Existing online client | Existing API only. No offline claim or sync conversion of open server drafts. |
| Protocol 1, compatible local schema and command v1 | Advertised commands only. First release targets local schema 1 for complete v1 stores. |
| Older supported command on newer server | Retain original decoder, canonicalization and outcome replay. Negotiate per command before writing. |
| Unsupported schema or command | Pause affected sender and dependent writes. Upgrade without changing frozen facts. Preserve original readers until unsettled work is reconciled. |
| New generation, missing receipt or replacement Device | Stop ordinary exchange. Restore coverage, compare evidence and require review where proof is incomplete. No wholesale replay. |
