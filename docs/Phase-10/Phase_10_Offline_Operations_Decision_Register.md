# Phase 10 — Offline operations and synchronization decision register

29 December 2026 · Revision 1 · Planning baseline for DawaTrack

The Owner approved D01–D12 together and delegated the remaining policy choices. D13–D28 are engineering decisions under that delegation. They have not received separate Owner sign-off. This document specifies future behaviour. It makes no claim of implementation, field testing or release.

The goal is simple. A trader can record essential work during an outage, reopen the application and see what is still waiting. The Shop can account for each submission once and explain every exception.

## Authority and scope

Read with the [roadmap, Phase 10](../DawaTrack_Strategic_Phased_Implementation_Roadmap.md), [technical blueprint, §§6, 8, 11.3 and 12.7](../DawaTrack_Technical_Blueprint.md) and [schema design, §16](../DawaTrack_Database_Schema_Design.md). Existing domain services determine permissions, amounts, costing, locks, Audit and posting. No offline path may expand those rules. A conflict with an existing invariant blocks that command until resolved and documented.

Reviewed against main at 7f23d864 and the accepted Phase 9 work in PR #69 at 85d9e7f8. Recheck the merged baseline before implementation. The decisions apply to the Shop PWA. Platform Admin stays online. No native application, raw database replication, background messaging or new payment processing is included.

## Owner-approved directions

| ID | Decision | User-visible result |
|---|---|---|
| D01 | Record eligible operations locally first, even online, on a prepared installation. | A local save succeeds only after durable storage commits. Server confirmation is a separate status. |
| D02 | Limit offline entry to 72 hours from server validation or the earlier entitlement deadline. | At expiry retain pending work and permitted read-only access. Require reconnection for new work. |
| D03 | Each provisioned user has a device-specific PIN of at least six digits. | No shared Shop PIN or cached server password. |
| D04 | Allow essential daily operations only. | Use the explicit list below. Other actions require internet. |
| D05 | Preserve actual authorised sale prices and the evidence behind them. | Never silently reprice a completed sale. See D15 for changed prices. |
| D06 | Synchronize automatically and offer “Send now”. | Try after saving, opening, resuming, reconnecting and periodically while active. No dependency on a closed browser running. |
| D07 | Support individually authorised users sharing a device. | Keep separate views and attribution. Switching accounts preserves protected work. |
| D08 | Protect pending work during domain changes. | Check each affected installation before retiring an origin. |
| D09 | Use existing permissions for resolution with Owner oversight. | Staff see an understandable next step. Sensitive corrections require the authorised role. |
| D10 | Only limited, clearly dated local summaries. | Show permitted local activity, pending totals and last refresh. Shop-wide reports and profit require a connection. |
| D11 | Request persistent storage, monitor capacity and provide recovery. | Warn before loss. Never advise clearing data while records are outstanding. |
| D12 | Preserve pending work across upgrades. | Protect drafts, operation identity, dependencies and unresolved outcomes during migration. |

## Operation policy

**D13 — Explicit eligibility.** Check the authorised dataset, current local grant, expiry, applicable control and business prerequisites before enabling any operation. Recheck on the server. Unlisted actions default to online. An installation that is not ready may use existing online workflows when connected. Never fall back to a second online submission after a local save or uncertain reply.

| Area | Allowed on a prepared device | Requires a connection |
|---|---|---|
| Products and stock | Search cached active products, see permitted projected quantities, record intake for existing products, damage, expiry and stock withdrawal | Product creation, editing, deactivation, opening balances, threshold changes, adjustments and reversals |
| Sales | Local baskets and completed sales with cash, transfer, split receipts and unpaid credit balance | Returns, cancellation, replacement, corrections and reopening server drafts |
| Customers and debt | View permitted cached customers and bills, add a customer needed by a credit sale, record payments against identifiable obligations | Standalone registration, profile editing, merging, debt adjustments and corrections |
| Financial movements | Ordinary expenses and permitted Owner withdrawals and introductions under existing role and channel rules | Reversals, corrections, opening cash and other setup |
| Reconciliation | Continue physical counts for a previously downloaded, active session | Start, exclude, upload, commit, review, adjust, abort and finalize |
| Administration | Read permitted cached Shop identity and settings | First login, granting access, device management, Staff, plans, domain changes, administrative actions and authoritative reporting |

