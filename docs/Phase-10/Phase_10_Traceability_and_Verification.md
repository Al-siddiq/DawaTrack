# Phase 10 — Decision coverage and verification register

[Strategic plan](Phase_10_Strategic_Implementation_Plan.md) · [Decision register](Phase_10_Offline_Operations_Decision_Register.md)

See [WP12 evidence](WP12_Evidence.md) for dated results and remaining release checks. The first package in each row owns the decision. Other packages enforce or verify it. WP1 specifies every command and WP12 reruns the complete register.

## Decision ownership

| Decision | Packages | Required evidence | Cases |
|---|---|---|---|
| D01 | WP4, WP6–8 | One atomic local save path with no second online post | V05, V08 |
| D02 | WP3, WP6 | Earlier grant or plan boundary enforced | V04 |
| D03 | WP3 | Individual PIN and persisted lockout | V03 |
| D04 | WP1, WP7–8 | Allowed and denied action catalogue | V01, V13 |
| D05 | WP7, WP9 | Actual price and authority retained | V10 |
| D06 | WP6, WP9 | Automatic triggers, manual send and bounded retry | V07 |
| D07 | WP3, WP4, WP6 | Two users, one installation, stable attribution | V03, V09 |
| D08 | WP11, WP2 | Planned and emergency origin transition | V18 |
| D09 | WP9, WP7 | Permission checks and immutable resolution trail | V14 |
| D10 | WP9, WP10 | Permitted, dated local summaries only | V14, V16 |
| D11 | WP4, WP11 | Quota denial, retention and loss procedure | V05, V18 |
| D12 | WP11, WP2, WP4 | Supported upgrades preserve work | V19 |
| D13 | WP1, WP3, WP7–8 | Every unlisted command stays online | V01, V13 |
| D14 | WP4, WP7 | Stable local slip linked to one posting | V05, V08 |
| D15 | WP7, WP8 | Cost, product, unit and price cases | V10, V12 |
| D16 | WP7, WP6 | Credit dependencies and conflicting collections | V11 |
| D17 | WP3, WP11 | Trusted provision, local lock and reset | V03, V18 |
| D18 | WP3, WP6 | Revocation, expiry and delayed work | V04 |
| D19 | WP4, WP3, WP5 | Membership isolation, protected fields and coverage | V06, V09 |
| D20 | WP5, WP2 | Complete shell and scoped dataset before readiness | V02, V06 |
| D21 | WP6 | Device ordering, gap and sender takeover | V07–V09 |
| D22 | WP6, WP7–8 | One receipt and atomic effects or rollback | V08, V12 |
| D23 | WP5, WP4, WP6 | Atomic apply, correct coverage and no double projection | V06, V08 |
| D24 | WP9 | Truthful status and authorised resolution | V14 |
| D25 | WP10 | Readiness, blind counts, late activity and finality | V15–V17 |
| D26 | WP11, WP4 | Storage, origin and lost-device recovery | V05, V18 |
| D27 | WP11, WP5–6 | Upgrade and generation recovery | V19, V20 |
| D28 | WP12, WP9–11 | Scoped health, measured results and release decision | V14, V21, V22 |

## Manual acceptance scenarios

Use disposable Shops A and B under different Tenants. Prepare an Owner, a restricted attendant, an authorised price override actor, a counter and a Platform administrator. Use devices P and Q, two users sharing P, a second browser tab, a platform host and a custom host. Reset fixtures between destructive scenarios. Capture starting and ending server and local records with redacted identifiers. Use controlled failure injection only in isolation.

