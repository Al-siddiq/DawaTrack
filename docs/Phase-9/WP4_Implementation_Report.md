# Phase 9 WP4 — Branding, Domain and Shop Identity Operations

**Accepted and closed.** All 16 manual scenarios completed. See [Owner acceptance](../acceptance/2026-12-22-phase-09-wp4-owner-acceptance.md) and [verification guide](WP4_Manual_Verification.md).

## Changes

- Platform Admin can filter addresses by business, Shop, hostname and state. The list defaults to 20 rows with a maximum of 50. A request without parameters returns the first page as an array for older clients. Deploy the updated scripts and API together. Older writes without reviewed confirmation are rejected.
- Branding preview uses the selected domain's Tenant and Shop, returning public profile fields and up to 25 asset records. Only Owners edit branding. Public resolution and asset delivery require active, verified, TLS-ready addresses. Asset replacement checks normalized size and transaction completion.
- A pending DNS challenge expires 24 hours after the latest matching request or rotation in Audit. Missing evidence requires rotation. A DNS lookup runs outside locks. The write rechecks the deadline and challenge under lock. Verified addresses have no challenge timeout. No migration is required.
- An operator records certificate status after external verification. Confirming failure disables the affected custom address. A primary failure restores the unique healthy platform address in the same transaction. Without one the operation stops and requires urgent intervention. A stale review requires a new read. Audit and sync changes commit together.

## Engineering checks

The isolated branch passed 19 PHPUnit tests with 67 assertions. A temporary local combination with the accepted #64 tree merged cleanly and passed 31 tests with 110 assertions. SQLite covers state changes and rollback including Audit and sync failures. The WP2, WP3 and WP4 UI contracts passed on the combination. The frontend build succeeded. Only relevant generated changes were included, excluding pre-existing Shop reporting differences.

Check MySQL locking and query plans, live test DNS, certificate handling, image uploads, permission filters and browser presentation using disposable fixtures. No production settings, DNS or certificates were changed.
