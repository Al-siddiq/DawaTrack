# Phase 9 WP3 — Subscription and Entitlement Operations

**Status** Proposed for Owner review. WP1 and WP2 are accepted. The baseline is [main at a9c8d61](https://github.com/Al-siddiq/DawaTrack/commit/a9c8d61b800800a739872efcd39d992b37dc3da2) after #62.

This contract covers P9-09 and P9-10 in the [traceability matrix](Phase_9_Requirement_Traceability_Matrix.md), the [Phase 9 delivery sequence](Phase_9_Strategic_Implementation_Plan.md), Technical Blueprint §§12.4–12.9 and Database Design §13. [Manual verification](WP3_Manual_Verification.md) records the evidence required for acceptance.

## Source inventory and delivery order

| Order | Existing source | Finding and change | Cases |
|---|---|---|---|
| 1 | SubscriptionService, SubscriptionQuery, AccessGate and StaffService | Period creation, locks, audit and sync exist. The gate uses gmdate with zero microseconds. Query and Staff checks use UtcTimestamp. Use one UTC instant and one effective-period rule across all consumers. | 01–05 |
| 2 | PlatformOperationsController, Routes.php and resources/js/api/phase-one.js | The POST commits directly. SubscriptionService::state returns the entire Tenant row and unbounded history. Add a safe bounded read and server preview. Return explicit public fields only. | 06–09 |
| 3 | resources/js/admin/app.js and PlatformTenantDetailQuery | The Plans adapter creates empty history and event arrays. Tenant detail shows one next period and three historical periods. Form choices are hard-coded and confirmation repeats entered values. Load actual plans and page through periods and events on demand. | 06–11 |
| 4 | RecordSubscriptionExpiries and SubscriptionService::recordExpiries | Per-period lock and duplicate check exist. Each run reads every expired row, including previously processed history. Select outstanding candidates in bounded batches and recheck under lock. | 12–13 |
| 5 | PlatformDashboardQuery, PlatformTenantDirectoryQuery, ShopController and WP2 onboarding | Align counts, Shop access and Staff capacity with the same period interpretation. Preserve existing Shop permission checks, Trial creation and public API compatibility. | 01–05, 14–15 |

## Decisions for Owner review

The following are proposals. Until approved, the current runtime rules remain in effect.

1. **Immediate paid upgrades.** The blueprint permits them but the current overlap query rejects them. Permit only an explicit upgrade of the current paid plan with a higher Staff allowance. Use server time under lock. The new period must cover at least the remaining paid time. Reject a collision with any later booking. Preserve the old row and original end, use the existing supersedes link and UPGRADED event to derive its earlier effective end. Never resume the old period. An alternative is to retain scheduled upgrades only.
2. **Late renewal.** The existing exact-boundary check would backdate a lapsed renewal. Start a lapsed paid renewal at the new effective date. Preserve the gap as read-only where lifecycle permits. Continuous renewal still starts at the exact prior end.
3. **Scheduled Staff reduction.** Current code tests only DOWNGRADE at booking and only the current plan when adding Staff. Check every transition to a lower cap, including Trial to Starter. While a lower limit is scheduled, refuse additions or reactivations that would breach it. Explain the date and allowance to the Owner. Never remove Staff automatically. If early restrictions are unacceptable, defer the lower-plan decision to the switch date.

## Period and access rules

Use half-open intervals [start, end) at DATETIME(6) precision. Resolve UTC once per operation. Do not round an inherited boundary through a browser minute field. Validate real calendar dates and offsets. Treat an unapproved overlap or multiple effective periods as an integrity conflict. Display the conflict and withhold mutation until resolved. Do not silently pick a winning row.

| Operation | Allowed change |
|---|---|
| ACTIVATE | Start paid service after activation of the business. Keep the WP2 Trial intact. A paid period may follow the Trial at its end. Do not use activation to bypass an existing paid transition or a Staff cap. |
| RENEW | Same paid plan, contiguous if still covered. Apply decision 2 after a lapse. |
| UPGRADE | Higher paid allowance. Schedule at a free boundary or apply decision 1. |
| DOWNGRADE | Lower paid allowance, at a free boundary, subject to decision 3. |
| EXTEND | Latest period must be Trial. Use its exact end and add 1–30 whole days under the existing extension rule. Reject paid extensions and Trial renewal through other actions. |

Preserve the accepted initial 30-day Trial. Staff caps come from immutable snapshots. The seeded allowances are five for Trial, two for Starter and five for Growth. The Primary Owner does not count as Staff. Use the selected plan's price and NGN currency snapshot. No operator override of price, automatic billing, proration, card data, plan editor, new schema or offline policy is proposed.

CLOSED takes precedence over all dates. A suspended Tenant, inactive Shop or incomplete onboarding blocks normal access. A period cannot reopen a business. For active businesses, a current entitlement permits FULL access subject to role permissions. Without coverage, READ_ONLY permits the existing approved reads and blocks ordinary writes. Show effective access separately from plan status. Prevent new periods on closed or unactivated businesses. Preserve any administrative scheduling permitted during suspension without changing blocked access.

## Admin workflow and API

Keep the existing Plans workspace, components, wording guide and Tenant context. Require the existing platformAdmin filter with platform.subscriptions, valid session and recent MFA for every detailed operation. Preserve existing CSRF and throttle controls. Public Tenant UUIDs only. Keep directory summaries on their existing permission. Never return database keys, unrelated Tenant fields or payment secrets.

Under `/api/v1/platform/operations/tenants/{tenantPublicId}/subscriptions` register explicit routes before generic lifecycle routes.

- **GET** returns an as-of instant, Tenant and Shop status, current access and explanation, Staff usage, active plan choices, current and next period, and paginated history or events. Default 20, maximum 50. Use stable time and ID ordering with public cursors. Link events to periods by public UUID. Show original and effective dates, price and allowance snapshots, event type, reason, recorded time and bounded reference. Load details for the selected Tenant only.
- **POST /preview** accepts operation, plan_code, starts_at, ends_at, reason and optional external_reference. Use explicit immediate mode only if decision 1 is approved. For inherited starts resolve the boundary on the server. Require a trimmed reason under SensitiveReason and at most 500 characters. Limit the reference to 120 characters. Reject unsupported fields and malformed values. Return the proposed period, Staff impact, price, access now and at the boundary assuming unchanged lifecycle, and the expected predecessor and plan snapshot. No writes.
- **POST** retains the current create route. Submit the reviewed values with explicit confirmation and expected state. Reread and revalidate under lock. Reject stale previews, changed plans, changed predecessor, changed lifecycle or incompatible Staff counts. Return a bounded receipt with new public period ID and effective dates. Refresh the timeline separately. A failed refresh must not be presented as a failed write.

On missing authentication or permission use the existing 401/403 responses. Return 404 for missing Tenant, 422 for malformed input, 409 for stale or conflicting state including overlap, and a safe 500 for failed persistence. Preserve established error codes including SUBSCRIPTION_OVERLAP and CLOSED. Keep errors near the relevant form. Never echo raw exceptions. On a lost reply, refresh and compare the submitted operation, target, plan, dates and reference before offering another action. Avoid automatic replay. Bind inherited start to the reviewed predecessor so a retry cannot append another period.

## Transaction and expiry controls

Keep the global membership lock before the per-Tenant subscription lock, then start a transaction and lock the Tenant row. Read the Shop, active plan, effective periods and Staff count consistently. Enforce the transition again. Append exactly one subscription, matching event, reasoned platform Audit and sync change on the same connection. Retain CREATED, RENEWED, UPGRADED, DOWNGRADED and EXTENDED with their existing subscription.* actions. Roll back the complete write set on failure. Release acquired locks in reverse order on every exit.

Keep `php spark subscriptions:record-expiries <admin-user-id>` under controlled scheduling. Validate the existing administrator authority. Capture one UTC cutoff, select unrecorded ended periods by stable end and ID in bounded batches, and recheck under the existing expiry lock. Exclude periods replaced early from normal expiry. Record EXPIRED, subscription.expired_recorded and the sync change atomically. A second run adds nothing. Expiry evidence is per period. A continuous successor keeps the business active even when evidence for a prior end is recorded. The scheduler never controls access.

Use the existing dashboard expiry summary and show pending versus recorded expiry evidence in Plans. No public scheduler endpoint. Build tracked assets from source and isolate unrelated asset drift. WP4 and deployment remain separate decisions.