| Case | Exercise | Pass condition |
|---|---|---|
| V01 | Walk each allowed command and try an unlisted operation, product edit, independent customer creation and offline Admin. | Every permitted action has a service, evidence and denial path. All other actions require a connection. |
| V02 | Install on both origins. Break an asset, retry, interrupt bootstrap and restart offline before and after completion. | No false readiness or wrong branding. Prepared device cold-starts locked. No authenticated cache entries. |
| V03 | Attempt a short PIN, fail five times across restarts, unlock another authorised profile, wait five minutes and try reset with pending work. | Per-user restrictions persist, no shared secret, protected work remains recoverable and background views are hidden. |
| V04 | Test immediately before and at the 72-hour deadline, earlier plan expiry, permission removal, clock rollback, suspension and revocation. | No new work beyond authority. Earlier eligible work survives. Ambiguous timing gets review. Known revocation blocks cached access. |
| V05 | Double-confirm one draft, interrupt its write, exhaust quota, reopen and reprint. Compare 100 − 5 − 3 + 20. | Exactly 112 when all three succeed. Failed writes have no effect or success message. Reprint never posts. |
| V06 | Change data mid-snapshot, deactivate a product, receive a Tenant-wide change, filter a full page, lose an acknowledgement and change grants. | No skipped changes, duplicate overlay or leaked fields. Restore correct per-user coverage after restart. |
| V07 | Exercise every send trigger, throttling, temporary outage, a closed tab, sender takeover, unsupported version and unknown gap. | One active sender, bounded retries, correct pauses and unchanged operation identities. Manual send obeys the same limits. |
| V08 | Lose reply after commit, pull before retry, resubmit concurrently and change content under the same ID. Fail Audit and publication separately. | One effect and stable outcome. No double projection, partial commit or receipt disclosure. Altered reuse is denied and audited. |
| V09 | Leave P with an earlier pending operation, switch users, add work, then restore the first user. Attempt to access Shop B. | No attribution change, private leakage or sequence skip. Work resumes in order once authorised. |
| V10 | Sell at ₦1,000 before a change to ₦1,200 with and without override rights. Repeat with inactive product and incompatible unit. | Authorised price survives. Other cases retain evidence for review. No silent repricing or invalid posting. |
| V11 | Create a customer for credit, sell and collect partially. Fail each predecessor separately. Have P and Q collect the final ₦5,000. | Correct dependency and ID mapping. No duplicate customer, excess settlement or disappearance of a collection. |
| V12 | Sell 7 and 6 from 10 across devices. Repeat a stock intake and fail a line. Compare stock and cost against the owning service. | Both legitimate sales survive at −3. Intake posts once or fully rolls back. No restricted cost exposure. |
| V13 | Compare cash, transfer, split and credit sales, each permitted stock and financial action with online equivalents. Attempt correction and Owner-only action as staff. | Exact matching allocations, balances, evidence and denials. No offline privileged corrections. |
| V14 | Inspect pending, stale, syncing, rejected, revoked and resolved states. Match an existing effect and issue a separate permitted correction. | Truthful next action and linked immutable evidence. Device summaries remain local. Admin sees no private Shop transaction details. |
| V15 | Prepare ready, pending and unreachable devices. Change the target before start and try excluding a device with and without authority and reason. | No false readiness. Only a valid Owner exclusion is recorded and audited. |
| V16 | Start a blind count online, disconnect, search protected records, restart, resume and upload after a competing revision. | No expected totals exposed. Correct draft restored. Stale revision cannot overwrite another count. |
| V17 | Attempt offline finalization, submit a count after abort or finalization and sync earlier work from an excluded device. | No closed evidence changes. Late operations follow existing authority and association rules. |
| V18 | Change origin with pending work, lose a phone and recover a replacement. Check sequence continuity, access and outstanding records. | No cookie copying or silent loss claims. Unavailable work is identified, escalated and reconciled where possible. |
| V19 | Upgrade shell, Dexie and command versions with open tabs, pending work and unresolved outcomes. Interrupt each migration and retry. | All recoverable IDs, facts, dependencies and drafts remain intact. Old and new clients converge safely. |
| V20 | Restore a prior server generation, retaining some receipts and losing another. Reconnect pending devices. | Exchange pauses, surviving evidence is matched and ambiguous records require review. No mass replay. |
| V21 | Inspect health as Owner and Admin, lose a device connection, test support access and compare Audit with redacted logs. | Last known and unknown states are distinct. No secrets, cross-Tenant data or unearned authority. |
| V22 | Run an outage through close of business and reconciliation on phone and desktop. Rehearse stop, compatible rollback and restart. | Counts, money and stock reconcile. Recovery is repeatable. Measured budgets, layouts, regressions and outstanding issues are documented. |

The eight supplementary register checks correspond in order to V02, V05/V08, V10–V12, V11, V03/V04/V09, V04, V15–V17 and V05/V18–V20. Repeat relevant cases with a slow connection, small screen, keyboard navigation and an older supported client.

## Evidence and sign-off

Copy one row per run. Record partial, failed, blocked and repeated cases independently. A run without evidence stays pending.

| Case / WP | Revision, time and environment | Actor, scope and fixture | Steps and expected result | Observed result and record deltas | Evidence reference | Status, issue and reviewer |
|---|---|---|---|---|---|---|
| | | | | | | |

For closure attach the fixture ledger, redacted comparisons, performance measurements, issue and retest log, pilot result, rollback rehearsal and Owner decision. Approval of the strategic plan is separate from release approval.