**D14 — Local completion and receipts.** A draft can be edited and has no stock or financial effect. Confirming once freezes the submitted facts, allocates the operation, records dependencies and updates the local projection in one IndexedDB transaction. Prevent double taps and concurrent completion of the same draft. Display “Saved on this phone. Waiting to send.” Any permitted local slip carries a stable local reference and pending label. On acceptance link it to the server record. Reprints never post again. Transfer means an amount recorded by the trader and does not certify bank settlement. Credit is the unpaid balance. Use exact decimal quantities and amounts and the same rounding and validation as the owning services.

**D15 — Prices, product changes and costing.** Snapshot product UUID, unit, last synchronized price and version where available, actual unit price, quantity and permitted override evidence. At entry, restrict intentional overrides to authorised actors. At submission use the existing price check. If ₦1,000 became ₦1,200 and the seller lacks current override authority, keep the ₦1,000 evidence for review. Do not invent an override, post at ₦1,200 or silently lose the sale. A deactivated product or incompatible unit also requires review. Recompute totals and cost basis through the server services. Preserve legitimate negative stock caused by concurrent sales under existing inventory rules. This does not waive restrictions on other movements.

**D16 — Credit and dependencies.** Create a provisional customer only with a confirmed credit sale. Save the linked commands together locally, with stable resource UUIDs. Process customer, sale and any subsequent payment in order. Link new debts to their originating sale. Failure of a prerequisite blocks dependent effects. If customer creation succeeded but the sale did not, retain that customer reference for resolution. Never create a duplicate or merge automatically by name or phone. Two devices collecting the last ₦5,000 cannot settle ₦10,000 against the same bill. Preserve the second collection for review without silently reallocating or reducing it.

## Identity and data protection

**D17 — Provisioning and local lock.** Require online authentication, active membership, registered Device proof, correct Shop and an explicit successful provision before offline use. Registration alone is insufficient. Bind the grant to Tenant, Shop, Device, membership, user, provision version, capabilities, server time and deadline. Store only a salted, slow, device-specific PIN verifier locally. Protect sensitive local content with reviewed platform cryptography and separate user keys. Keep the server Device credential out of script-readable storage. Never log PINs, passwords, secrets or raw business payloads. Browser storage cannot guarantee protection against a compromised device.

Lock immediately on account switch or explicit lock and after five minutes of inactivity. Hide sensitive views while backgrounded and check elapsed time before redisplay. After five consecutive failed PIN attempts require online reauthentication for that user on that installation. Persist the attempt state across restarts. PIN recovery requires online identity verification and a pending-work recovery check before replacing keys. No automatic erasure.

**D18 — Expiry and revocation.** Anchor time to the last trusted server validation. Restart, PIN unlock and clock edits never renew access. Detect clock rollback or an uncertain deadline and require online validation before new entries. Preserve original lease evidence across renewal. A previously legitimate entry remains eligible after plan expiry. A client timestamp alone cannot establish this. Use server-issued grant evidence, sequence and prior receipts. Where eligibility cannot be established, retain for authorised review. No automatic backdating.

Known revocation, suspension, closure or membership loss overrides cached read access. Lock affected data, stop unauthorised submission and preserve protected evidence for controlled recovery. A disconnected phone cannot learn of revocation immediately. On contact validate access before exchanging data. Never reattribute pending work to a replacement employee or automatically unlock it after reactivation.

**D19 — Shared devices and privacy.** Scope local reads, drafts, caches and outcomes to the origin, Tenant, Shop and responsible membership. Download the minimum permitted fields. Exclude private contacts, cost, profit and protected evidence unless expressly needed and authorised. Rebuild the permitted view after access changes, including newly granted fields. Clear decrypted views on sign-out. Another user cannot submit as the previous actor. If an earlier sequence requires that actor, show a generic device warning and request their return or authorised recovery. Other users may keep saving eligible work locally. Never reveal a colleague’s private details to explain a delay.

## Synchronization and recovery

**D20 — Installation and first download.** Cache only versioned public assets and a safe generic shell. Never cache authenticated HTML, API responses, Admin, login or MFA pages in the Service Worker. Load permitted business data through the protected local database. Use the correct Shop branding and refresh changed assets by version. Mark “Ready to work offline” only after the shell, schema, grant and complete scoped snapshot are usable. Bind paged downloads to one generation and a consistent change boundary, catch up subsequent changes and switch to the completed dataset atomically. An interrupted bootstrap resumes or restarts safely without replacing a usable dataset or pending work.

