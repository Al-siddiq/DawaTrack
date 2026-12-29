# Phase 10 — Offline PWA, Devices and Operation Synchronization

Strategic implementation plan · 29 December 2026 · Proposed for Owner review

[Decision register](Phase_10_Offline_Operations_Decision_Register.md) · [Decision coverage and verification register](Phase_10_Traceability_and_Verification.md) · [Roadmap](../DawaTrack_Strategic_Phased_Implementation_Roadmap.md) · [Technical blueprint](../DawaTrack_Technical_Blueprint.md) · [Schema §16](../DawaTrack_Database_Schema_Design.md)

## 1. Outcome and boundaries

A prepared Shop phone must open during an outage, identify its operator, save permitted work, survive a normal restart and explain what still needs sending. When two phones reconnect, each legitimate transaction has one business effect or an explicit outcome that can be investigated. The server remains authoritative for posting, permissions, financial records, costing and reconciliation. A saved transaction, a confirmed server posting and a fully refreshed device are three different facts.

D01–D12 are Owner-approved directions. D13–D28 are delegated engineering decisions. This plan assigns work and checks to those decisions. It does not mark any package delivered or verified. The proposed interfaces below must be reconciled with the existing code in WP1.

**Starting point.** Main 7f23d864 contains WP6. The accepted Phase 9 WP7 revision 85d9e7f8 in PR #69 includes Admin protection and generated asset changes. The register was reviewed at 7864e3e9 in PR #70. Before implementation record the actual integrated revision, reconcile differences and confirm which generated assets ship. Do not silently omit WP7 or reintroduce its changes in a Phase 10 feature patch.

**Excluded.** Offline Platform Admin, first login, account or permission management, product master writes, independent customer creation, authoritative reporting, reversals and corrections, starting or finalizing reconciliation, indefinite grants, raw table replication, background messaging and native apps. Unlisted actions stay online. No automatic server-side fallback for a command already saved locally.

## 2. Delivery order

Use twelve independently reviewable packages. A prerequisite means its contract and required behaviour must be available before the dependent package can pass. The numbers give a safe serial order. Packages sharing a prerequisite can be designed together.

| WP | Deliverable | Depends on | First observable result |
|---|---|---|---|
| 1 | Command and data contracts | Accepted Phase 9 baseline and decisions | A traceable route from each allowed action to its server effect |
| 2 | Branded installation and safe shell | 1 | Cold offline launch to a locked screen |
| 3 | Trusted device and user access | 1–2 | A provisioned user unlocks a protected workspace |
| 4 | Durable local storage and projection | 1–3 | Confirmed local work survives restart in isolated fixtures |
| 5 | Bootstrap, pull and acknowledgement | 3–4 | A complete, scoped offline reading experience |
| 6 | Outbox, push and receipts | 4–5 | A controlled real command survives a lost reply exactly once |
| 7 | Sales, customers and debt | 6 | A credit sale and later collection converge |
| 8 | Inventory and financial movements | 6 | Stock and money changes reconcile to the existing ledgers |
| 9 | Status, conflict handling and oversight | 7–8 | Operators can resolve exceptions without rewriting evidence |
| 10 | Reconciliation and late activity | 5–9 | Counts survive an outage without altering finalized evidence |
| 11 | Upgrades, domain transfer and recovery | 2–10 | Pending work survives supported updates and safe recovery |
| 12 | Integrated verification, pilot and closure | 1–11 | Owner receives release evidence and a rollback procedure |

**Milestones.** WP2 is a shell only. WP5 may demonstrate scoped reads with fixtures. WP6–8 enable writes only in isolated verification environments. WP9–11 complete safeguards before pilot use. A finished feature package does not by itself authorize production offline entry. Build storage, status, blind-read checks and compatibility controls when their data first appears. The later packages exercise them together.

## 3. Shared engineering contract

- Extend CI4 modules and the existing Vue Shop workspace. Keep domain calculations in their existing services. Edit resources, regenerate tracked assets with the repository build and inspect the diff. Reuse the current Dexie dependency. Follow [API conventions](../api/conventions.md), [writing guide](../ui/plain-english.md) and [change publication contract](../sync/phase-02-change-sequence.md).
- At the start of each WP identify files, functions, owning services, callers and current tests. Write its detailed contract, failure cases and manual guide before coding. Record changed files, migration impact, checks executed, actual results, limitations and revision in the delivery report. Keep one focused PR per reviewable change. Carry open findings forward by ID. Owner review controls acceptance.
- Use existing syntax, build and contract checks. Manual evidence determines readiness. Avoid production data in fixtures. Compare against representative prior-phase MySQL, with isolated accounts, two devices, multiple memberships and a second Tenant. Never infer a pass from a successful build.
- Keep online operation available for unprepared devices whenever current policy permits. A prepared device uses one recording path for eligible actions online and offline. If an offline record might exist, resolve its identity before considering another submission.

