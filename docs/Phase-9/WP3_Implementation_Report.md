# Phase 9 WP3 — Subscription and Entitlement Operations

PR #64 targets main after WP2. Engineering checks ran on 15 December 2026. Owner verified all 15 scenarios and accepted WP3 on 15 December 2026.

## Operator walkthrough

Open Plans, find the business and choose **View plans and history**. Inspect plan periods, expiry evidence or activity. Expand the plan change form. Review the price, Staff limit, UTC dates, access and reason before confirming. A missed reply requires checking the history before trying again.

- An immediate paid upgrade uses server time at confirmation. Leave its end blank to retain the exact purchased end, including fractional seconds. An earlier end or overlap with another booking is rejected. A linked UPGRADED event sets the old effective end without rewriting its purchased end.
- For uninterrupted renewal choose the last saved end. For lapsed coverage use Now or a future UTC date. The gap stays uncovered.
- A scheduled lower allowance constrains additions and reactivations immediately. The Owner sees the limit and date. Existing Staff remain active.
- Trial extension uses the previous exact end plus 1–30 whole days. A first paid period follows the Trial through activation.

## Integration

The existing subscription endpoint now supports GET with view=periods or events, a public cursor and limit 1–50. POST to its /preview child first. POST to the original route with the same fields, confirmed=true and the returned review fingerprint. Direct callers must adopt this two-step flow. NOW, DATE and BOUNDARY select the start rule. Trial days are sent as a decimal string. The fingerprint detects changes and is never used as authority. All operations still require platform.subscriptions and recent MFA.

SubscriptionQuery provides the effective end for AccessGate, Staff checks, Shop and Platform reads. SubscriptionService rechecks under the membership and subscription locks. Period, event, Audit and change publication share the transaction. The expiry command selects outstanding ends in batches of 100 and rechecks the Tenant and period under lock. No new schema, scheduler, PWA cache or billing integration.

## Engineering evidence

- PHP 8.4.28 lint passed for 341 files. CI4 listed the three subscription routes with the expected filter.
- PHPUnit passed 23 tests and 86 assertions. The 12 WP3 tests use in-memory SQLite with simulated advisory locks and no FOR UPDATE. They cover boundary precision, a preserved paid end before an existing booking, gaps, caps, rejected stale confirmations, invalid dates, lifecycle restrictions, pagination, expiry repeats and rollback on sync failure.
- The frontend build and WP2 and WP3 UI contracts passed. The WP3 contract exercises isolated Admin actions and compares the three changed frontend modules with built output. Unrelated build differences were excluded.
- Phase 8 WP2 and WP3 PHP and JS contracts passed. The Phase 8 WP1 PHP date-range assertion and JS Sales history panel assertion failed identically on the unchanged PR baseline. They remain open separately.

## Original verification checklist before Owner acceptance

Run the [15-case guide](WP3_Manual_Verification.md) on disposable MySQL 8.4. Confirm real locks, race conditions, query plans, expiry workers, permission and MFA checks, browser interaction, mobile layout and accessibility. No production data was used. The Owner subsequently confirmed all 15 passes. See the [acceptance record](../acceptance/2026-12-15-phase-09-wp3-owner-acceptance.md).
