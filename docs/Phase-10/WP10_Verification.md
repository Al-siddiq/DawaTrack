# WP10 verification — Cash, stock and combined checks

[Contract](WP10_Contract.md) · [V15–V17](Phase_10_Traceability_and_Verification.md) · [WP9 setup](WP9_Verification.md)

## Prepare a disposable test shop

1. Use MySQL 8.4 and an HTTPS or localhost development or testing installation. Back up the database and retain the encryption key. Confirm WP9 is installed. Finish earlier open checks first.
2. Apply AddCountHolds once through CI4 or use [the equivalent SQL](../database/sql/phase-10/20261231_110000_count_holds.sql). Never apply both. Verify all four new columns on device_sync_cursors. No existing progress should change.
3. Set `offline.countPilot = true` in the disposable installation. This grants no permissions. Use the WP7 and WP8 test switches only where needed for synthetic sales and movements. Build with `npm run build` if working from source. Close earlier tabs and reopen on the same origin. Verify Dexie v5 kept existing records.
4. Use two devices, two people sharing a device, a second counter, an owner, a different Shop and a different Tenant. Prepare starting cash, products and test stock. Set or renew PINs after changing permissions. Use a counter allowed to view and enter counts.

## Walkthrough

1. On each phone open **Shop devices**. Each person must send outstanding work and complete downloads. Resolve refusals. Enter the PIN and choose **Refresh and pause for a count**.
2. On the required cash, stock or combined check page choose **Check phones before starting**. Check within five minutes. If a phone cannot be reached, have the owner enter a reason against that specific phone. Start and check the confirmation.
3. On each participating phone open the check and choose **This phone or computer is ready**. The counter enters their PIN and chooses **Download count list**. Save physical observations using **Save count on this phone**. A blank entry means uncounted. Use zero for none.
4. Disconnect, close and reopen the installed app. Unlock the same profile. Find an item and verify the saved values. Change and save another count. Reconnect and open the same check. Choose **Open saved counts**, then **Send saved count**. Reload the check to inspect what the server saved before confirming.
5. Confirm, compare, explain differences and finish online. After every active check has finished or been cancelled, enter the PIN in **Shop devices**, select **Check online and end the pause** and have each user refresh. Earlier copies can be inspected under **Open saved counts** on the check list. Keep unsent copies until reviewed.

## Acceptance cases

| Case | Check | Expected |
|---|---|---|
| V15.1 | Try a missing cursor, stale pause, incomplete acknowledgement, sequence gap, old generation, another user’s unsent payment and an open exception. | Each prevents automatic readiness. No colleague’s private details appear. |
| V15.2 | Publish a sale or change the active device list after checking phones. Replay a plan for a different actor or scope. | Start fails without a snapshot. Check again. |
| V15.3 | Try a staff exclusion, blank reason and owner exclusion. Interrupt Audit. | Only a valid owner decision commits with the control. Failed Audit rolls back. |
| V16.1 | Check cash, stock and combined scopes. Try search, saved slips, summaries, old checks, reports, another tab and another profile while paused. | No protected values appear. Only downloaded physical inputs can be changed offline. |
| V16.2 | Restart offline. Try zero, fractions, low space and two tabs editing the same revision. | Explicit saves persist, invalid or stale writes fail. No stock or cash posting occurs. |
| V16.3 | Have a second counter save first. Change user, device, control, generation or PIN grant. Drop the upload response. | No overwrite or partial application. Keep the original copy, inspect the online count and download a new list if needed. |
| V17.1 | Try confirmation offline, cancel one control and finish another. Attempt upload after each. | Closed evidence stays unchanged. A lost release reply leaves local access paused until a fresh release. |
| V17.2 | On an excluded phone save cash and stock before cutoff. Reconnect during counting and again after finishing. Replay both records. | The open check delays qualifying work. Valid late records post once at current positions with Audit links and unchanged final evidence. |

## Isolated evidence

PHPUnit on PHP 8.4 with the SQLite adapter exercised device checks, start, exclusions, acknowledgement, stock upload, a competing revision, rollback, confirmation, review, finalization, cancellation and late cash and stock posting. Chromium used simulated HTTP and real IndexedDB to exercise PIN setup, preparation, a combined list, two profiles, offline restarts, upload and release. The Node contract covers encryption, revision conflicts, stale copy retention and built asset parity.

Native MySQL locking, simultaneous authenticated HTTP sessions, real device storage pressure and full physical-device acceptance remain open. Keep the production pilot disabled. Do not clear storage, reset cursors or drop populated state to recover. For a failed deployment preserve evidence and restore compatible assets and server code together.