### Proposed interface families

Keep the existing API prefix and response envelope. WP1 fixes exact paths, payload constraints, authorization, limits and status codes. These names describe responsibilities, not currently available endpoints.

| Family | Required inputs | Result and failure boundary |
|---|---|---|
| Capability negotiation | Client protocol, schema and command versions, current installation | Compatible versions and limits or safe upgrade instructions. Preserve outstanding work. |
| Provision, renew, revoke | Authenticated actor, verified Device, membership and existing server context | Versioned grant, allowed capabilities, server time and deadline. No PIN or server password in the response. |
| Bootstrap | Authorised scope, version, server-issued page token | Consistent generation, change boundary, scoped pages and completion marker. Invalidate interrupted snapshots safely. |
| Push and outcome lookup | Operation UUID, device sequence, command version, grant reference, generation, dependencies, resource IDs, occurrence context and frozen facts | One scoped outcome per command, correlation and resource mapping. Never return another actor’s receipt. |
| Pull and acknowledge | Generation, server-issued position, allowed page size, applied boundary | Current scoped projections, deactivations and certified next position. Reject future or foreign acknowledgements. |
| Count upload and readiness | Device, session, cutoff, revision, count facts or readiness evidence | Matching active session only. Reject stale updates and preserve the local draft. |
| Health and recovery | Authorised role, affected Device and reason where required | Last known progress, safe action and Audit reference. No unrestricted Shop transaction browser. |

### Storage ownership

| Location | Package | Contract |
|---|---|---|
| MySQL existing | 1, 3, 5, 6 | Reuse registered_devices, sync_generations, sync_changes, domain records and audit_events. Do not duplicate business truth. |
| offline_user_provisions | 3 | Unique Device and membership, same-scope keys, version, capabilities hash and server validation window. Local PIN verifier stays off the server. |
| device_sync_cursors | 5 | Unique Device and generation. Distinguish delivered, locally applied, acknowledged and pushed progress. |
| sync_receipts | 6 | Unique operation UUID and Device/client sequence, actor, original provision evidence, payload hash and bounded terminal result. |
| Dexie | 3–5, 10 | Separate installation metadata and user-protected keys, scoped base projections, outbox, dependencies, overlay, outcomes, coverage, settings and session-bound count drafts. |
| Cache Storage | 2, 11 | Versioned public shell and safe static assets only. No authenticated HTML, API data, credentials or Admin responses. |

For each new server table provide migration, paired SQL, dependency order, foreign keys, uniqueness and index checks, schema notes and a recovery rehearsal. Verify fresh and upgraded databases. Destructive down migrations are never a live rollback for outstanding records. Do not add new server tables without documenting the need and revisiting the schema contract.

## 4. Work packages

### WP1 — Freeze the operation contract

**Scope.** Inspect [routes](../../app/Config/Routes.php), AccessGate, DeviceService, SalePostingService, IntakePostingService, DebtPaymentService, ExpenseService, OwnerMovementService, ChangeSequenceService and reconciliation guards. Trace each allowed action from UI through its transaction, lock order, Audit and final publication. Identify server drafts, online previews, idempotent paths and independent commits that cannot safely be wrapped.

**Deliver.** A command catalogue with offline permission, online fallback, payload version, exact money and quantity scales, stable IDs, dependencies, projection effects, business rejections, redactions and correcting action. Include sample request and outcome pairs, transaction diagrams, a resource-to-reader map, a compatibility table and named fixtures. Freeze canonical payload hashing, sequence scope and the grant evidence needed after renewal.

**Exit.** Walk a sale with changed price, credit with a new customer, stock intake, debt payment, reversal attempt and expired grant through the catalogue. No command may proceed without a named owner, denial path, matching online invariant and rollback boundary. Identify how current server draft IDs will map to offline IDs. No runtime changes in WP1.

### WP2 — Installation and offline startup

