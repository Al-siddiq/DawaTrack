# WP7 manual verification and Phase 9 closure

**Owner verified the integration scenarios and accepted Phase 9 on 28 December 2026.** See the [closure record](../acceptance/2026-12-28-phase-09-owner-closure.md). Use the [operations guide](WP7_Operations.md). Record revision, environment and UTC. Prepare two isolated Tenants A and B, distinct Shops, named Owners, a restricted administrator, a fully granted administrator and two browser sessions. Use disposable fixtures for closure.

| ID | Actor and steps | Expected result |
|---|---|---|
| 1 | Admin completes MFA, opens dashboard, filters and pages, opens A then B under slow networking | Correct counts and selected detail, no previous transfer name, no Shop financial totals |
| 2 | Onboarding Admin creates a business with branding and platform domain. Owner accepts invitation and signs in | One pending business, then one Trial at acceptance and correct branded Shop |
| 3 | Admin recovers Owner access, then invites replacement. Exercise previous links and sessions before and after acceptance | Recovery invalidates earlier access. Transfer retains current Owner until acceptance, then only replacement has Owner access |
| 4 | Let Trial expire. Owner tries a write. Plan Admin renews and upgrades | Read-only then full access, no overlapping periods, correct events and Audit |
| 5 | Preview and attempt downgrade below active Staff count | Refusal, unchanged Staff and plan |
| 6 | Admin suspends, reactivates and closes disposable Tenant and Shop fixtures separately. Retry access and reopening | Blocked while suspended, policy reevaluated after reactivation, closure terminal |
| 7 | Domain Admin verifies DNS and TLS, activates, switches primary and tests fallback | Correct branding and same Tenant authority throughout |
| 8 | Support Admin enters reason for A, reads detail, tries B, exits and retries. Repeat through expiry | Visible read-only context, logged entry, no B access or stale reuse, no Shop mutation |
| 9 | Admin checks readiness and revokes A Device. Replay proof and inspect history | Proof rejected, Device and Audit retained, B unaffected |
| 10 | Expire MFA then session, attempt requests and reauthenticate separately from Shop | Step-up or login required, no privilege crossing |

## Shared checks

- Repeat on phone, tablet and desktop. Check keyboard use, offline state, refresh, lost replies, back navigation, restricted grants, wrong Shop identifiers, missing CSRF, throttling, error text and cache headers. No secret, unintended disclosure, offline Admin data or dead control.
- With independent sessions race Owner transfers, plan changes, primary switches and lifecycle commands. Repeat submissions. Check final state, reasons, confirmations, Audit and required change publication against each package contract. Force an Audit failure in isolation and verify rollback. Stop and escalate any inconsistency.
- Capture MySQL EXPLAIN on dashboard, directory, access and Audit queries at representative volumes. Compare rows, keys and query counts across page sizes. PlatformTenantDirectoryQuery uses grouped Staff and entitlement joins, LIMIT/OFFSET and descending creation time and ID. Check ties and page drift under inserts. Check PlatformAccessQuery Tenant and Shop restrictions and verify no extra per-row queries.
- Rehearse restoration and release rollback. Verify no duplicate business tables, synthetic memberships, transport or provision operations.

## Evidence register

Append a row per run, including each shared check. The Owner confirmed journeys 1–10 together. The table below is reserved for individual evidence if supplied.

| ID and revision | UTC and environment | Actor and role | Tenant, Shop and fixture | Steps and expected result reference | Observed result | Redacted evidence | Reviewer |
|---|---|---|---|---|---|---|---|

Record unresolved findings, severity, resolution and retest evidence. Closure requires all journeys passed on the intended topology, sensitive actions audited, no outstanding critical or high security or integrity findings and explicit Phase 9 Owner acceptance. The Owner confirmed acceptance on 28 December 2026.