**D21 — Ordering and retries.** Allocate a permanent UUIDv4 and increasing device-wide client sequence in the same local transaction as each command. Use one sender per installation across tabs with takeover after interruption. Reuse the exact operation ID, actor, payload, dependencies and sequence after a lost reply. Serialize by device and verify prerequisites. Never skip an unknown gap. A terminal decline consumes its sequence without a business effect. Record blocked dependants with an explicit terminal outcome through the authorised protocol so unrelated later commands can proceed. Resolve missing evidence through recovery, never fabricate a receipt.

Push before ordinary pull after access and generation checks. Retry temporary failures with increasing delays, jitter and a five-minute automatic retry cap. Honour longer server retry instructions. Pause for sign-in, unsupported versions, lost authority or deterministic conflicts. Manual retry follows the same rules. A lost connection alone never means a sale failed.

**D22 — Server outcome.** Authenticate and validate scope before returning even an existing outcome. Validate the versioned command, stable payload hash, grant, sequence and dependencies. Use the owning service within one database transaction. Accepted effects, Audit, published changes and terminal receipt commit together. Deterministic rejections and conflicts commit only their terminal receipt and appropriate Audit. Unexpected transient failures roll back. No durable processing state. Concurrent identical submissions replay the winner. Reject and audit reuse of an ID with different content or identity. Do not treat a new ID as a retry.

Use the three planned MySQL tables in schema §16 with existing generation, change and Device records. Keep local projections and queues in Dexie. Validate transaction ownership before enabling each command. Existing sale and intake services expect server drafts. Adapt local completion through their validated domain logic without a second pricing or stock engine, partial posting or independent commits.

**D23 — Pull and projection.** Treat change rows as notifications. Load current authorised aggregates, including Tenant-wide records where applicable, with Shop restrictions and deactivation handling. Use bounded pages and server-issued positions. Apply data, operation correlations and progress atomically before acknowledging. A page filtered by permission can advance only to a server-certified boundary. Device progress never proves an individual user's dataset is complete. Maintain per-user local coverage and refresh on user or permission changes.

Display the last server base plus eligible local effects exactly once. Keep an accepted effect visible until its authoritative replacement is applied. Match by operation or resource identity, including when a pull reveals a sale whose reply was lost. Never apply both. Remove rejected effects from confirmed totals and show unresolved evidence separately. A local stock balance can differ from other devices. Show freshness and avoid claiming global agreement.

**D24 — Resolution and status.** Show connection, locally saved count, last successful refresh and items needing attention separately. “Up to date” requires no unresolved work, no missing acknowledgements and a completed refresh for the displayed scope. Never imply every device has reported. Examples follow.

| Situation | Suggested message | Action |
|---|---|---|
| Reply lost | “We could not confirm this sale. Do not enter it again.” | Check the original reference and retry safely |
| Price conflict | “The price changed. Ask the owner to check this sale.” | Compare original and current price |
| Conflicting payment | “This bill may already be paid. Check the money received.” | Review payments and actual collection |
| Quota or failed save | “This record was not saved. Keep this page open.” | Retain input where possible and offer safe recovery |
| Revoked device | “This device can no longer be used. Contact the owner.” | Lock the installation and follow recovery |

Keep original submissions and outcomes immutable. Reviewers may match an existing record, record a reasoned disposition or issue a new authorised linked command. Verify prior effects before replacement. Record actor, reason, original reference and resulting record in Audit. Owner oversight never grants a bypass. Platform support stays diagnostic and read-only.

**D25 — Reconciliation.** Before cutoff, check relevant active Devices against the generation, required change position, submitted sequence and outstanding work across users. Unknown, stale or unresolved relevant work prevents automatic readiness. Require explicit Owner exclusion with a reason and Audit for unavailable devices. Recheck the target at start. Devices acknowledging a control must observe its restrictions until a fresh server decision releases them. A device excluded while disconnected may still have late records.

Enforce the existing blind-count restrictions on cached lists, search, summaries, prior controls, pending previews and offline navigation. Store physical drafts against session, cutoff, generation, Device, actor and server revision. Never display expected values to a blind counter. Restart must restore the correct draft. Upload after reconnect only to a matching active session. Stale, aborted or finalized drafts stay separate for review. Late legitimate transactions follow server posting and association rules without changing finalized evidence.