**Scope.** Extend [ShellController](../../app/Controllers/Web/ShellController.php), [registration](../../resources/js/shared/register-service-worker.js) and the [manual Service Worker](../../public/service-worker.js). Inventory runtime imports, icons, CSS, fonts and fallback navigation. Keep a strict allowlist and bypass non-GET requests, authentication, APIs, Admin and unknown routes.

**Deliver.** Branded manifest and installation instructions for platform and custom domains. Precache a versioned shell as a complete unit, retain the last working version on failed install and defer activation when a client is busy. Offline navigation opens a safe locked shell. Cache public branding by version and origin. Show a clear first-time internet requirement until WP5 certifies data readiness.

**Exit.** Cold-launch both hosts after restart, break one asset during upgrade, check an unprepared device and inspect caches after Shop logout and Admin use. No private response, cross-host branding or false readiness. Preserve CSP and ordinary online navigation.

### WP3 — Device trust, PIN and expiry

**Scope.** Extend [DeviceService](../../app/Modules/Device/Application/DeviceService.php) and the Device UI. Bind a provision to the exact verified Device, Tenant, Shop, user and membership. Check active role, permissions, plan and lifecycle. Existing Device proof remains server-controlled. Implement the first protected local metadata schema here, then extend it in WP4.

**Deliver.** Provision, refresh, revoke and recovery flows with Audit. Use slow salted local PIN verification, separate protected user keys and reviewed platform cryptography. Document key recovery before allowing PIN reset. Enforce six or more digits, five minutes of inactivity, immediate account-switch lock and online reauthentication after five consecutive failures across restarts. Hide sensitive views while backgrounded.

Use the earlier of 72 hours from trusted validation and entitlement expiry. On ordinary expiry retain permitted reads and pending work. Known revocation or closure locks the affected data. Clock rollback or uncertain time requires online validation for new work. Preserve verifiable original lease evidence for delayed submissions. Treat uncertain eligibility as reviewable.

**Exit.** Exercise two users, changed permissions, revoked Device, expired plan, earlier legitimate work, clock rollback, failed PINs, background/resume and reset with pending data. Verify no key replacement strands outstanding work or transfers authorship. A lost device cannot be remotely wiped while disconnected.

### WP4 — Local database and working balances

**Scope.** Build versioned Dexie repositories behind Shop-facing interfaces. Separate Device-wide sequence allocation from membership-scoped records. Make projections recomputable from the last covered server base and pending eligible effects. Include private-field rules, stale markers, local slip references and control restrictions in every selector.

**Deliver.** Store and index map, quota handling, persistence request, migration path, atomic draft confirmation and deterministic projection examples. Allocate UUIDs, sequence, frozen facts, dependencies and local effects together. Across tabs ensure one completion per draft. Never report a successful save after a failed transaction. Keep editable drafts effect-free.

**Exit.** Start with 100 units, sell 5 and 3, receive 20 and show 112 after restart. Reapply fixtures without duplication. Interrupt confirmation, double tap, fill storage, switch users and rebuild the overlay. Show no partial effects, exposed private values or erased prior work. Use isolated fixtures until transport exists.

### WP5 — First download, incremental refresh and acknowledgement

**Scope.** Extend [ChangeSequenceService](../../app/Modules/Sync/Application/ChangeSequenceService.php) through scoped read services. Use an internally consistent snapshot boundary with catch-up before activation. A current aggregate may already include later effects. Define correlation and coverage before merging it with local work. Notifications carry identity, not full rows.

**Deliver.** Cursor migration, bootstrap pages, resumable staging, ordered pull, local atomic apply and subsequent acknowledgement. Include Tenant-wide and Shop-specific records, field filtering, deactivations and refreshed branding. Rebuild membership coverage on grant change. A device cursor alone cannot certify a user dataset. Handle filtered pages using certified positions, never guessed sequence increments.

**Exit.** Mutate data between pages, lose the acknowledgement, repeat pages, change roles and switch Tenant. Verify no skips, duplicate effects, leaked fields or partial snapshots. Cold launch only claims offline readiness after shell, valid grant, schema and scoped data all pass. Keep unsupported writes disabled.

### WP6 — Ordered submission and durable outcomes

**Scope.** Implement the protocol using one existing permitted command in isolation, such as an expense. WP8 completes its trader workflow. Use one sender per installation across tabs, safe takeover after interruption and a monotonic Device sequence. Authenticate before exchange. Push before routine pull. A user waiting for a prior actor needs a private recovery action, never impersonation.

