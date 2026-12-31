# WP8 — Stock and money verification

[Contract](WP8_Contract.md) · [Verification matrix](Phase_10_Traceability_and_Verification.md) · [WP7 setup](WP7_Verification.md)

## Prepare the test shop

1. Use a disposable development or testing installation on HTTPS or localhost. Use the existing WP6 receipt migration, MySQL 8.4, the stock and financial schemas, stable encryption key and a finalised opening cash count. Back up the test database. WP8 adds no migration.
2. Set `offline.movementPilot = true` only there. It applies to the whole installation and writes real records. Enable `offline.tradingPilot = true` as well for the concurrent sale check. The old ₦1 expense test switch is optional. Run `npm run build`, close old tabs and reopen under the new service worker.
3. Register two devices. Prepare an owner and a staff profile with inventory.view, inventory.intake, inventory.adjust, financial.view and financial.record. Complete PIN setup and **Download or refresh records** for each. Repeat after a flag or permission change.
4. Open the shop root offline and unlock. Look for **Test shop · Stock and money**. The signed-in alternative is **Test shop · Open saved records** on Stock deliveries, Products and stock or Money movements. Use one entry point per transaction. The ordinary online forms are separate.
5. Review, confirm once and keep the local reference. The signed-in dialog sends while active. Reconnecting the cold shell locks it. Sign in as the original user, open Shop devices, check and send saved records, then refresh. Reopen saved activity and match the confirmed reference. Never repeat a pending entry in an ordinary form.

## Manual checks

Use matching fresh fixtures for the online comparison. Record redacted references, quantities, outcomes and counts. Keep PINs, keys, cookies, private text and purchase costs out of reports.

| ID | Exercise | Expected result |
|---|---|---|
| M01 | Receive 2 bags at ₦200 into 2 at ₦100. Add another product and repeat one product on multiple lines. | First product reaches 4 at ₦150 before repeat lines. Confirm final server quantities and averages against online posting. No money entry. |
| M02 | Change the second product unit or deactivate it before submission. Separately fail the second movement insert. | No partial header, line, movement or position update. Business conflict retains review evidence. Infrastructure failure leaves the original command retryable. |
| M03 | Lose the reply, retry and refresh twice. | One delivery, one movement per line, one final position change per product, one posting Audit event and one receipt. Working stock stays correct. |
| M04 | Remove damaged, expired and owner stock. Try a missing position, missing reason, correction and opening balance. | Allowed quantities decrease once with a reason. No cash entry. Unsupported actions stay online. |
| M05 | Record expense, owner withdrawal and owner introduction using cash and transfer separately. | Compare amount signs, channel, type, Audit and changes with online equivalents. Transfers leave physical cash unchanged. |
| M06 | Try owner money actions as staff. Change role before submission and try replay from another account or shop. | Original and current ownership required. No other actor can post or retrieve private results. |
| M07 | Begin a stock, cash or full control before submission. Test refreshing a blind profile. | Conflicting writes stop. Hidden quantities and histories remain unavailable. Check cash opening and channel rules separately. |
| M08 | Sell on device A while receiving the same product on B. Reverse arrival order on fresh data. | Both legitimate operations survive. Compare each order with the same serial order online, including costing and negative positions. |
| M09 | Lock, switch users, restart and inspect saved activity. Interrupt Audit and publication independently. | No purchase costs in summaries, no cross-user details, no partial effects. Resume by the original operation ID. |

## Delivery evidence

- PHP 8.4 suite passed 48 tests with 380 assertions. PlatformAccessTest::testOfflineMovements uses the SQLite adapter. It compares online and submitted stock quantities, average cost, cost state and position version, injects a second-product failure and checks receipt replay, controls and owner rights.
- The frontend build, WP8 contract and eight existing UI contract scripts passed. Run `node tests/contracts/phase10-wp8.mjs` for exact inputs, permissions, effects and source parity.
- Chromium with simulated HTTP responses exercised signed-in unlock, offline restart, seven actions, channel deltas, redacted history and linked results. The WP7 basket and credit flow also passed.
- V08, V09, V12 and V13 remain open for native MySQL locks, real authenticated HTTP, physical devices, concurrent sale and intake, cross-tenant checks and complete online financial comparison. This is isolated verification only.

Before disabling the switch, drain the queue and confirm coverage. Preserve browser storage, receipts, keys and server evidence. Restore compatible assets on the same origin if recovery is needed. Never reset the sequence or clear unsent work.
