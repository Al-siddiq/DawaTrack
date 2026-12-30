# WP5 — First download, incremental refresh and acknowledgement

[Contract](WP5_Contract.md) · [WP4 acceptance](../acceptance/2026-12-30-phase-10-wp4-owner-acceptance.md) · [API](../api/conventions.md) · [Plan](Phase_10_Strategic_Implementation_Plan.md)

## What the reviewer can try

On an isolated installation open **Shop devices → Offline PIN and shop records**. Set a PIN first if needed. Enter the offline PIN in the second form and choose **Download or refresh records**. Leave the page visible. The PIN stays on this browser. Repeating this action resumes a partial download, retries an outstanding acknowledgement or checks for changes.

After completion close the app, disconnect, open the installed app and unlock. The previous generic lock screen remains until unlock. Check the shop name, logo and date. Browse the permitted products, customers and unpaid bills. The view is dated and read-only. Sales, collections, expense entry and stock changes still require internet. No screen promises that other devices are current.

## Installation and recovery

1. Back up the isolated database and preserve the existing encryption key. Confirm WP3, the Phase 7 registered_devices scoped unique key and the active sync generation. Verify the existing change feed and business tables are installed.
2. Apply CI4 migration 2026-12-30-110000_CreateDeviceSyncCursors or the [MySQL 8.4 SQL equivalent](../database/sql/phase-10/20261230_110000_device_sync_cursors.sql) once. Inspect the unique Device/generation key, both foreign keys and acknowledgement check. Never run both paths on the same database.
3. Run `npm run build`. Deploy the matching application, generated assets and service worker over HTTPS. Close older tabs and reopen online so the updated shell can activate. Preserve origin, Device cookies, PIN profiles and outstanding work.
4. If the connection, page or available storage fails, return to the same account and refresh. Wait before retrying a rate limit. Keep the original data. A changed grant needs a new authorised snapshot. An incompatible generation or uncertain pending work requires recovery review. Do not reset the sequence or delete the browser database.
5. For rollback disable download and restore compatible application assets together. Keep support for Dexie v3. An older v2-only client cannot open the upgraded database. Preserve any populated server cursor table.

## How coverage works

- The existing commercial transaction owns the locks. MySQL download requests use repeatable read. Each page sees a consistent generation, committed change boundary and scoped records. The first page fixes a starting position. Later keyset pages may see newer data. Only a final scan with no outstanding affected group can certify delivery.
- The encrypted continuation binds the profile, Device, membership, Tenant, Shop, version, generation, control state, queue, position and last public key. Each request rechecks current authority. The server scans up to 50 notifications plus lookahead. It coalesces affected groups, including Tenant-wide changes. Filtered pages can advance without returning rows. The client never increments a sequence.
- Catalogue and stock form one group. Customer identities and unpaid bills form two more. Incremental refresh replaces affected groups in full, in pages of up to 50 records and 96 KiB of encoded rows. This removes missing and inactive products and settled bills. Inactive customers remain labelled for outstanding debts. Existing ReceivableBalanceQuery supplies signed amounts. No cash baseline, cost or profit is inferred. The versioned logo is downloaded separately and checked against its content digest.
- Dexie v3 adds downloads keyed by profile and pages keyed by profile, group and index, with profile and profile/group indexes. The next token and encrypted page are saved together. Each response must match the expected request. Old complete data stays readable during ordinary refresh. Activation streams staged pages inside one local transaction, computes debt totals, records the coverage token and acknowledgement due, then clears staging. An unexpected base row count requires a fresh download.
- Acknowledgement requires a delivery token from the same authenticated scope. The Device cursor records maximum delivered and acknowledged positions. Each membership retains its own local proof. Missing acknowledgement never means missing records. Retry the original delivery before pulling again.
- WP5 has no approved sender or receipt table. A local outbox pauses replacement for that profile. This avoids adding an uncertain local effect to a server total that may already include it. WP6 must supply receipt and resource mapping before relaxing this hold. An active shop with constant changes may require extra passes. A changed control or generation can invalidate the saved view on the next successful status check. Remote changes cannot reach a disconnected browser.

## Engineering evidence

The PHP suite passed 45 tests with 244 assertions. PlatformAccessTest uses an isolated SQLite adapter that removes MySQL row-lock syntax. It exercises the actual Shop download service, 51 visible products, mutation between pages, replay, scope rejection, private fields, filtered pages, early and repeated acknowledgement, blind controls, generation changes and grant revocation. Eight existing Phase 8 and 9 UI contract scripts passed.

Chromium used generated assets, a persistent browser profile and simulated HTTP responses. A dropped second page left no active partial snapshot. Retry resumed at the saved token. A lost acknowledgement retried the original delivery. A later refresh removed a product and retained an unchanged customer bill. Offline restart displayed the refreshed shop and verified logo. Lock cleared the view. A four-page 200-product fixture rolled back a forced storage failure during activation and succeeded on retry. Missing rows forced bootstrap. WP3 PIN and WP4 balance regression exercises passed.

Native MySQL, real Shield sessions, simultaneous physical phones, both deployed origins and Owner verification remain open. The simulated browser and server tests were separate.

## Manual acceptance checklist

Use test data. Record revision, device, browser, Shop, actor and observed results without PINs, personal details or tokens.

1. Upgrade an existing WP4 profile. Verify the PIN still works. Confirm a new profile cannot view the other user's data.
2. Install on the platform and custom origins. Check separate local profiles and the correct branding after offline launch.
3. Use over 50 products. Interrupt the first download after one page. Verify no partial view. Resume with the same PIN.
4. While downloading, change the first product's price, deactivate another and update a customer from a second session. Check the final values once.
5. Make changes in another Shop and another Tenant. Verify no foreign rows appear. Include a full page of filtered changes. Verify the next permitted change arrives.
6. Drop the acknowledgement response after server processing. Restart, retry and compare the Device cursor with the prior value. Try a continuation as acknowledgement and expect rejection.
7. Renew with reduced permissions. Verify fresh coverage, hidden private fields and denied old tokens. Revoke the Device and reconnect. Check that local access locks.
8. Start a blind Stock, Cash or Full count. Reconnect and refresh. Verify restricted lists disappear. End the count and refresh again.
9. Change the shop name and logo. Refresh, close all tabs and launch offline. Verify the new identity, saved time and read-only wording. Switch users and verify the previous records disappear.
10. Interrupt refresh or exhaust test storage. Check that the last complete view survives and no acknowledgement is sent for failed activation. Retry with space available.
11. In a disposable restore rehearsal change generation. Verify ordinary refresh stops and existing evidence survives. Test an unresolved WP4 fixture separately. No automatic resubmission is permitted.
