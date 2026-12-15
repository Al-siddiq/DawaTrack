# Phase 9 WP3 — Manual verification guide

**Status** Owner confirmed PASS for all 15 cases on 15 December 2026. See the [engineering report](WP3_Implementation_Report.md) for automated coverage. See the [implementation contract](WP3_Subscription_and_Entitlement_Operations_Contract.md) for the proposed rules. All three decisions were approved.

## Preparation

Use disposable MySQL 8.4 data and synthetic accounts. Record the tested commit, PHP version, database version, server UTC instant and browser. Use an authorised Platform Administrator, a restricted administrator, an Owner and Staff. Prepare separate active, pending, suspended and closed businesses. Keep a second browser session for concurrency. Record starting period, event, Audit and sync counts per fixture. Use actual public references in private test notes and redact personal or secret data in shared evidence.

| Case | Action | Expected observation |
|---|---|---|
| 01 | Complete WP2 activation. Review Trial at its start, one microsecond before its end and at its end using controlled test time. | One 30-day Trial. Gate, Plans, directory, dashboard and Shop agree. Exact end excludes the old period. |
| 02 | Extend latest Trial by 1 and 30 whole days on separate fixtures. Try zero, partial, 31 days, paid extension and a second initial Trial. | Only valid extensions append a contiguous Trial. Old records stay unchanged. Rejections write nothing. |
| 03 | Schedule Starter after Trial. Renew Starter before expiry and on a separate lapsed account. | Continuous start equals the previous end including fractions. Late renewal preserves the uncovered gap under decision 2. |
| 04 | Upgrade Starter to Growth. Inspect old and new records, access at the switch, and access after the new period ends. Try overlapping another booking. | Apply decision 1. Old evidence is unchanged, only one effective plan exists, old access never resumes and unrelated overlap fails. |
| 05 | Attempt Growth to Starter with three Staff, then two. Try adding or reactivating a third before the switch. Repeat Trial to Starter. | Refuse above-cap changes, explain the applicable date and limit, follow decision 3. No automatic Staff removal. |
| 06 | Review an invalid date, reversed dates, inactive plan, unknown operation, missing reason, 121-character reference and unsupported price override. | Field errors and no period, event, Audit or sync insert. Corrected input can be reviewed again. |
| 07 | Preview a valid operation, cancel it, then repeat and confirm. | Preview and cancellation are read-only. Saved dates, price, capacity and access match the confirmed decision. Exactly one corresponding event, Audit and sync change. |
| 08 | Submit the same reviewed change in two sessions. Change a plan or Staff count between review and save. Simulate loss of the successful response. | One valid write at most. Stale state requires review. Refresh resolves the saved period without appending another one. |
| 09 | Simulate an event, Audit and sync write failure separately on test infrastructure. Retry after recovery. | Each failure rolls back the complete operation and releases locks. A later valid operation succeeds once. |
| 10 | Compare pending, active, future-only, expired, suspended, inactive Shop and closed accounts. Try an ordinary Shop write and a permitted read in each. | Access and explanation match lifecycle precedence. No period reopens a closed or blocked business. Expiry preserves authorised history. |
| 11 | Inspect more than 50 periods and events, including equal timestamps, across two businesses. Change selection while loading. | Stable pages without duplicates, cross-business data or stale selections. No internal IDs. Old price and Staff snapshots remain unchanged. |
| 12 | Run the controlled expiry command twice for expired, current, superseded and continuously renewed periods. | Only eligible periods gain one expiry event, Audit and change. Second run adds zero. Access is identical before and after. |
| 13 | Run two expiry workers at the same cutoff. Repeat with an invalid operator and an injected failure. | No duplicate expiry evidence. Invalid operator adds nothing. Failed period remains eligible for a clean retry. |
| 14 | Repeat read, preview and save signed out, as Staff, as Owner, with missing permission and with expired MFA. | Each protected action is denied. No state change. Valid Admin session and recent MFA restore permitted operations. |
| 15 | Check 320, 360 and 390 px widths, tablet, desktop, keyboard navigation, 200% zoom, slow connection and offline state. Reopen WP2 onboarding and Tenant details. | Readable summaries, usable confirmation and error focus. No offline submission or new local persistence. Existing workflows remain usable. |

## Evidence and handover

For each case record case ID, fixture, actor role, UTC time, expected and observed outcomes, before and after counts, evidence link, result and reviewer. Use PASS, FAIL, BLOCKED or NOT RUN. Attach failures and repeat affected cases after fixes. Keep credentials, session values and mail links out of evidence.

Before acceptance run PHP lint, PHPUnit, route checks, frontend contracts and the source build. Compare generated assets. Inspect MySQL query plans and query counts for long timelines and expiry batches. Report exact revision, outstanding risks and Owner decision in the WP3 PR.
