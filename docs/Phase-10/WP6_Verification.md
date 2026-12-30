# WP6 — Ordered submission and durable outcomes

[Contract](WP6_Contract.md) · [Protocol](WP1_Protocol.md) · [WP5 acceptance](../acceptance/2026-12-30-phase-10-wp5-owner-acceptance.md)

Only C06 money.expense is supported. The normal expense form still uses its existing online path. The test action writes a real ₦1.00 transfer expense to the configured test database. Use a disposable shop with synthetic records. Never point the pilot at a live database.

## Install and run

1. Include WP5 first. Back up the isolated database and the existing encryption configuration. Use MySQL 8.4 with the existing scoped Device, membership and provision keys, change feed, financial schema and cursor table.
2. Pause grant issuance. Apply CI4 migration 2026-12-30-120000_CreateSyncReceipts **or** [the three paired SQL statements](../database/sql/phase-10/20261230_120000_sync_receipts.sql) exactly once. The initial minimum version is the current provision version because pre-upgrade revocation history cannot be inferred. Keep earlier evidence for review.
3. Set `offline.expensePilot = true` only in a development or testing environment. The server refuses production regardless of this setting. Run `npm run build`, use HTTPS or localhost and close old tabs after saving. Dexie upgrades to v4 without clearing earlier stores.
4. Sign in as a test user with financial.view and financial.record. Register the Device, set the PIN and complete a WP5 download. Reopen Shop devices after a successful online status check. Under **Offline PIN and shop records**, enter the PIN and select **Test shop only — record ₦1.00 transfer expense**. Confirm once. Check the test financial ledger and the receipt. If sending stops, **Check and send saved records** resumes the existing work. Do not create a second expense to recover a missing reply.
5. Refresh to cover the posted operation. Inspect only redacted operation references, states, sequence positions and row counts. Do not copy credentials, cookies, PINs or request bodies into test reports.
6. Disable the pilot when finished. Preserve the database, original key and browser evidence. Roll back with compatible application and v4-capable assets. Never drop populated receipts or reset a Device sequence. If installation stops midway, inspect the column, version values, table and constraints before any retry.

## Operational boundaries

- The authenticated PIN session starts sending before refresh. During the unlocked window it checks on local save, focus, reconnect and every 15 seconds. Hiding or leaving the panel, switching users or reaching five minutes ends this window. Reopen and unlock to resume. A closed browser or the generic locked shell cannot impersonate an authenticated user.
- One 30-second Device lease covers a delivery attempt. An interrupted attempt leaves an uncertain marker. Look up the exact original command before resending. Backoff uses jitter up to five minutes, with any longer Retry-After honoured even for manual attempts. An unresolved earlier user blocks later delivery without revealing identity or private facts. Lock and have that user sign in on this Device.
- The server checks the original assertion, current authority, Device and generation. Ordinary renewal keeps eligible versions. A revoked provision cannot be revived by resetting a PIN. Already committed outcomes can replay during plan expiry. An uncorroborated submission after expiry goes to TIMING_REVIEW. No client time alone proves eligibility.
- ExpenseEnvelope hashes the command only. The supported canonical JSON subset has fixed ASCII keys, UTF-8 string values, ordered dependencies and bounded integer fields. The raw body is checked for duplicate keys. No floating-point money, aliases, extra options or unsupported command versions.
- OperationExchange holds the roots, Device, provision and cursor in one transaction. Receipt uniqueness and the full contiguous prefix govern order. A savepoint protects refusal handling. Accepted movements use the same signed amount, review fingerprint, financial Audit and change publication as online posting. Reuse with altered facts receives a conflict and Audit. A missing dependency pauses. A known failed predecessor consumes an authorised NEEDS_ATTENTION position.
- A successful reply carries the resource mapping and published sequence. Keep the expense effect until that position is covered in the same generation. Unknown outcomes hold activation. A confirmed refusal removes the provisional effect and retains evidence. WP5 supplies no official Cash or Transfer balance. Missing totals remain unknown. Full trader forms, other command families and resolution screens remain later work.

## Engineering evidence

PHPUnit passed 46 tests with 304 assertions. The SQLite fixture removes MySQL row-lock syntax and calls the service directly. Six database triggers interrupted receipt insertion, movement insertion, Audit, change publication, receipt completion and cursor update. Each rolled back. The fixture also checked altered payloads, invalid envelopes, duplicate and escaped keys, missing dependencies, scoped lookup, lost-reply replay, revoked permission, renewal, plan expiry, re-enrolment and Cash controls.

Separate Chromium runs with simulated HTTP exercised the Vue test confirmation, two competing tabs, a dropped reply followed by lookup, a 600-second retry floor, reconnect, a paused gap, prior-user isolation, lease takeover and covered-effect removal. WP3 PIN, WP4 balances, WP5 downloads and eight existing UI contract checks were exercised. These runs do not establish native InnoDB race behaviour, real HTTP authentication or physical device reliability.

## Manual verification before acceptance

| Case | Action and expected result |
|---|---|
| 01 | Leave the flag off. Confirm no test submission can post. Confirm production refuses it even with the flag set. |
| 02 | Make one approved test expense. Verify one negative transfer movement, financial Audit, correlated change, ACCEPTED receipt and cursor increment. |
| 03 | Lose the successful HTTP reply. Retry from the same user. Confirm lookup returns the first result and no extra movement. |
| 04 | Deliver identical work from two authenticated test clients concurrently. Verify exactly one winner under MySQL locking. |
| 05 | Change the amount under an existing UUID or reuse a sequence for another UUID. Verify a generic conflict, Audit and no new effect. |
| 06 | Skip a sequence or reference an absent predecessor. Confirm no durable result. Restore the earlier actor and verify ordered progress. |
| 07 | Submit an invalid amount of 0.00, then a dependent expense. Expect REJECTED followed by NEEDS_ATTENTION without postings. |
| 08 | Exercise each rollback stage in the isolated integration harness and test loss of the commit response. Check receipts, movements, Audit, changes and cursor together. |
| 09 | Interrupt an active sender, reopen, unlock and retry after the lease expires. Test focus, reconnect, save, periodic retry, manual send and long throttling. |
| 10 | Switch profile, Shop and Tenant. Verify no other actor can inspect or send the pending record. Remove a permission and revoke the Device. |
| 11 | Test ordinary renewal, re-enrolment after revocation, grant cutoff, expired subscription and active Cash controls. Preserve genuine earlier evidence. |
| 12 | Refresh before retry and again after receipt retrieval. Verify the uncertain view stays protected and the same expense never appears twice. Change generation and verify an exchange pause. |

Record revision, browser, server version, actor, Device, observed states and redacted evidence. Native MySQL, real Shield, physical devices and Owner verification remain pending.