**D26 — Storage, domains and device loss.** Request persistent storage where supported. Check capacity before bootstrap and writes. Free replaceable assets first. Never evict unresolved work. On a failed local transaction show failure, with no success slip or projected effect. Site-data deletion or loss of a phone can permanently destroy unsent records. A server backup cannot recover records it never received.

Before planned origin retirement, inventory installations, synchronize all users, resolve pending counts and compare receipts. Prepare the new origin online and verify it before retiring the old one. Never assume a custom domain shares browser storage with the platform domain. For emergency host loss, revoke affected credentials where necessary, document unknown work, reconcile against available evidence and use authorised corrections. Do not copy cookies or export raw browser databases.

**D27 — Updates and server recovery.** Negotiate compatible app, command and schema versions before sending. Keep supported older command readers. Coordinate tabs, pause sending, migrate transactionally and verify counts, IDs and dependencies before activation. If migration fails, preserve old work and provide recovery. Never clear storage as an upgrade step.

On generation mismatch stop ordinary exchange. Preserve all pending and uncertain records, obtain a fresh authorised snapshot and compare original IDs against surviving receipts and business evidence. After a database restore a missing receipt alone cannot prove a transaction never occurred. Route ambiguous items to review. Never automatically replay the entire queue or reuse sequence numbers. Device recovery must check prior identity and sequence continuity before resuming.

**D28 — Operations and release evidence.** Provide the Owner with device freshness, last reported outstanding counts, exclusions and actionable failures. Label old reports as last known. Platform Admin receives scoped health metadata only. Audit provision issue, renewal, expiry, revocation, outcomes, resolution, exclusion and recovery with minimal identifiers. No cross-Shop financial reporting. Keep detailed local and server diagnostics free of sensitive contents.

## Implementation handover

| Source | Constraint to verify before enabling the feature |
|---|---|
| [Service Worker](../../public/service-worker.js) and [manifest](../../app/Controllers/Web/ShellController.php) | Existing lifecycle hooks and branding do not establish offline readiness. Verify cold launch on each origin. |
| [Sale screen](../../resources/js/components/sale-draft-panel.js) and [posting service](../../app/Modules/Sales/Application/SalePostingService.php) | Replace the online-only path deliberately. Preserve sale identity, price permission, control guards and publication order. |
| [Device service](../../app/Modules/Device/Application/DeviceService.php) and [change publisher](../../app/Modules/Sync/Application/ChangeSequenceService.php) | Reuse Device proof, scope, transaction and generation locking. |
| [Change contract](../sync/phase-02-change-sequence.md) and [routes](../../app/Config/Routes.php) | Map each permitted command to its owning service, safe projection and published resources before exposing it. |
| [Blind reads](../../app/Modules/Reconciliation/Application/BlindReadPolicy.php), [readiness](../../app/Modules/Reconciliation/Application/ReadinessProof.php) and [late operations](../../app/Modules/Reconciliation/Application/LateOperationAssociation.php) | Preserve counting restrictions. Current readiness proof alone cannot demonstrate an empty offline queue. |

### Required manual evidence before release

Retain the full roadmap checklist. In addition, run these paired checks on representative phones and desktop. Record revision, actor, Shop, Device, initial balances, steps, expected and observed results, redacted evidence, date and reviewer. All are pending.

1. Interrupt initial download and retry. Verify no premature readiness, then cold-start offline with the correct Shop branding.
2. Complete a sale in two tabs, lose its reply, pull before retry and restart. Verify one sale, one set of effects and no double projection.
3. Compare old-price sales with and without override permission. Compare concurrent legitimate sales with duplicate collection of one debt.
4. Fail a credit prerequisite and verify dependent payments stay unapplied while independent work can progress after terminal outcomes.
5. Switch users with unsent records, remove permissions and reset a PIN. Check privacy, original attribution and recovery.
6. Test clock rollback, lease and subscription boundaries, lost connectivity and revocation. Preserve eligible earlier work and block unauthorised entries.
7. Run a blind count with cached reports, restart offline, exclude another device and submit late work. Verify no exposed expected values or changed finalized totals.
8. Exhaust storage, interrupt migration, change domain and simulate a restored server missing a receipt. Verify safe failure, preserved evidence and no blind replay.

The first implementation deliverable is a command-by-command contract with payloads, permissions, transaction boundaries, compatible versions, recovery paths and acceptance fixtures. These decisions do not authorise deployment or imply completion of Phase 10.