**Deliver.** Receipt migration, scoped outcome lookup, dependency scheduler, manual send and automatic triggers on save, launch, focus, reconnect and active intervals. Apply jittered retry delays capped at five minutes subject to longer server instructions. Pause on identity, version or deterministic failures. Keep exact IDs and payload across retries.

Within one owning transaction arbitrate uniqueness, apply domain effects, Audit and changes and commit ACCEPTED. Deterministic failure commits only REJECTED or NEEDS_ATTENTION and suitable Audit. Roll back transient failures. No persistent processing receipt. Replay the identical winner after concurrent delivery. Reject and audit altered content. Terminal outcomes consume sequence positions. Unknown gaps stop processing. Give blocked dependants an authorised terminal disposition.

**Exit.** Race two senders, drop a successful reply, interrupt after each transaction stage, fail Audit and publication, change payload under one UUID and simulate a missing predecessor. Verify one business effect, no partial commit and no false success. Confirm a correlated pull before retry never doubles the displayed amount.

### WP7 — Sales, credit and debt payments

**Scope.** Adapt [sale entry](../../resources/js/components/sale-draft-panel.js), [posting](../../app/Modules/Sales/Application/SalePostingService.php), CustomerService and DebtPaymentService. Reuse validated domain logic behind existing server draft and preview flows. Do not queue a series of UI HTTP calls. Complete a sale with its lines and allocations as one business command. Keep a newly required customer and subsequent debt collection as linked commands.

**Deliver.** Local baskets, cash, transfer and split amounts, unpaid balance, provisional customer restricted to credit need, payment against an identifiable bill and local slip linked to the confirmed reference. Preserve actual price, unit, permission evidence and resource identity. Recalculate totals and costing on the server. A transfer entry does not certify bank settlement. A reprint has no business effect.

**Exit.** Exercise changed prices with and without override rights, deactivation, failed customer creation, a customer accepted before a failed sale, partial payments and duplicate collection of the same ₦5,000. Check stock, receipts, cash, debt, Audit and server changes against the online equivalent. Two legitimate sales of 7 and 6 from 10 may result in −3. Never discard a sale simply to prevent that balance.

### WP8 — Stock and money movements

**Scope.** Map IntakePostingService, ManualMovementService, ExpenseService, OwnerMovementService and their existing participants to the same recording path. Include stock intake for existing products, damage, expiry, stock withdrawal, ordinary expense, Owner withdrawal and Owner introduction. Preserve channel, reason, cost visibility, permission and control restrictions separately for each.

**Deliver.** Offline forms, exact units and decimal calculations, multi-line intake atomicity, permitted projected quantities, local activity and linked outcomes. Keep server valuation and costing authoritative. Deny opening balances, product changes, thresholds, adjustments, reversals and corrections offline. Revalidate changed products and active controls.

**Exit.** Test each command against an online equivalent, including a failed line in a multi-product intake, concurrent sale and intake, duplicate delivery and unauthorised Owner movement. Verify quantities, cost basis, cash versus transfer effects and one set of Audit/change records. Never expose restricted purchase costs in a local summary.

### WP9 — Exceptions, trader status and oversight

**Scope.** Complete the shared status surfaces introduced with local saves. Distinguish connectivity, pending count, last successful refresh, rejected records, blocked dependencies and reviewable conflicts. A device refresh cannot certify the whole Shop. Limit local summaries to the current authorised scope with pending totals shown separately.

**Deliver.** Phone-first exception cards with safe references, reason, next action and role restrictions. Offer retry of the same uncertain submission, match to existing evidence, reasoned disposition or a separate linked authorised correction online. Preserve original actors, receipts and decisions. No untracked edit or automatic debt allocation. Owner sees last known Device progress and unknown states. Platform Admin gets scoped diagnostics only.

**Exit.** Resolve a price exception, duplicated payment and prior-user sequence blockage. Verify that a staff member cannot grant an override, a corrective command is linked once, no confirmed total includes rejected work, and no “Up to date” appears with incomplete acknowledgement or review. Test phone, tablet, desktop and keyboard navigation.

### WP10 — Reconciliation and controls

**Scope.** Integrate [ReadinessProof](../../app/Modules/Reconciliation/Application/ReadinessProof.php), [BlindReadPolicy](../../app/Modules/Reconciliation/Application/BlindReadPolicy.php), control services and [LateOperationAssociation](../../app/Modules/Reconciliation/Application/LateOperationAssociation.php). Check all relevant Devices and users against the active generation, required position, outstanding work and current control. An online proof alone is insufficient. Recheck before cutoff.

**Deliver.** Online start, reasoned Owner exclusion and Audit, persistent device restrictions, a scoped counting dataset and durable physical count drafts bound to session, cutoff, Device, actor and revision. Protect blind counts across summaries, search, previous controls, cached records and pending previews. Keep counts separate from business postings. Reconnect to upload, commit, review or finalize. Require fresh authority to lift controls.

**Exit.** Test ready, pending, stale and unreachable Devices. Start online, disconnect, count, restart and resume. Race a second counter, abort and finalize separately. Reject stale or misbound drafts without discarding them. Submit late cash and stock activity after exclusion and verify current posting and association without changing finalized evidence. Confirm blind values cannot be inferred through other screens.

### WP11 — Upgrades, lost devices and recovery

**Scope.** Exercise cross-version compatibility, activation, origin changes, credential recovery and restored servers using the protections built in WP2–10. Coordinate tabs and pause sending before migration. Inventory affected installations and users before retiring a host.

**Deliver.** A compatibility table, staged migration and rollback guide, recovery decision tree, domain transition checklist and restore rehearsal. Verify IDs, sequence continuity, dependencies, drafts and unresolved outcomes before activation. A new origin requires new preparation. A replacement phone cannot retrieve records that existed only on a lost device. Report unknown work explicitly.

On generation mismatch stop ordinary exchange, preserve evidence and rebuild the authorised snapshot. Compare original operation IDs with surviving receipts and business records. Missing evidence after restore requires review. Never replay the queue indiscriminately, reset sequence identity, copy Device cookies or tell users to clear pending storage.

**Exit.** Upgrade with open tabs and unsent work, interrupt the migration, change host with a missing phone, reset credentials and restore a database missing a receipt. Verify recoverable work survives, unknown outcomes are isolated, affected identities are revalidated and ordinary activity resumes only after reconciliation. Document irreversible loss honestly.

### WP12 — Integrated verification and release

**Scope.** Run the [verification register](Phase_10_Traceability_and_Verification.md) on a representative restored database and intended hosting topology. Include both domains, affordable phones, desktop, two browsers or installations, genuine disconnection, slow connections, concurrent users and an older supported client. Recheck existing online workflows, shop isolation and Admin security.

**Deliver.** Evidence register, security and privacy review, measured capacity report, known limitations, deployment and recovery procedures, support instructions, trader guide and closure record. Measure cold launch, snapshot bytes and duration, local confirmation latency, queue drain time, storage use, database query plans and locking under representative volumes. Record hardware, dataset and network for each result. WP1 defines test volumes and acceptable budgets against a measured baseline. Do not claim speed from fixture tests.

**Exit.** Reconcile transaction counts and exact amounts per Shop, receipts, stock, debt, Audit, change feed, cursor and finalized sessions. Resolve and retest all critical/high security, privacy or integrity issues. No unexplained missing or duplicated effect, unauthorized action, inaccessible pending work under supported upgrades or unresolved release blocker. Owner explicitly accepts the phase after reviewing actual evidence.

## 5. Rollout and stop conditions

1. Rehearse schema additions and restoration on a disposable copy. Confirm earlier online clients continue to work. Deploy compatible readers and server validation before enabling writers.
2. Verify the shell and scoped reads with offline writes disabled. Enable a controlled Shop pilot only after WP11 and the pre-pilot security, integrity and recovery checks. Record participating Devices and support contacts.
3. Compare daily Shop results and outstanding work through a complete outage, reconnect and reconciliation cycle. Expand only after pilot evidence and release authorisation. Keep old command readers while supported pending work exists.
4. Stop expansion immediately for cross-user disclosure, duplicate effects, silent loss, broken locks, unsafe migration or changed finalized evidence. Disable new affected entries where reachable, preserve stored work and keep safe outcome lookup available. A disconnected phone may continue within its grant. Communicate directly with affected operators through approved channels.
5. Restore compatible assets and services together. Reconcile in-flight records before a data restore or generation change. Never drop receipts to roll back an application build. Record incident, affected IDs, authoritative outcomes, corrective actions and retest evidence.

## 6. Handover

Update the roadmap, module map, API conventions, permission catalogue, security foundation, database notes, paired SQL and migration register as applicable when each capability ships. Keep decisions, compatibility limits and operating procedures linked. A plan approval starts WP1 contract work. It does not imply implementation, production rollout or Phase 10 closure.
